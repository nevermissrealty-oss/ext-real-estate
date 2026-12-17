<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Dompdf\Dompdf;
use Dompdf\Options;

final class ReportPdf
{
    /** @param list<array> $sheets */
    public function sheets(array $sheets, ?string $cover = null): string
    {
        $e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $clip = static fn (mixed $value, int $width): string =>
            mb_strimwidth((string) $value, 0, $width, '…', 'UTF-8');
        $logo = @file_get_contents('client/custom/modules/eli-industrial-crm/res/bussel-realty.png');
        $brand = $logo ? '<img class="logo" src="data:image/png;base64,' . base64_encode($logo) .
            '" alt="Bussel Realty"> <span class="brand-name">BUSSEL REALTY</span>' :
            '<span class="brand">BUSSEL REALTY</span>';
        $pages = [];
        if ($cover !== null) {
            $list = '';
            foreach ($sheets as $sheet) {
                $list .= '<li>' . $e($clip($sheet['name'], 72)) .
                    ($sheet['address'] ? ' · ' . $e($clip($sheet['address'], 90)) : '') . '</li>';
            }
            $pages[] = '<section class="cover">' . $brand .
                '<div class="eyebrow">INDUSTRIAL REAL ESTATE</div><h1>Property packet</h1><p class="cover-title">' .
                $e($cover) . '</p><p>' . count($sheets) . ' selected properties</p><ol>' . $list .
                '</ol><p>Property details follow on the individual sheets.</p></section>';
        }
        foreach ($sheets as $sheet) {
            $abbreviated = mb_strwidth($sheet['name'], 'UTF-8') > 140 ||
                mb_strwidth($sheet['address'], 'UTF-8') > 160;
            $rows = '';
            foreach (array_chunk($sheet['specs'], 2) as $pair) {
                $rows .= '<tr>';
                foreach ($pair as [$label, $value]) {
                    $abbreviated = $abbreviated || mb_strwidth((string) $value, 'UTF-8') > 28;
                    $rows .= '<td class="label">' . $e($label) . '</td><td class="value">' . $e($clip($value, 28)) . '</td>';
                }
                if (count($pair) === 1) $rows .= '<td></td><td></td>';
                $rows .= '</tr>';
            }
            $photo = $sheet['photo'] ? '<div class="hero"><img src="' . $e($sheet['photo']) . '" alt="Property photo"></div>' : '';
            $location = '';
            if ($sheet['coordinates']) {
                [$lat, $lon] = $sheet['coordinates'];
                $url = 'https://www.openstreetmap.org/?mlat=' . rawurlencode((string) $lat) .
                    '&amp;mlon=' . rawurlencode((string) $lon) . '#map=15/' .
                    rawurlencode((string) $lat) . '/' . rawurlencode((string) $lon);
                $location = '<div class="location"><strong>LOCATION</strong> &nbsp; ' .
                    $e(sprintf('%.6f, %.6f', $lat, $lon)) . ' &nbsp; <a href="' . $url . '">Open location map</a></div>';
            }
            $broker = $sheet['broker'];
            $contactValues = array_filter([
                $broker['name'], $broker['phone'] ?? null, $broker['email'] ?? null,
            ], static fn ($value) => $value !== null && $value !== '');
            foreach ($contactValues as $value) $abbreviated = $abbreviated || mb_strwidth((string) $value, 'UTF-8') > 80;
            $contact = implode(' &nbsp; · &nbsp; ', array_map(static fn ($value) => $e($clip($value, 80)), $contactValues));
            $pages[] = '<section class="sheet"><header>' . $brand . '<div class="eyebrow">INDUSTRIAL PROPERTY</div></header>' .
                '<h1>' . $e($clip($sheet['name'], 140)) . '</h1>' .
                ($sheet['address'] ? '<p class="address">' . $e($clip($sheet['address'], 160)) . '</p>' : '') .
                '<h2>PROPERTY SPECIFICATIONS</h2><table class="specs">' . $rows . '</table>' .
                $photo . $location . '<div class="broker"><strong>YOUR BROKER</strong><br>' . $contact . '</div>' .
                ($abbreviated ? '<p class="abbreviated">Some text is abbreviated; see the CRM record for full details.</p>' : '') .
                '</section>';
        }
        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $pdf = new Dompdf($options);
        $pdf->setPaper('letter', 'portrait');
        $body = implode('<div class="page-break"></div>', $pages);
        $pdf->loadHtml(<<<HTML
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><style>
@page { margin: 26pt 35pt 34pt; }
body { font-family: "DejaVu Sans", sans-serif; font-size: 9pt; color: #142c43; }
.page-break { page-break-after: always; }
header { height: 41pt; border-bottom: 2pt solid #225477; }
.logo { max-width: 100pt; max-height: 34pt; background: #142c43; padding: 4pt; vertical-align: middle; }
.brand-name { color: #142c43; font-size: 12pt; font-weight: bold; vertical-align: middle; }
.brand { font-weight: bold; font-size: 13pt; }
.eyebrow { color: #346482; font-size: 8pt; letter-spacing: 1pt; margin-top: 4pt; }
h1 { font-size: 19pt; line-height: 1.1; margin: 9pt 0 3pt; }
.address { color: #4d6578; font-size: 10pt; margin: 0 0 7pt; }
h2 { font-size: 9pt; letter-spacing: .8pt; color: #245782; border-bottom: .5pt solid #b7cad6; margin: 9pt 0 3pt; padding-bottom: 3pt; }
.specs { width: 100%; table-layout: fixed; border-collapse: collapse; }
.specs td { padding: 2pt 3pt; font-size: 8pt; line-height: 10pt; vertical-align: top; border-bottom: .3pt solid #e0e8ed; word-wrap: break-word; }
.label { color: #536b7b; width: 21%; }
.value { font-weight: bold; width: 29%; }
.hero { margin-top: 7pt; height: 95pt; text-align: center; background: #eef3f5; }
.hero img { max-width: 100%; max-height: 95pt; }
.location { margin-top: 7pt; font-size: 8pt; color: #385b71; }
.location a { color: #245782; }
.broker { margin-top: 9pt; border-top: 1pt solid #b7cad6; padding-top: 5pt; font-size: 9pt; }
.broker strong { color: #245782; font-size: 8pt; }
.abbreviated { font-size: 7pt; color: #536b7b; }
.cover .logo { max-height: 45pt; max-width: 135pt; }
.cover .eyebrow { margin-top: 28pt; }
.cover h1 { font-size: 29pt; margin: 8pt 0; }
.cover-title { font-size: 14pt; }
.cover li { padding: 3pt 0; }
footer { position: fixed; bottom: -22pt; left: 0; right: 0; color: #71818d; font-size: 7pt; border-top: .5pt solid #dbe5eb; padding-top: 4pt; }
</style></head><body><footer>BUSSEL REALTY · Powered by EspoCRM</footer>$body</body></html>
HTML, 'UTF-8');
        $pdf->render();
        return $pdf->output();
    }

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
    footer { position: fixed; bottom: -22pt; left: 0; right: 0; color: #71818d; font-size: 7pt; border-top: .5pt solid #dbe5eb; padding-top: 4pt; }
</style>
</head>
<body>
<footer>BUSSEL REALTY · Powered by EspoCRM</footer>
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
