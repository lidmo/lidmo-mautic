<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Service;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Helper\TokenHelper;

/**
 * Builds the Meta `template.components` array for POST /v1/messages.
 *
 * Mapping row: ['component' => body|header|button, 'type' => text|image|video|document|payload,
 *               'index' => int, 'value' => fixed literal or "{contactfield=alias}" token(s)].
 */
class TemplatePayloadBuilder
{
    private const MEDIA = ['image', 'video', 'document'];

    /**
     * @param array<string, mixed>             $templateDef
     * @param array<int, array<string, mixed>> $mapping
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws \InvalidArgumentException when the mapping does not match the template or a value resolves empty
     */
    public function build(array $templateDef, array $mapping, Lead $lead): array
    {
        $errors = $this->validate($templateDef, $mapping);
        if ([] !== $errors) {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }

        $fields = $lead->getProfileFields();
        $byKey  = [];
        foreach ($mapping as $row) {
            $byKey[self::key($row)] = $row;
        }

        $buttonTypes = $this->buttonSubTypes($templateDef);
        $body        = [];
        $header      = [];
        $buttons     = [];

        foreach (TemplateCatalog::parsePlaceholders($templateDef['components'] ?? []) as $slot) {
            $row = $byKey[self::key($slot)] ?? null;
            if (null === $row) {
                continue; // optional slot left empty
            }
            $value = $this->resolve((string) ($row['value'] ?? ''), $fields);
            if ('' === $value) {
                throw new \InvalidArgumentException(sprintf('Parameter %s #%d resolved to an empty value.', $slot['component'], $slot['index']));
            }

            switch ($slot['component']) {
                case 'body':
                    $body[] = ['type' => 'text', 'text' => $value];
                    break;
                case 'header':
                    $header[] = in_array($slot['type'], self::MEDIA, true)
                        ? ['type' => $slot['type'], $slot['type'] => ['link' => $value]]
                        : ['type' => 'text', 'text' => $value];
                    break;
                default:
                    $buttons[] = [
                        'type'       => 'button',
                        'sub_type'   => $buttonTypes[$slot['index']],
                        'index'      => (string) $slot['index'],
                        'parameters' => ['payload' === $slot['type']
                            ? ['type' => 'payload', 'payload' => $value]
                            : ['type' => 'text', 'text' => $value]],
                    ];
            }
        }

        $components = [];
        if ([] !== $header) {
            $components[] = ['type' => 'header', 'parameters' => $header];
        }
        if ([] !== $body) {
            $components[] = ['type' => 'body', 'parameters' => $body];
        }

        return array_merge($components, $buttons);
    }

    /**
     * Structural check of a mapping against the template's declared placeholders.
     *
     * @param array<string, mixed>             $templateDef
     * @param array<int, array<string, mixed>> $mapping
     *
     * @return array<int, string> human-readable errors (empty = valid)
     */
    public function validate(array $templateDef, array $mapping): array
    {
        $slots  = [];
        foreach (TemplateCatalog::parsePlaceholders($templateDef['components'] ?? []) as $slot) {
            $slots[self::key($slot)] = $slot;
        }

        $errors = [];
        $seen   = [];
        foreach ($mapping as $row) {
            $key = self::key($row);
            if (!isset($slots[$key])) {
                $errors[] = sprintf('Unexpected parameter %s #%d: the template declares no such placeholder.', $row['component'] ?? '?', (int) ($row['index'] ?? 0));
                continue;
            }
            if (isset($seen[$key])) {
                $errors[] = sprintf('Duplicate parameter %s #%d.', $row['component'] ?? '?', (int) ($row['index'] ?? 0));
                continue;
            }
            $seen[$key] = true;
            if (($row['type'] ?? null) !== $slots[$key]['type']) {
                $errors[] = sprintf('Parameter %s #%d must be of type "%s", got "%s".', $slots[$key]['component'], $slots[$key]['index'], $slots[$key]['type'], (string) ($row['type'] ?? ''));
            }
            if ('' === trim((string) ($row['value'] ?? ''))) {
                $errors[] = sprintf('Parameter %s #%d needs a value.', $slots[$key]['component'], $slots[$key]['index']);
            }
        }
        foreach ($slots as $key => $slot) {
            if (!$slot['optional'] && !isset($seen[$key])) {
                $errors[] = sprintf('Missing parameter %s #%d (type "%s").', $slot['component'], $slot['index'], $slot['type']);
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function key(array $row): string
    {
        return ($row['component'] ?? '').':'.(int) ($row['index'] ?? 0);
    }

    /**
     * @param array<string, mixed> $fields flat contact fields
     */
    private function resolve(string $value, array $fields): string
    {
        return trim((string) TokenHelper::findLeadTokens($value, $fields, true));
    }

    /**
     * @param array<string, mixed> $templateDef
     *
     * @return array<int, string> button index => Meta sub_type
     */
    private function buttonSubTypes(array $templateDef): array
    {
        $out = [];
        foreach ($templateDef['components'] ?? [] as $component) {
            if ('BUTTONS' !== strtoupper((string) ($component['type'] ?? ''))) {
                continue;
            }
            foreach (array_values($component['buttons'] ?? []) as $i => $button) {
                $out[$i] = strtolower((string) ($button['type'] ?? ''));
            }
        }

        return $out;
    }
}
