<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

final class FixtureAddressGeocoder implements AddressGeocoder
{
    public function locate(array $addresses): array
    {
        $result = [];
        foreach ($addresses as $id => $address) {
            $street = $address['street'];
            $result[$id] = match (true) {
                str_contains($street, 'Backfill') && getenv('ELI_GEOCODE_TEST_BACKFILL') !== '1',
                    str_contains($street, 'Failure') => ['result' => 'error'],
                $street === '100 FAKE Map Road', $street === '300 FAKE Backfill Map Road' =>
                    ['result' => 'located', 'latitude' => 40.52, 'longitude' => -74.39],
                $street === '200 FAKE Map Road' => ['result' => 'located', 'latitude' => 40.53, 'longitude' => -74.38],
                default => ['result' => 'noMatch'],
            };
        }
        return $result;
    }
}
