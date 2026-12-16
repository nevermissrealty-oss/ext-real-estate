<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Espo\Core\Exceptions\BadRequest;
use ZipArchive;

final class ConnectorPreview
{
    public function __construct(private LeasePreview $leases, private Matcher $matcher) {}

    public function preview(array $input): array
    {
        $kind = $input['kind'] ?? null;
        if (!in_array($kind, ['lease', 'property'], true)) {
            throw new BadRequest('Choose a lease or property workbook.');
        }
        [$sheet, $rows] = $this->worksheet($input['workbook'] ?? null, $input['sheet'] ?? '', $input['range'] ?? '');
        if ($kind === 'lease') {
            $csv = fopen('php://temp', 'w+');
            try {
                foreach ($rows as $row) {
                    fputcsv($csv, $row, escape: '');
                }
                rewind($csv);
                return ['sheet' => $sheet] + $this->leases->preview(stream_get_contents($csv));
            } finally {
                fclose($csv);
            }
        }

        $header = array_shift($rows);
        $aliases = [
            'name' => ['property', 'property name', 'name'], 'addressStreet' => ['address', 'street address', 'property address'],
            'addressCity' => ['city', 'town'], 'eliOffering' => ['deal type', 'offering', 'transaction'],
            'status' => ['status', 'property status'], 'type' => ['type', 'property type'],
            'eliDivisibility' => ['divisibility', 'space configuration'],
            'eliAvailableSf' => ['available sf', 'square footage', 'sf'], 'eliClearHeight' => ['clear height', 'clear ht'],
            'eliDocks' => ['docks', 'loading docks'], 'eliDriveIns' => ['drive ins', 'drive in doors'],
        ];
        $numbers = ['eliAvailableSf', 'eliClearHeight', 'eliDocks', 'eliDriveIns'];
        $mapping = [];
        foreach ($header as $column => $label) {
            $key = trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($label)));
            foreach ($aliases as $field => $names) {
                if (in_array($key, $names, true)) {
                    if (isset($mapping[$field])) throw new BadRequest('Use one column for each property field.');
                    $mapping[$field] = $column;
                }
            }
        }
        $minimum = $input['minimumSf'] ?? '1';
        if (!is_scalar($minimum) || !preg_match('/^[1-9][0-9]{0,8}$/D', (string) $minimum)) {
            throw new BadRequest('Enter a positive minimum available SF for the preview check.');
        }
        $transaction = $input['transaction'] ?? 'Lease';
        if (!in_array($transaction, ['Lease', 'Buy'], true)) {
            throw new BadRequest('Choose Buy or Lease for the preview check.');
        }
        $result = $seen = [];
        $duplicates = 0;
        foreach ($rows as $i => $cells) {
            $row = $flags = [];
            foreach ($aliases as $field => [$label]) {
                $value = trim($cells[$mapping[$field] ?? -1] ?? '');
                if (in_array($field, $numbers, true) && $value !== '' && !preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,6})?$/D', $value)) {
                    $flags[] = "Invalid $label";
                    $value = '';
                }
                if ($value === '') $flags[] = "Missing $label";
                $row[$field] = $value === '' ? null : $value;
            }
            $address = mb_strtolower(trim(preg_replace('/[\s,.]+/u', ' ', ($row['addressStreet'] ?? '') . ' ' . ($row['addressCity'] ?? ''))));
            $duplicate = $seen[$address] ?? null;
            if ($address !== '' && $duplicate === null) $seen[$address] = $i + 2;
            $duplicates += (int) ($duplicate !== null);
            $fit = $this->matcher->evaluate(['eliTransaction' => $transaction, 'eliMinSf' => (int) $minimum], $row, gmdate('Y-m-d'));
            $result[] = ['row' => $i + 2, 'values' => $row, 'flags' => [...$flags, ...$fit['missing'], ...$fit['failed']],
                'eligible' => $fit['eligible'], 'duplicateOf' => $duplicate];
        }
        return ['sheet' => $sheet, 'rowCount' => count($result), 'duplicateCount' => $duplicates,
            'mapping' => array_map(static fn (int $i) => $header[$i], $mapping), 'rows' => $result];
    }

    public function worksheet(mixed $encoded, mixed $sheet, mixed $range = '', bool $forImport = false): array
    {
        if (!is_string($encoded) || strlen($encoded) > 1_400_000 ||
            !is_string($data = base64_decode($encoded, true)) || strlen($data) > 1_048_576) {
            throw new BadRequest('Choose an XLSX workbook up to 1 MB.');
        }
        $file = tmpfile();
        if (!$file) throw new BadRequest('Workbook preview is temporarily unavailable.');
        $zip = new ZipArchive();
        try {
            fwrite($file, $data);
            if ($zip->open(stream_get_meta_data($file)['uri'], ZipArchive::RDONLY) !== true) {
                throw new BadRequest('Choose a valid XLSX workbook.');
            }
            try {
                return $this->rows($zip, $sheet, $range, $forImport);
            } finally {
                $zip->close();
            }
        } finally {
            fclose($file);
        }
    }

    private function rows(ZipArchive $zip, mixed $sheetName, mixed $range, bool $forImport): array
    {
        $bounds = [];
        if (!is_string($sheetName) || strlen($sheetName) > 120 || !is_string($range) ||
            ($range !== '' && !preg_match('/^([A-Z]{1,2})([1-9][0-9]{0,4}):([A-Z]{1,2})([1-9][0-9]{0,4})$/D', strtoupper($range), $bounds))) {
            throw new BadRequest('Enter a worksheet name and a rectangular range such as A1:F40.');
        }
        $workbook = $this->xml($zip, 'xl/workbook.xml');
        $rels = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
        $tab = null;
        foreach ($workbook->query('//*[local-name()="sheet"]') as $candidate) {
            if ($sheetName === '' || $candidate->getAttribute('name') === $sheetName) {
                $tab = $candidate;
                break;
            }
        }
        if (!$tab) throw new BadRequest('Worksheet not found.');
        $id = $tab->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
        $path = '';
        foreach ($rels->query('//*[local-name()="Relationship"]') as $rel) {
            if ($id !== '' && $rel->getAttribute('Id') === $id && $rel->getAttribute('TargetMode') !== 'External') {
                $path = $rel->getAttribute('Target');
                break;
            }
        }
        if (!preg_match('~^(?:/xl/)?worksheets/[a-zA-Z0-9_.-]+\.xml$~D', $path)) {
            throw new BadRequest('The worksheet format is unsupported.');
        }
        $strings = [];
        if ($zip->locateName('xl/sharedStrings.xml') !== false) {
            $shared = $this->xml($zip, 'xl/sharedStrings.xml');
            foreach ($shared->query('//*[local-name()="si"]') as $item) $strings[] = $this->textNodes($shared, $item);
        }
        $sheet = $this->xml($zip, $path[0] === '/' ? substr($path, 1) : "xl/$path");
        $grid = [];
        $errors = [];
        $dateStyles = [];
        if ($forImport && $zip->locateName('xl/styles.xml') !== false) {
            $styles = $this->xml($zip, 'xl/styles.xml');
            $dateFormats = [14, 15, 16, 17, 22];
            foreach ($styles->query('//*[local-name()="numFmt"]') as $format) {
                if (preg_match('/y/i', $format->getAttribute('formatCode')) &&
                    preg_match('/d/i', $format->getAttribute('formatCode'))) {
                    $dateFormats[] = (int) $format->getAttribute('numFmtId');
                }
            }
            foreach ($styles->query('//*[local-name()="cellXfs"]/*[local-name()="xf"]') as $index => $style) {
                if (in_array((int) $style->getAttribute('numFmtId'), $dateFormats, true)) $dateStyles[$index] = true;
            }
        }
        $date1904 = in_array($workbook->evaluate('string(//*[local-name()="workbookPr"]/@date1904)'), ['1', 'true'], true);
        $first = $bounds ? $this->column($bounds[1]) : 0;
        $last = $bounds ? $this->column($bounds[3]) : 99;
        $top = $bounds ? (int) $bounds[2] : 1;
        $bottom = $bounds ? (int) $bounds[4] : $top + 500;
        if ($first > $last || $top > $bottom || $last - $first >= 100 || $bottom - $top > 500) {
            throw new BadRequest('Use at most 100 columns and 500 data rows.');
        }
        foreach ($sheet->query('//*[local-name()="sheetData"]/*[local-name()="row"]/*[local-name()="c"]') as $cell) {
            if (!preg_match('/^([A-Z]{1,3})([1-9][0-9]*)$/D', $cell->getAttribute('r'), $pos)) continue;
            $col = $this->column($pos[1]);
            $row = (int) $pos[2];
            if ($row < $top || $col < $first) continue;
            if ($row > $bottom || $col > $last) {
                if (!$bounds) throw new BadRequest('Choose a range of at most 100 columns and 500 data rows.');
                continue;
            }
            $kind = $cell->getAttribute('t');
            $raw = $sheet->evaluate('string(*[local-name()="v"])', $cell);
            $value = match ($kind) {
                'inlineStr' => $this->textNodes($sheet, $cell),
                's' => $strings[(int) $raw] ?? '',
                'e' => '',
                default => $raw,
            };
            if ($forImport && ($kind === 'e' || $sheet->evaluate('boolean(*[local-name()="f"])', $cell))) {
                $errors[$row] = 'Replace formulas or Excel error cells with their final values.';
            }
            if ($forImport && ($kind === '' || $kind === 'n') && isset($dateStyles[(int) $cell->getAttribute('s')]) &&
                preg_match('/^\d{1,7}(?:\.0+)?$/D', $value) && (int) $value > 60 && (int) $value < 2_958_000) {
                $value = (new DateTimeImmutable($date1904 ? '1904-01-01' : '1899-12-30'))
                    ->modify('+' . (int) $value . ' days')->format('Y-m-d');
            }
            if (mb_strlen($value) > 4000) throw new BadRequest('A workbook cell exceeds the preview limit.');
            $grid[$row][$col] = trim($value);
        }
        if (!isset($grid[$top])) throw new BadRequest('Include a header row at the top of the selected range.');
        $last = $bounds ? $last : max(array_keys($grid[$top]));
        $headers = $grid[$top];
        ksort($grid);
        $rows = [];
        foreach ($grid as $line => $cells) {
            $row = [];
            for ($col = $first; $col <= $last; $col++) {
                $value = $cells[$col] ?? '';
                if (!$forImport && $line !== $top && preg_match('/expiry|expiration|lease end/i', $headers[$col] ?? '') &&
                    preg_match('/^[0-9]{1,5}$/D', $value) && (int) $value > 60) {
                    $value = (new DateTimeImmutable($date1904 ? '1904-01-01' : '1899-12-30'))
                        ->modify('+' . (int) $value . ' days')->format('Y-m-d');
                }
                $row[] = $value;
            }
            if ($forImport) $rows[$line] = $row;
            elseif (array_filter($row, static fn ($value) => $value !== '') !== []) $rows[] = $row;
        }
        if ($forImport) {
            if (isset($errors[$top])) throw new BadRequest('Use plain text for column headers.');
            return [$tab->getAttribute('name'), $rows, $errors];
        }
        if (!$rows || in_array('', $rows[0], true)) throw new BadRequest('Each selected column needs a header.');
        return [$tab->getAttribute('name'), $rows];
    }

    private function xml(ZipArchive $zip, string $path): DOMXPath
    {
        $info = $zip->statName($path);
        if (!$info || $info['size'] > 2_000_000) throw new BadRequest('Workbook XML is missing or too large.');
        $xml = $zip->getFromName($path, 2_000_001);
        $dom = new DOMDocument();
        if (!is_string($xml) || stripos($xml, '<!DOCTYPE') !== false ||
            !@$dom->loadXML($xml, LIBXML_NONET) || $dom->doctype) {
            throw new BadRequest('Workbook XML is invalid.');
        }
        return new DOMXPath($dom);
    }

    private function textNodes(DOMXPath $dom, DOMElement $node): string
    {
        $text = '';
        foreach ($dom->query('.//*[local-name()="t"]', $node) as $part) $text .= $part->textContent;
        return $text;
    }

    private function column(string $letters): int
    {
        $index = 0;
        foreach (str_split($letters) as $char) $index = $index * 26 + ord($char) - 64;
        return $index - 1;
    }
}
