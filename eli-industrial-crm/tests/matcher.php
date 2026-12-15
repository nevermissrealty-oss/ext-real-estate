<?php

declare(strict_types=1);

use Espo\Modules\EliIndustrialCRM\Tools\Matcher;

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
echo "Industrial matcher cases passed.\n";
