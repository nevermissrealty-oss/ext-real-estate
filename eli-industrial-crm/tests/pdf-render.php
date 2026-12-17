<?php

declare(strict_types=1);

if (getenv('ELI_PRIVATE_FIXTURE') !== '1' || $argc !== 2) {
    throw new RuntimeException('Use an explicitly designated disposable fixture.');
}
chdir($argv[1]);
require 'bootstrap.php';
$config = (new \Espo\Core\Application())->getContainer()->getByClass(\Espo\Core\Utils\Config::class);
if (!preg_match('/^eli_fixture(?:_[a-z0-9]+)?$/D', $config->get('database.dbname') ?? '')) {
    throw new RuntimeException('The PDF renderer test requires its dedicated synthetic database.');
}
$renderer = new \Espo\Modules\EliIndustrialCRM\Tools\ReportPdf();
$photo = file_get_contents('client/custom/modules/eli-industrial-crm/res/fixture-warehouse.png');
if (!$photo) throw new RuntimeException('Synthetic photo is unavailable.');
$sheet = [
    'name' => 'FAKE ' . str_repeat('long property name ', 13),
    'address' => str_repeat('FAKE Industrial Parkway ', 12),
    'specs' => array_fill(0, 22, ['Trailer parking spaces', 'FAKE ' . str_repeat('long value ', 8)]),
    'photo' => 'data:image/png;base64,' . base64_encode($photo),
    'coordinates' => [40.5, -74.4],
    'broker' => ['name' => 'Eli Harari', 'phone' => null, 'email' => null],
];
$countPages = static fn (string $pdf): int => preg_match_all('/\/Type\s*\/Page(?!s)\b/', $pdf);
$single = $renderer->sheets([$sheet]);
if (!str_starts_with($single, '%PDF-') || $countPages($single) !== 1) {
    throw new RuntimeException('Long full-photo sheet must remain one page.');
}
$sheet['photo'] = null;
$packet = $renderer->sheets(array_fill(0, 10, $sheet), 'FAKE requirement');
if (!str_starts_with($packet, '%PDF-') || $countPages($packet) !== 11) {
    throw new RuntimeException('Ten long sheets and cover must remain eleven pages.');
}
echo "PASS: full-photo and long-value one-page sheets; ten-sheet packet pagination.\n";
