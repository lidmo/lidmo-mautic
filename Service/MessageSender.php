<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Service;

use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Model\DoNotContact;
use MauticPlugin\LidmoWhatsAppBundle\Api\LidmoApiException;
use MauticPlugin\LidmoWhatsAppBundle\Api\LidmoClient;
use MauticPlugin\LidmoWhatsAppBundle\Entity\WhatsAppMessageStat;
use MauticPlugin\LidmoWhatsAppBundle\Entity\WhatsAppMessageStatRepository;
use Psr\Log\LoggerInterface;

/**
 * Sends one template message for one campaign log. Decides nothing about the campaign outcome:
 * it returns a SendResult that the subscriber maps to pass / passWithError / fail.
 */
class MessageSender
{
    public const CLIENT_REFERENCE_PREFIX = 'lidmo-mautic:log_';

    public function __construct(
        private readonly PhoneResolver $phoneResolver,
        private readonly TemplatePayloadBuilder $payloadBuilder,
        private readonly WhatsAppMessageStatRepository $stats,
        private readonly DoNotContact $doNotContact,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Deterministic per LeadEventLog: a retry of the same log yields the same reference
     * (idempotency key; status webhooks correlate on it).
     */
    public static function clientReferenceFor(LeadEventLog $log): string
    {
        return self::CLIENT_REFERENCE_PREFIX.$log->getId();
    }

    /**
     * @param array<string, mixed>             $templateDef
     * @param array<int, array<string, mixed>> $mapping
     */
    public function send(LidmoClient $client, array $templateDef, array $mapping, string $defaultRegion, LeadEventLog $log, string $from = ''): SendResult
    {
        $lead = $log->getLead();

        if (DNC::IS_CONTACTABLE !== $this->doNotContact->isContactable($lead, 'whatsapp')) {
            return SendResult::skipped('do not contact');
        }

        $to = $this->phoneResolver->resolve($lead, $defaultRegion);
        if (null === $to) {
            return SendResult::dataFail('no phone');
        }

        try {
            $components = $this->payloadBuilder->build($templateDef, $mapping, $lead);
        } catch (\InvalidArgumentException $e) {
            return SendResult::dataFail($e->getMessage());
        }

        $reference = self::clientReferenceFor($log);
        $payload   = [
            'channel'          => 'whatsapp',
            'to'               => $to,
            'type'             => 'template',
            'template'         => [
                'name'       => $templateDef['name'],
                'language'   => $templateDef['language'],
                'components' => $components,
            ],
            'client_reference' => $reference,
        ];

        if ('' !== $from) {
            $payload['from'] = $from;
        }

        try {
            $client->sendMessage($payload);
        } catch (LidmoApiException $e) {
            if ($client->isSuspended($e)) {
                $this->logger->error('Lidmo WhatsApp account suspended (402); message not sent.', ['log' => $log->getId()]);

                return SendResult::dataFail('account suspended');
            }
            if ($client->isClientError($e)) {
                $this->logger->warning('Lidmo rejected WhatsApp message (terminal).', ['log' => $log->getId(), 'http' => $e->httpStatus, 'code' => $e->errorCode]);

                return SendResult::dataFail($e->getMessage());
            }
            $this->logger->warning('Lidmo WhatsApp send failed (transient); will reschedule.', ['log' => $log->getId(), 'http' => $e->httpStatus]);

            return SendResult::transient($e->getMessage());
        }

        $stat = (new WhatsAppMessageStat())
            ->setClientReference($reference)
            ->setLead($lead)
            ->setDateSent(new \DateTime())
            ->setMessage(null)
            ->setStatus(WhatsAppMessageStat::STATUS_PENDING);
        $this->stats->saveEntity($stat);

        return SendResult::sent();
    }
}
