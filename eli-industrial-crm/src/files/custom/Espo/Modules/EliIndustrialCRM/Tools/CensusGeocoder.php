<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use CURLStringFile;

final class CensusGeocoder implements AddressGeocoder
{
    private const URL = 'https://geocoding.geo.census.gov/geocoder/locations/addressbatch';

    public function locate(array $addresses): array
    {
        $failed = array_fill_keys(array_keys($addresses), ['result' => 'error']);
        if (!$addresses || !function_exists('curl_init') || getenv('ELI_PRIVATE_FIXTURE') === '1') return $failed;

        $stream = fopen('php://temp', 'w+');
        try {
            foreach ($addresses as $key => $address) {
                fputcsv($stream, [(string) $key, ...array_values($address)], escape: '');
            }
            rewind($stream);
            $file = new CURLStringFile(stream_get_contents($stream), 'addresses.csv', 'text/csv');
        } finally {
            fclose($stream);
        }
        $curl = curl_init(self::URL);
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 7,
            CURLOPT_POSTFIELDS => ['addressFile' => $file, 'benchmark' => 'Public_AR_Current'],
        ]);
        $reply = curl_exec($curl);
        if (!is_string($reply) || strlen($reply) > 500000 || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            return $failed;
        }
        return self::parse($reply, array_keys($addresses), $addresses);
    }

    public static function parse(string $csv, array $keys, array $addresses = []): array
    {
        $results = array_fill_keys($keys, ['result' => 'error']);
        $seen = [];
        $stream = fopen('php://temp', 'w+');
        try {
            fwrite($stream, $csv);
            rewind($stream);
            while (($row = fgetcsv($stream, escape: '')) !== false) {
                $key = $row[0] ?? '';
                if (!isset($results[$key])) continue;
                if (isset($seen[$key])) {
                    $results[$key] = ['result' => 'error'];
                    continue;
                }
                $seen[$key] = true;
                $match = $row[2] ?? '';
                $precision = $row[3] ?? '';
                if (in_array($match, ['No_Match', 'Tie'], true) || ($match === 'Match' && $precision === 'Non_Exact')) {
                    $results[$key] = ['result' => 'noMatch'];
                    continue;
                }
                if ($match !== 'Match' || $precision !== 'Exact' || trim($row[4] ?? '') === '') continue;
                if (isset($addresses[$key])) {
                    $parts = array_map('trim', explode(',', $row[4]));
                    $state = $parts[count($parts) - 2] ?? '';
                    if (strcasecmp($state, $addresses[$key]['state']) !== 0) {
                        $results[$key] = ['result' => 'noMatch'];
                        continue;
                    }
                }
                $coordinates = explode(',', $row[5] ?? '');
                if (count($coordinates) !== 2) continue;
                [$longitude, $latitude] = $coordinates;
                if (PropertyLocation::valid($latitude, $longitude)) {
                    $results[$key] = ['result' => 'located', 'latitude' => (float) $latitude, 'longitude' => (float) $longitude];
                }
            }
        } finally {
            fclose($stream);
        }
        return $results;
    }
}
