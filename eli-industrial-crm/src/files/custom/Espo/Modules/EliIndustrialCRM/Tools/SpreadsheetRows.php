<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Exceptions\BadRequest;

final class SpreadsheetRows
{
    public function __construct(private ConnectorPreview $workbooks) {}

    public function read(string $file, mixed $contents, mixed $sheet): array
    {
        if (!is_string($contents) || strlen($contents) > 1_400_000) {
            throw new BadRequest('Choose a CSV or XLSX file up to 1 MB.');
        }
        $sheetName = '';
        if (str_ends_with(strtolower($file), '.xlsx')) {
            [$sheetName, $rows, $errors] = $this->workbooks->worksheet($contents, $sheet, '', true);
            // Preserve the worksheet row number, including blank gaps between data rows.
            if ($rows) $rows = array_replace(array_fill(1, max(array_keys($rows)), []), $rows);
        } elseif (str_ends_with(strtolower($file), '.csv')) {
            [$rows, $errors] = $this->csv($contents);
        } else {
            throw new BadRequest('Choose a CSV or XLSX file.');
        }
        $headers = array_map(trim(...), $rows[1] ?? []);
        unset($rows[1]);
        if (!$headers || count($headers) > 100 || in_array('', $headers, true) || count($headers) !== count(array_unique($headers))) {
            throw new BadRequest('Give every column a different heading in row 1. Use up to 100 columns.');
        }
        $result = [];
        $empty = 0;
        foreach ($rows as $line => $row) {
            $row = array_map(static fn ($value) => trim((string) $value), $row);
            if (!isset($errors[$line]) && !array_filter($row, static fn ($value) => $value !== '')) {
                $empty++;
                continue;
            }
            if (count($row) !== count($headers)) {
                $errors[$line] ??= 'This row has a different number of columns from the header.';
                $row = array_pad(array_slice($row, 0, count($headers)), count($headers), '');
            }
            $result[$line] = array_combine($headers, $row);
        }
        return [$sheetName, $headers, $result, $empty, $errors];
    }

    public static function date(string $value): ?string
    {
        $year = $month = $day = null;
        if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})$/D', $value, $parts)) {
            [, $year, $month, $day] = $parts;
        } elseif (preg_match('/^(\d{1,2})([\/-])(\d{1,2})\2(\d{4})$/D', $value, $parts)) {
            [, $month, , $day, $year] = $parts;
            if ((int) $month <= 12 && (int) $day <= 12 && (int) $month !== (int) $day) return null;
            if ((int) $month > 12) [$month, $day] = [$day, $month];
        } else {
            foreach (['M j, Y', 'F j, Y', 'j M Y', 'j F Y'] as $format) {
                $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
                if ($date && $date->format($format) === $value && (int) $date->format('Y') >= 1900) return $date->format('Y-m-d');
            }
        }
        return $year >= 1900 && checkdate((int) $month, (int) $day, (int) $year)
            ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    private function csv(string $contents): array
    {
        if (strlen($contents) > 1_048_576 || !mb_check_encoding($contents, 'UTF-8') || str_contains($contents, "\0")) {
            throw new BadRequest('Save the file as UTF-8 CSV, up to 1 MB.');
        }
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents);
        rewind($stream);
        $rows = $errors = [];
        $line = 1;
        try {
            $separator = ',';
            $header = fgets($stream) ?: '';
            if (!str_contains($header, ',') && str_contains($header, ';')) $separator = ';';
            rewind($stream);
            while (($row = fgetcsv($stream, separator: $separator, escape: '')) !== false) {
                if (count($rows) > 500) throw new BadRequest('Split the file into batches of up to 500 data rows.');
                foreach ($row as $value) {
                    if (mb_strlen((string) $value) > 4000) $errors[$line] = 'A cell exceeds 4,000 characters.';
                }
                $rows[$line] = $row;
                $line += 1 + array_sum(array_map(static fn ($value) => substr_count((string) $value, "\n"), $row));
            }
        } finally {
            fclose($stream);
        }
        return [$rows, $errors];
    }
}
