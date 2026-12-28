<?php

declare(strict_types=1);

use Espo\Modules\EliIndustrialCRM\Tools\QuickLogEvidence as Evidence;

$tools = __DIR__ . '/../src/files/custom/Espo/Modules/EliIndustrialCRM/Tools';
require "$tools/QuickLogLanguage.php";
require "$tools/QuickLogEvidence.php";
$test = static function (bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
};
$first = 'just called the listing broker richard about 1289 Rahway Ave, Avenel, NJ for joseph harari and he said the amount of sq ft available is only 10,000 sqft';
$facts = Evidence::brokerCall($first, '2026-12-26');
$test($facts['contact'] === 'richard' && $facts['client'] === 'joseph harari' &&
    $facts['street'] === '1289 Rahway Ave' && $facts['town'] === 'Avenel' && $facts['state'] === 'NJ', 'Roles and address');
$test(Evidence::availableSf($first) === 10000, 'Explicit available SF');
$second = Evidence::brokerCall(
    'broker Mr Richard 440 Richardson client Mr Peter pros: loading is excellent; cons: office is small; follow up Friday',
    '2026-12-26'
);
$test($second['contact'] === 'Richard' && $second['client'] === 'Peter' &&
    $second['pros'] === 'loading is excellent' && $second['cons'] === 'office is small' &&
    $second['followUp'] === '2027-01-01', 'Honorifics, pros, cons and follow-up');
foreach (['Needs 10,000 SF', 'about 10,000 SF available', 'between 9,000 and 10,000 SF available',
    '9,000 to 10,000 SF available', '10,000 SF not available', '10,000 SF available; 11,000 SF available'] as $sentence) {
    $test(Evidence::availableSf($sentence) === null, 'Do not infer SF from: ' . $sentence);
}
echo "PASS: Quick Log role, dates, notes, and available SF evidence cases.\n";
