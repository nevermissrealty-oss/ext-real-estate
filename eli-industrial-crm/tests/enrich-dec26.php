<?php

declare(strict_types=1);

namespace Espo\Core\Exceptions {
    class BadRequest extends \RuntimeException {}
}

namespace {
    use Espo\Modules\EliIndustrialCRM\Tools\ListingRefresh;
    use Espo\Modules\EliIndustrialCRM\Tools\LoopNetData;

    $tools = __DIR__ . '/../src/files/custom/Espo/Modules/EliIndustrialCRM/Tools';
    require "$tools/ListingRefresh.php";
    require "$tools/LoopNetData.php";
    $check = static function (bool $ok, string $label): void {
        if (!$ok) throw new RuntimeException($label);
    };
    foreach ([[false, 5], ['', 5], ['20', 5], ['6', 5], ['3', 3], ['0', 1], ['oops', 5]] as [$value, $expected]) {
        $check(ListingRefresh::runLimit($value) === $expected, 'Configured run limit');
    }
    $address = ['street' => '60 Kingsbridge Rd', 'town' => 'Piscataway', 'state' => 'NJ', 'zip' => '08854'];
    $candidate = ['source' => 'https://www.cbre.com/properties/test', 'kind' => 'listing',
        'address' => ['street' => '60 Kingsbridge Road'] + $address, 'specs' => [
            'eliAvailableSf' => 200, 'eliBuildingSf' => 100, 'eliClearHeight' => 48, 'eliAskingRent' => 34,
            'eliRentBasis' => 'USD/SF/year', 'eliDocks' => 0, 'eliInteriorDocks' => 3, 'eliDriveIns' => 1,
        ]];
    $today = new DateTimeImmutable('2026-12-26');
    $valid = LoopNetData::validate($candidate, $address, $today);
    $check(!isset($valid['specs']['eliAvailableSf'], $valid['specs']['eliBuildingSf']), 'Contradictory areas held');
    $check(str_contains($valid['notes'][0], '200 SF exceeds building 100 SF'), 'Both values retained');
    $check($valid['specs']['eliDocks'] === 0 && $valid['specs']['eliInteriorDocks'] === 3 &&
        $valid['specs']['eliDriveIns'] === 1, 'Dock types stay separate and explicit zero survives');
    $check(LoopNetData::warning('eliClearHeight', 48) !== null && LoopNetData::warning('eliAskingRent', 34) !== null &&
        LoopNetData::warning('eliClearHeight', 45) === null, 'Height and rent sanity flags');
    $candidate['specs']['eliRentBasis'] = 'USD/month';
    $check(!isset(LoopNetData::validate($candidate, $address, $today)['specs']['eliAskingRent']), 'Monthly rent never stages');
    $candidate['kind'] = 'off-market';
    $candidate['date'] = '2025-05-05';
    $historic = LoopNetData::validate($candidate, $address, $today);
    $check($historic['date'] === '2025-05-05' && !isset($historic['specs']['eliAskingRent']) &&
        !isset($historic['specs']['eliAvailableSf']), 'Off-market retains source date without current rent or availability');
    echo "Enrichment limit and server validation cases passed.\n";
}
