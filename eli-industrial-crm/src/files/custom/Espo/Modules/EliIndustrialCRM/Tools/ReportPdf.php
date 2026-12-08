<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Dompdf\Dompdf;
use Dompdf\Options;

final class ReportPdf
{
    public function render(array $report): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $columns = '<th>' . implode('</th><th>', array_map($escape, $report['columns'])) . '</th>';
        $rows = '';
        foreach ($report['rows'] as $row) {
            $rows .= '<tr><td>' . implode('</td><td>', array_map($escape, $row)) . '</td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="' . count($report['columns']) . '">No records for this report.</td></tr>';
        }
        $title = $escape($report['title']);
        $note = $escape($report['note'] ?? '');
        $warning = !empty($report['hasMissing']) ? '<p class="note">Some specifications are not entered. Verify before sharing.</p>' : '';

        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $pdf = new Dompdf($options);
        $pdf->setPaper('letter', count($report['columns']) > 4 ? 'landscape' : 'portrait');
        $pdf->loadHtml(<<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 34pt; }
    body { font: 10pt "DejaVu Sans", sans-serif; color: #142c43; }
    .brand { font-size: 9pt; font-weight: bold; letter-spacing: 1pt; color: #245782; }
    h1 { margin: 4pt 0 12pt; font-size: 21pt; }
    .note { color: #526779; }
    table { width: 100%; table-layout: fixed; border-collapse: collapse; }
    th, td { border: 0.5pt solid #d7e1e9; padding: 5pt 7pt; text-align: left; vertical-align: top; word-wrap: break-word; }
    th { background: #e8f1f8; }
    thead { display: table-header-group; }
</style>
</head>
<body>
<div class="brand">BUSSEL REALTY · INDUSTRIAL</div>
<h1>$title</h1>
$warning
<p class="note">$note</p>
<table><thead><tr>$columns</tr></thead><tbody>$rows</tbody></table>
</body>
</html>
HTML, 'UTF-8');
        $pdf->render();

        return $pdf->output();
    }
}
