<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use DateTimeImmutable;
use Espo\Core\Exceptions\BadRequest;

final class LeasePreview
{
    private const COLUMNS = [
        'address' => ['address', 'property address', 'street address', 'site address'],
        'tenant' => ['tenant', 'tenant name', 'company', 'occupier'],
        'contact' => ['tenant contact name', 'tenant contact', 'contact name', 'contact'],
        'email' => ['tenant contact email', 'tenant email', 'contact email', 'email', 'email address'],
        'expiry' => ['lease expiry date', 'lease expiry', 'lease expiration date', 'lease expiration',
            'expiry date', 'expiration date', 'lease end date', 'lease end', 'expiry'],
        'squareFeet' => ['square footage', 'square feet', 'sf', 'leased sf', 'area sf'],
    ];

    public function preview(mixed $csv): array
    {
        if (!is_string($csv) || strlen($csv) > 1024 * 1024 || !mb_check_encoding($csv, 'UTF-8')) {
            throw new BadRequest('Choose a UTF-8 CSV export no larger than 1 MB.');
        }
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv);
        rewind($stream);
        try {
            $headers = array_map(static fn ($value) => trim((string) $value), fgetcsv($stream, escape: '') ?: []);
            if (!$headers || count($headers) > 100 || in_array('', $headers, true)) {
                throw new BadRequest('Use a populated CSV header with at most 100 named columns.');
            }
            $columns = array_map(static fn ($header) => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($header))), $headers);
            $indexes = $mapping = [];
            foreach (self::COLUMNS as $field => $aliases) {
                $matches = array_keys(array_filter($columns, static fn ($header) => in_array($header, $aliases, true)));
                if (count($matches) > 1) {
                    throw new BadRequest('More than one column maps to the same lease field. Keep one column per field.');
                }
                $indexes[$field] = $matches[0] ?? null;
                $mapping[$field] = $headers[$matches[0] ?? -1] ?? null;
            }

            $rows = $seen = [];
            $duplicates = 0;
            $rowNumber = 1;
            while (($cells = fgetcsv($stream, escape: '')) !== false) {
                $rowNumber++;
                if ($cells === [null]) {
                    continue;
                }
                if (count($cells) !== count($headers) || count($rows) >= 500) {
                    throw new BadRequest('Each row must match the header. The limit is 500 data rows.');
                }
                $row = [];
                foreach ($indexes as $field => $index) {
                    $row[$field] = trim((string) ($cells[$index ?? -1] ?? ''));
                }
                $flags = [];
                foreach (['address' => 'property address', 'expiry' => 'expiry date', 'tenant' => 'tenant', 'email' => 'tenant email'] as $field => $label) {
                    if ($row[$field] === '') {
                        $flags[] = "Missing $label";
                    }
                }
                $date = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $row['expiry'])
                    ? DateTimeImmutable::createFromFormat('!Y-m-d', $row['expiry']) : false;
                if ($row['expiry'] !== '' && (!$date || $date->format('Y-m-d') !== $row['expiry'])) {
                    $flags[] = 'Use YYYY-MM-DD for the expiry date';
                }
                if ($row['email'] !== '' && !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                    $flags[] = 'Invalid tenant email';
                }
                $address = trim(preg_replace('/[\s,.]+/u', ' ', mb_strtolower($row['address'])));
                $duplicateOf = $seen[$address] ?? null;
                if ($address !== '' && $duplicateOf === null) {
                    $seen[$address] = $rowNumber;
                }
                $duplicates += (int) ($duplicateOf !== null);
                $rows[] = ['row' => $rowNumber, 'values' => $row, 'duplicateOf' => $duplicateOf, 'flags' => $flags];
            }
            return ['rowCount' => count($rows), 'duplicateCount' => $duplicates, 'mapping' => $mapping, 'rows' => $rows];
        } finally {
            fclose($stream);
        }
    }
}
