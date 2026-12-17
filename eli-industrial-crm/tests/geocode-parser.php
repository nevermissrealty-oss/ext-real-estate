<?php

declare(strict_types=1);

use Espo\Modules\EliIndustrialCRM\Tools\CensusGeocoder;

$root = __DIR__ . '/../src/files/custom/Espo/Modules/EliIndustrialCRM/Tools/';
foreach (['AddressGeocoder', 'PropertyLocation', 'CensusGeocoder'] as $file) require $root . $file . '.php';

$results = CensusGeocoder::parse(<<<'CSV'
a,"synthetic input","Match","Exact","100 FAKE ST, EDISON, NJ, 00000","-74.39,40.52","1","L"
b,"synthetic input","Match","Non_Exact","100 FAKE ST, EDISON, NJ, 00000","-74.39,40.52","1","L"
c,"synthetic input","No_Match"
d,"synthetic input","Tie"
e,"synthetic input","Match","Exact","100 FAKE ST, EDISON, NJ, 00000","0,999","1","L"
f,"synthetic input","Match","Exact","100 FAKE ST, EDISON, NJ, 00000","-74.39,40.52","1","L"
f,"synthetic input","Match","Exact","100 FAKE ST, EDISON, NJ, 00000","-74.38,40.52","1","L"
h,"synthetic input","Match","Exact","100 FAKE ST, EDISON, NY, 00000","-74.39,40.52","1","L"
CSV, ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'], ['a' => ['state' => 'nj'], 'h' => ['state' => 'NJ']]);
$expected = ['a' => ['result' => 'located', 'latitude' => 40.52, 'longitude' => -74.39],
    'b' => ['result' => 'noMatch'], 'c' => ['result' => 'noMatch'], 'd' => ['result' => 'noMatch'],
    'e' => ['result' => 'error'], 'f' => ['result' => 'error'], 'g' => ['result' => 'error'], 'h' => ['result' => 'noMatch']];
if ($results !== $expected) throw new RuntimeException('Unexpected Census exact-match results.');
echo "Census payload parsing passed.\n";
