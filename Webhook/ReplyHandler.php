<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Webhook;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Model\AssetModel;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Tracker\ContactTracker;
use MauticPlugin\LidmoWhatsAppBundle\Api\DownloadedMedia;
use MauticPlugin\LidmoWhatsAppBundle\Event\ReplyEvent;
use MauticPlugin\LidmoWhatsAppBundle\Exception\UnknownContactException;
use MauticPlugin\LidmoWhatsAppBundle\LidmoWhatsAppEvents;
use MauticPlugin\LidmoWhatsAppBundle\Service\ContactResolver;
use MauticPlugin\LidmoWhatsAppBundle\Service\LidmoClientFactory;
use MauticPlugin\LidmoWhatsAppBundle\Service\ReplyTimeline;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\File\File;

/**
 * Applies `message.received` relay events: resolves the contact, stores media as an (unpublished) Mautic asset,
 * dispatches {@see ReplyEvent} (which drives the `whatsapp.reply` campaign decision) and writes the contact timeline.
 *
 * Envelope shape (lidmo-bsp internal/application/relay.go receivedData): payload['data'] =
 * {provider_message_id, from, to, type, text?, caption?, media_url?, contact_name?, username?, timestamp, ...}.
 * `from` is a phone (digits) or, for username-only contacts, a BSUID.
 *
 * Idempotency: the controller dedups on the signed payload (non-atomic). Here the timeline entry (keyed by
 * provider_message_id) is the replay marker and is written LAST, after the decision fired: a replay of a fully
 * processed reply is a no-op; a failure mid-way is retried (at-least-once; worst case a duplicate media asset).
 */
final class ReplyHandler implements WebhookEventHandler
{
    public const EVENT_TYPE = 'message.received';

    public function __construct(
        private readonly ContactResolver $resolver,
        private readonly LidmoClientFactory $clientFactory,
        private readonly AssetModel $assetModel,
        private readonly CoreParametersHelper $parameters,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly ContactTracker $contactTracker,
        private readonly ReplyTimeline $timeline,
        private readonly DoNotContact $doNotContact,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function supports(string $eventType): bool
    {
        return self::EVENT_TYPE === $eventType;
    }

    public function handle(array $payload): void
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $from = $this->string($data, 'from');
        if ('' === $from) {
            $this->logger->warning('Lidmo WhatsApp reply ignored: no sender');

            return;
        }

        try {
            $lead = $this->resolver->resolve($from, $this->nullable($data, 'username'), $this->nullable($data, 'contact_name'));
        } catch (UnknownContactException $e) {
            $this->logger->info('Lidmo WhatsApp reply ignored: '.$e->getMessage());

            return;
        }

        $providerId = $this->string($data, 'provider_message_id');
        if ($this->timeline->alreadyLogged($lead, $providerId)) {
            return;
        }

        $text = trim('' !== $this->string($data, 'text') ? $this->string($data, 'text') : $this->string($data, 'caption'));

        // Plugin-level opt-out: a reply equal to a configured keyword suppresses future WhatsApp sends,
        // independent of any campaign membership. The reply is still logged so there is a record of it.
        if ('' !== $text && in_array(mb_strtolower($text), $this->clientFactory->optOutKeywords(), true)) {
            $this->doNotContact->addDncForContact($lead, 'whatsapp', DNC::UNSUBSCRIBED, 'WhatsApp opt-out keyword');
            $this->logger->info('Lidmo WhatsApp opt-out keyword, DNC added');
        }

        $media = null;
        $url   = $this->string($data, 'media_url');
        if ('' !== $url && $this->clientFactory->storeInboundMedia()) {
            try {
                $downloaded = $this->clientFactory->create()->downloadMedia($url);
                if ($this->isStorableType($downloaded->contentType)) {
                    $media = $this->storeMedia($downloaded, $providerId);
                } else {
                    $this->logger->info('Lidmo WhatsApp reply media type not stored', ['content_type' => $downloaded->contentType]);
                }
            } catch (\Throwable $e) {
                // The text reply (and the campaign decision) must not be lost because the media fetch failed.
                // Carry the reason (our own sanitized exception text / HTTP status), never the contact's data.
                $this->logger->warning('Lidmo WhatsApp reply media could not be stored', ['exception_class' => $e::class, 'reason' => $e->getMessage()]);
            }
        }

        // RealTimeExecutioner evaluates the decision for the *tracked* contact.
        $this->contactTracker->setSystemContact($lead);
        $this->dispatcher->dispatch(new ReplyEvent($lead, $text, $media), LidmoWhatsAppEvents::ON_REPLY);

        $this->timeline->log($lead, $providerId, $text, $media);
    }

    private function storeMedia(DownloadedMedia $media, string $providerId): Asset
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lidmo-wa-');
        if (false === $tmp) {
            throw new \RuntimeException('Cannot allocate a temporary file for inbound media.');
        }

        try {
            file_put_contents($tmp, $media->bytes);

            $asset = new Asset();
            $asset->setStorageLocation('local');
            $asset->setUploadDir((string) $this->parameters->get('upload_dir'));
            $asset->setTitle('WhatsApp reply '.('' !== $providerId ? substr($providerId, -24) : bin2hex(random_bytes(4))));
            // Customer media must not be reachable through the public asset download URL.
            $asset->setIsPublished(false);
            $asset->setFile(new File($tmp));
            // Asset::upload() cleans up uploads/tmp/<tempId>; without a tempId it passes null to Filesystem::remove().
            $asset->setTempId(bin2hex(random_bytes(8)));

            // Same sequence as Mautic's AssetController: name + move the file into the upload dir, then persist.
            $asset->preUpload();
            $asset->upload();
            $this->assetModel->saveEntity($asset);

            return $asset;
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Allowlist of inbound media types that are stored. Anything else (including an empty or unknown
     * type) is skipped rather than written to disk; the reply itself is unaffected.
     */
    private function isStorableType(string $contentType): bool
    {
        $mime = strtolower(trim(explode(';', $contentType)[0]));
        if ('' === $mime) {
            return false;
        }
        foreach (['image/', 'video/', 'audio/'] as $prefix) {
            if (str_starts_with($mime, $prefix)) {
                return true;
            }
        }

        return in_array($mime, [
            'application/pdf',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'text/plain',
            'text/csv',
        ], true);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function string(array $data, string $key): string
    {
        return is_scalar($data[$key] ?? null) ? trim((string) $data[$key]) : '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function nullable(array $data, string $key): ?string
    {
        $value = $this->string($data, $key);

        return '' === $value ? null : $value;
    }
}
