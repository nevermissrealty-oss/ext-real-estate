<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use DateTimeImmutable;
use Espo\Core\Exceptions\BadRequest;
use Espo\ORM\Entity;

final class LoopNetData
{
    public const SPECS = [
        'eliAvailableSf' => 'Available SF', 'eliBuildingSf' => 'Building SF', 'eliClearHeight' => 'Clear height (ft)',
        'eliDocks' => 'Loading docks', 'eliAskingRent' => 'Asking rent', 'eliRentBasis' => 'Rent basis',
    ];

    public static function address(Entity $property): array
    {
        return ['street' => trim((string) $property->get('addressStreet')), 'town' => trim((string) $property->get('addressCity')),
            'state' => strtoupper(trim((string) $property->get('addressState'))),
            'zip' => substr(trim((string) $property->get('addressPostalCode')), 0, 5)];
    }

    public static function complete(array $address): bool
    {
        return preg_match('/^\d+[a-z]?(?:-\d+[a-z]?)?\s+\S/i', $address['street']) === 1 &&
            $address['town'] !== '' && preg_match('/^[A-Z]{2}$/D', $address['state']) === 1;
    }

    public static function blank(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    public static function validate(array $input, array $expected, DateTimeImmutable $today): array
    {
        $address = (array) ($input['address'] ?? []);
        foreach (['street', 'town', 'state', 'zip'] as $key) {
            if ($key === 'zip' && $expected[$key] === '') continue;
            if (!is_string($address[$key] ?? null) ||
                self::normalize($address[$key]) !== self::normalize($expected[$key])) {
                throw new BadRequest('LoopNet did not return an exact address match.');
            }
        }
        $source = $input['source'] ?? null;
        $kind = $input['kind'] ?? null;
        $pattern = match ($kind) {
            'listing' => '~^https://(?:www\.)?loopnet\.com/listing/[^/?#]+/\d+/?$~iD',
            'off-market' => '~^https://(?:www\.)?loopnet\.com/property/[^/?#]+/[\w%.-]+/?$~iD',
            default => throw new BadRequest('Unsupported LoopNet source.'),
        };
        if (!is_string($source) || strlen($source) > 500 || !preg_match($pattern, $source)) {
            throw new BadRequest('Use a public LoopNet listing or property record URL.');
        }
        $date = $input['date'] ?? null;
        if ($date !== null) {
            $parsed = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
            if (!$parsed || $parsed->format('Y-m-d') !== $date || $date > $today->format('Y-m-d')) {
                throw new BadRequest('Incorrect LoopNet source date.');
            }
        }
        if ($kind === 'off-market' && (!$date || $date <= $today->modify('-3 years')->format('Y-m-d'))) {
            throw new BadRequest('Off-market records require a source update less than three years old.');
        }

        $values = [];
        $facts = (array) ($input['specs'] ?? []);
        foreach (['eliAvailableSf' => 20000000, 'eliBuildingSf' => 20000000, 'eliClearHeight' => 500, 'eliDocks' => 10000] as $key => $max) {
            if ($kind === 'off-market' && $key === 'eliAvailableSf') continue;
            $value = $facts[$key] ?? null;
            $integer = $key !== 'eliClearHeight';
            if ((is_int($value) || (!$integer && is_float($value))) && $value >= ($key === 'eliDocks' ? 0 : 1) && $value <= $max) {
                $values[$key] = $value;
            }
        }
        $amount = $facts['eliAskingRent'] ?? null;
        $basis = $facts['eliRentBasis'] ?? null;
        if ($kind === 'listing' && (is_int($amount) || is_float($amount)) && $amount > 0 && $amount <= 100000000 &&
            in_array($basis, ['USD/SF/year', 'USD/month', 'USD/year'], true)) {
            $values += ['eliAskingRent' => $amount, 'eliRentBasis' => $basis];
        }
        $photos = [];
        $images = $input['photos'] ?? [];
        if (!is_array($images) || count($images) > 3) {
            throw new BadRequest('A proposal may contain up to three photos.');
        }
        foreach ($images as $image) {
            $image = (array) $image;
            $base64 = $image['data'] ?? null;
            $url = $image['url'] ?? null;
            if (!is_string($url) || strlen($url) > 700 || !preg_match('~^https://images\d*\.loopnet\.com/[^?#\s]+$~iD', $url) ||
                !is_string($base64) || strlen($base64) > 950000) {
                throw new BadRequest('Invalid LoopNet photo.');
            }
            $bytes = base64_decode($base64, true);
            $info = $bytes === false ? false : @getimagesizefromstring($bytes);
            if (!$info || $info[0] > 4096 || $info[1] > 4096 || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
                throw new BadRequest('Only bounded JPEG, PNG, or WebP photos are supported.');
            }
            $photos[hash('sha256', $bytes)] = ['url' => $url, 'mime' => $info['mime'], 'data' => base64_encode($bytes)];
        }
        if (!$values && !$photos) throw new BadRequest('No verifiable property facts or photos were found.');

        return ['source' => $source, 'kind' => $kind, 'date' => $date, 'address' => $expected, 'specs' => $values,
            'photos' => array_values($photos)];
    }

    private static function normalize(string $value): string
    {
        $value = strtolower(trim(preg_replace('/[.,]+/', '', $value)));
        $value = preg_replace('/\s+/', ' ', $value);
        return preg_replace_callback('/\b(street|road|avenue|drive|court|boulevard|lane|place|parkway|highway|terrace|way)$/D',
            fn ($m) => ['street' => 'st', 'road' => 'rd', 'avenue' => 'ave', 'drive' => 'dr', 'court' => 'ct',
                'boulevard' => 'blvd', 'lane' => 'ln', 'place' => 'pl', 'parkway' => 'pkwy', 'highway' => 'hwy',
                'terrace' => 'ter', 'way' => 'way'][$m[0]], $value);
    }
}
