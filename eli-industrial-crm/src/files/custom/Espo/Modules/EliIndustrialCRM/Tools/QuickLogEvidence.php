<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

final class QuickLogEvidence
{
    /** Recognize a broker/client call with a civic address without an AI round trip. */
    public static function brokerCall(string $text, string $today): ?array
    {
        if (!preg_match('/\b(?:the\s+)?(?:listing\s+)?broker\s+([\pL.\'-]+(?:\s+[\pL.\'-]+){0,3}?)(?=\s+(?:about\b|at\b|on\b|\d)|[,;])/iu', $text, $broker) ||
            !preg_match('/\b(\d{1,8}[a-z]?\s+[\pL][\pL .\'-]*?)(?=\s+(?:for|client|pros?|cons?|follow\s+up)\b|[,;]|$)/iu', $text, $address)) {
            return null;
        }
        $afterAddress = substr($text, strpos($text, $address[0]) + strlen($address[0]));
        preg_match('/^\s*,\s*([\pL .\'-]+?)\s*,\s*([A-Z]{2})\b/u', $afterAddress, $locality);
        preg_match('/\b(?:for\s+(?:client\s+)?|client\s+)([\pL.\'-]+(?:\s+[\pL.\'-]+){0,4}?)(?=\s+(?:and\b|who\b|about\b|pros?\b|cons?\b|follow\s+up\b)|[,;:]|$)/iu', $afterAddress, $client);
        if (!isset($client[1])) return null;
        preg_match('/\bfollow\s+up\s+(?:on\s+)?((?:next\s+)?(?:monday|tuesday|wednesday|thursday|friday|saturday|sunday)|today|tomorrow|\d{4}-\d{2}-\d{2})\b/i', $text, $follow);
        $parts = [];
        foreach (['pros', 'cons'] as $kind) {
            if (preg_match('/\b' . $kind . '\s*:\s*(.+?)(?=\s*\b(?:pros|cons)\s*:|\s*\bfollow\s+up\b|$)/isu', $text, $part)) {
                $parts[$kind] = trim($part[1], " \t\n\r;");
            }
        }
        return $parts + [
            'contact' => self::person($broker[1]), 'client' => self::person($client[1]), 'company' => '',
            'property' => '', 'street' => trim($address[1]), 'town' => trim($locality[1] ?? ''), 'state' => $locality[2] ?? '',
            'date' => preg_match('/\byesterday\b/i', $text) ? QuickLogLanguage::date('yesterday', $today) : $today,
            'followUp' => QuickLogLanguage::date($follow[1] ?? '', $today), 'type' => 'Call',
            'role' => 'Broker', 'change' => '', 'interest' => '',
        ];
    }

    public static function person(string $name): string
    {
        return trim(preg_replace('/^(?:(?:mr|mrs|ms|dr)\.?\s+)+/i', '', trim($name)));
    }

    public static function normalize(string $value, bool $street = false): string
    {
        $value = trim(preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($value)));
        return $street ? trim(strtr(' ' . $value . ' ', [
            ' avenue ' => ' ave ', ' road ' => ' rd ', ' street ' => ' st ', ' drive ' => ' dr ',
            ' boulevard ' => ' blvd ', ' court ' => ' ct ', ' lane ' => ' ln ', ' highway ' => ' hwy ',
            ' parkway ' => ' pkwy ', ' place ' => ' pl ', ' terrace ' => ' ter ',
        ])) : $value;
    }

    public static function availableSf(string $text): ?int
    {
        // Accept a single positively stated availability figure, never size inferred from client demand.
        if (!preg_match_all('/\b(?:available\s+(?:area|space|sf|square\s+feet)|available)\s*(?:is|was|of|:)?\s*(?:only\s+)?([\d,]+)\s*(?:sq\.?\s*ft\.?|sqft|sf|square\s+feet)\b|\b([\d,]+)\s*(?:sq\.?\s*ft\.?|sqft|sf|square\s+feet)\s+(?:is\s+)?available\b/i', $text, $matches, PREG_SET_ORDER)) {
            return null;
        }
        if (preg_match('/\b(?:not available|no longer available)\b|\b(?:between|around|approximately|about)\s+[\d,]+\s*(?:sf|sqft|sq\.\s*ft|square feet)\b/i', $text) ||
            preg_match('/\d\s*(?:-|–|to)\s*\d|\bbetween\s+[\d,]+\s+and\s+\d/iu', $text)) return null;
        $values = array_unique(array_map(static fn (array $m): int => (int) str_replace(',', '', $m[1] ?: $m[2]), $matches));
        $value = reset($values);
        return count($values) === 1 && $value > 0 && $value <= 20000000 ? $value : null;
    }
}
