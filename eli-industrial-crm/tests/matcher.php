<?php

declare(strict_types=1);

use Espo\Modules\EliIndustrialCRM\Tools\Matcher;

require __DIR__ . '/../src/files/custom/Espo/Modules/EliIndustrialCRM/Tools/MatchLocation.php';
require __DIR__ . '/../src/files/custom/Espo/Modules/EliIndustrialCRM/Tools/Matcher.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$matcher = new Matcher();
$requirement = [
    'eliTransaction' => 'Lease', 'eliMinSf' => 20000, 'eliMaxSf' => 25000,
    'eliDocks' => 2, 'eliClearHeight' => 28, 'eliTowns' => 'Eli Demo Town',
];
$property = [
    'id' => 'one', 'name' => 'FAKE Warehouse', 'eliOffering' => 'Lease', 'status' => 'Available',
    'eliAvailableSf' => 24000, 'eliClearHeight' => 30, 'eliDocks' => 3, 'addressCity' => 'eli demo town',
    'eliDivisibility' => 'Whole', 'eliAskingRent' => 14, 'eliRentBasis' => 'USD/SF/year',
];
$evaluate = static fn (array $r, array $p): array => $matcher->evaluate($r, $p, '2026-01-01');
$valid = $evaluate($requirement, $property);
expect($valid['eligible'] && count($valid['passed']) >= 6, 'Complete property requires reasons and should match');
foreach (['Leased', 'Sold', 'Off Market', null] as $status) {
    expect(!$evaluate($requirement, array_replace($property, ['status' => $status]))['eligible'],
        'Only Available properties are eligible');
}
$blank = $evaluate($requirement, array_replace($property, ['eliClearHeight' => null]));
expect(!$blank['eligible'] && str_contains(implode(' ', $blank['missing']), '28 ft'), 'Blank height must fail');
expect(!$evaluate(['eliTransaction' => 'Lease'], $property)['eligible'], 'No criteria must never match');
expect(!$evaluate($requirement, array_replace($property, ['eliOffering' => 'Sale']))['eligible'], 'Sale must fail a lease requirement');
$cheap = $evaluate($requirement, array_replace($property, ['eliDocks' => 1, 'eliAskingRent' => 5]));
expect(!$cheap['eligible'] && $cheap['failed'] && $cheap['comparablePrice'] === null, 'Cheap failed property is never ranked');
$preferred = $requirement + ['eliRail' => 'Yes', 'eliPreferences' => ['eliRail']];
$better = $evaluate($preferred, $property + ['eliRail' => 'Yes']);
$worse = $evaluate($preferred, array_replace($property, ['eliRail' => 'No', 'eliAskingRent' => 8]));
expect($matcher->compare($better, $worse) < 0, 'Better eligible physical fit beats price');
$zero = $evaluate($requirement + ['eliDriveIns' => 1], $property + ['eliDriveIns' => 0]);
expect(str_contains(implode(' ', $zero['failed']), 'Drive-ins: 0'), 'Known zero must be recognized as a failed spec');
$divisible = array_replace($property, [
    'eliDivisibility' => 'Divisible', 'eliDivisibleMin' => 15000, 'eliDivisibleMax' => 30000,
]);
expect($evaluate($requirement, $divisible)['eligible'], 'Verified divisible size intersects');
expect(!$evaluate($requirement, array_replace($divisible, ['eliAvailableSf' => 19000]))['eligible'], 'Cap divisible size at actual availability');
expect(!$evaluate($requirement, array_replace($divisible, ['eliDivisibleMax' => null]))['eligible'], 'Explicit Divisible requires verified range');
$assumedWhole = $evaluate($requirement, array_replace($property, ['eliDivisibility' => null]));
expect($assumedWhole['eligible'] && str_contains(implode(' ', $assumedWhole['passed']), 'Whole, assumed'), 'Blank divisibility is Whole assumed');
expect(!$evaluate($requirement, array_replace($property, ['eliDivisibility' => '', 'eliAvailableSf' => 100000]))['eligible'], 'Blank divisibility cannot split a larger building');
$sale = array_replace($property, ['eliOffering' => 'Sale', 'eliSaleQuote' => '150', 'eliSaleBasis' => 'Unverified']);
$buyer = array_replace($requirement, ['eliTransaction' => 'Buy']);
$ambiguous = $evaluate($buyer, $sale);
expect($ambiguous['eligible'] && $ambiguous['warnings'] && $ambiguous['comparablePrice'] === null, 'Ambiguity is flagged but cannot give price credit');
$budgeted = $buyer + ['eliBudgetHard' => true, 'eliBudget' => 200000, 'eliBudgetBasis' => 'USD total'];
expect(!$evaluate($budgeted, $sale)['eligible'], 'Unverified quote fails an explicit budget cap');
try {
    $evaluate(array_replace($requirement, ['eliMaxSf' => 10000]), $property);
    throw new RuntimeException('Contradictory ranges should have been rejected');
} catch (InvalidArgumentException) {
    // Expected.
}
$edison = array_replace($property, ['addressCity' => 'Edison Township', 'addressState' => 'NJ', 'eliCounty' => null]);
$cityList = array_replace($requirement, ['eliTowns' => 'Central New Jersey — Edison, Newark']);
$countyList = array_replace($requirement, ['eliTowns' => 'Middlesex / Somerset']);
$hasReason = static fn (array $match, string $group, string $phrase): bool =>
    str_contains(implode(' ', $match[$group]), $phrase);
$townPass = $evaluate($cityList, $edison);
expect($townPass['eligible'] && $hasReason($townPass, 'passed', 'Town: Edison Township'), 'Town must match after regional prefix and separators');
$countyPass = $evaluate($countyList, $edison);
expect($countyPass['eligible'] && $hasReason($countyPass, 'passed', 'County: Middlesex'), 'County must match via a known NJ city');
$countyRecorded = array_replace($property, ['addressCity' => 'Unknown Place', 'eliCounty' => 'County of Somerset']);
expect($evaluate($countyList, $countyRecorded)['eligible'], 'County stored on the property is authoritative');

foreach (['Northern NJ: Newark and Edison area', 'Edison / Newark', 'Edison-Newark', 'Central NJ-Edison', 'Northern NJ and Edison', "Edison\nNewark",
    'Edison; Newark NJ', 'Edison | Newark', 'North-Central Jersey — Edison & Newark'] as $text) {
    expect($evaluate(array_replace($cityList, ['eliTowns' => $text]), $edison)['eligible'], "Recognize location expression $text");
}
foreach (['Counties of Middlesex and Somerset', 'Middlesex & Somerset Counties', 'Middlesex County / Somerset County',
    'Middlesex County or Newark', 'Middlesex Co., Somerset Co.', 'County of Middlesex', 'County of Middlesex or Newark'] as $text) {
    expect($evaluate(array_replace($countyList, ['eliTowns' => $text]), $edison)['eligible'], "Recognize county expression $text");
}

$peapack = array_replace($edison, ['addressCity' => 'Peapack-Gladstone']);
expect($evaluate(array_replace($cityList, ['eliTowns' => 'Peapack-Gladstone']), $peapack)['eligible'], 'A hyphen within a town name stays intact');

$bayonne = array_replace($edison, ['addressCity' => 'Bayonne', 'eliCounty' => 'Hudson']);
$woodbridge = array_replace($edison, ['addressCity' => 'Woodbridge', 'eliCounty' => 'Middlesex']);
foreach (['Edison, NJ', ' EDISON , n.j. ', 'Edison, Middlesex County',
    'Edison, Middlesex County, NJ', 'Edison, Middlesex Co., New Jersey'] as $text) {
    $qualified = array_replace($cityList, ['eliTowns' => $text]);
    expect($evaluate($qualified, $edison)['eligible'], "Qualified town matches: $text");
    expect(!$evaluate($qualified, $woodbridge)['eligible'], "County qualifier does not broaden town: $text");
}
foreach (['NJ', 'N.J.', 'New Jersey', 'Middlesex County', 'Middlesex County, NJ'] as $text) {
    $parsed = \Espo\Modules\EliIndustrialCRM\Tools\MatchLocation::parse($text);
    expect(!$parsed['towns'] && $parsed['literal'] === null, "State or county is not a town: $text");
}
$multiword = array_replace($edison, ['addressCity' => 'West Orange', 'eliCounty' => 'Essex']);
expect($evaluate(array_replace($cityList, ['eliTowns' => 'West Orange, Essex County, NJ']), $multiword)['eligible'],
    'A multi-word town survives county and state qualifiers');
expect($evaluate(array_replace($cityList, ['eliTowns' => 'Albany']), array_replace($edison, ['addressCity' => 'Albany', 'addressState' => 'NY']))['eligible'],
    'Non-NJ literal towns retain their existing behavior');
expect($hasReason($evaluate($cityList, $bayonne), 'failed', 'Town: Bayonne'), 'Wrong town fails with reason');
expect($hasReason($evaluate($countyList, $bayonne), 'failed', 'County: Hudson'), 'Wrong county fails with reason');
expect($hasReason($evaluate($cityList, array_replace($edison, ['addressCity' => ''])), 'missing', 'Town: Missing'), 'Blank city stays Missing');
expect($hasReason($evaluate($countyList, array_replace($edison, ['addressCity' => 'New Town'])), 'missing', 'County: Missing'),
    'Unknown city cannot imply county');
expect($hasReason($evaluate($countyList, array_replace($edison, ['addressState' => ''])), 'missing', 'County: Missing'),
    'County fallback requires a verified state');
expect(!$evaluate($countyList, array_replace($edison, ['addressState' => 'NY']))['eligible'], 'Other states cannot use NJ county fallback');

foreach (['', 'All'] as $text) {
    $all = $evaluate(array_replace($cityList, ['eliTowns' => $text]), $bayonne);
    expect($all['eligible'] && !$hasReason($all, 'warnings', 'Searching all towns'), 'All runs without a location warning');
}
foreach (['Northern NJ area', 'Central Jersey', 'Edison / TBD', 'Edison except Newark', 'Middlesex', 'Somerset',
    'Washington Township', 'Monroe Township', 'Edison / Unknown County', 'near Edison'] as $text) {
    $review = $evaluate(array_replace($cityList, ['eliTowns' => $text]), $edison);
    expect($review['eligible'] && $hasReason($review, 'warnings', 'Searching all towns'), "Unparseable location falls back to All: $text");
}
foreach ([
    'Bergen, Passaic, Essex, Morris counties NJ' => ['Bergen', 'Passaic', 'Essex', 'Morris'],
    'Bergen, Passaic, Essex, Morris, Hudson, Union counties, New Jersey' => ['Bergen', 'Passaic', 'Essex', 'Morris', 'Hudson', 'Union'],
] as $text => $counties) {
    $parsed = \Espo\Modules\EliIndustrialCRM\Tools\MatchLocation::parse($text);
    expect($parsed['counties'] === $counties && $parsed['review'] === null, "Parse every county: $text");
    foreach ($counties as $county) {
        expect($evaluate(array_replace($cityList, ['eliTowns' => $text]),
            array_replace($edison, ['eliCounty' => $county]))['eligible'], "Find properties in $county");
    }
}

$leased = array_replace($edison, ['status' => 'Leased']);
$cheap = array_replace($edison, ['eliDocks' => 1, 'eliAskingRent' => 1]);
$low = array_replace($edison, ['eliClearHeight' => null]);
$big = array_replace($edison, ['eliDivisibility' => '', 'eliAvailableSf' => 90000]);
foreach ([$leased, $cheap, $low, $big] as $candidate) {
    $excluded = $evaluate($countyList, $candidate);
    expect(!$excluded['eligible'] && $excluded['comparablePrice'] === null, 'Matching county cannot override physical gates or rank cheap rejects');
}
$unknown = $evaluate($countyList, array_replace($edison, ['eliOffering' => 'Unknown']));
expect(!$unknown['eligible'] && !$unknown['failed'] && $hasReason($unknown, 'missing', 'Transaction type: Missing'),
    'An explicitly unknown offering never passes the deal-type gate or counts as a conflicting offering.');
expect(!$evaluate(array_replace($countyList, ['eliTransaction' => 'Unknown']), $edison)['eligible'],
    'An explicitly unknown requirement deal type is not a match.');
echo "Industrial matcher cases passed.\n";

// Every allowed stage pair agrees with the metadata for its own pipeline.
require_once __DIR__ . '/../src/files/custom/Espo/Modules/EliIndustrialCRM/Tools/DealStage.php';
$stageClass = \Espo\Modules\EliIndustrialCRM\Tools\DealStage::class;
foreach ($stageClass::PIPELINES as $pipeline => $stages) {
    foreach ($stageClass::opportunityStages() as $from) {
        foreach ($stageClass::opportunityStages() as $to) {
            $expected = in_array($from, $stages, true) && in_array($to, $stages, true) &&
                $from !== $to && $from !== $stageClass::WON;
            expect($stageClass::canMoveOpportunity($pipeline, $from, $to) === $expected,
                "$pipeline move $from -> $to");
            expect(in_array($to, $stageClass::opportunityTransitions()[$pipeline][$from] ?? [], true) === $expected,
                "$pipeline metadata move $from -> $to");
        }
    }
}
