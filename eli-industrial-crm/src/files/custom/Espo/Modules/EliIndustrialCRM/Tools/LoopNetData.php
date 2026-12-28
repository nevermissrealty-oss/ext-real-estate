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
        'eliDocks' => 'Exterior docks', 'eliInteriorDocks' => 'Interior docks', 'eliDriveIns' => 'Drive-ins', 'eliAskingRent' => 'Asking rent', 'eliRentBasis' => 'Rent basis',
    ];
    public const BROKERS = [
        'busselrealty.com', 'cbre.com', 'jll.com', 'cushmanwakefield.com', 'colliers.com', 'newmark.com',
        'lee-associates.com', 'kbcadvisors.com', 'hellerindustrial.com', 'greekdevelopment.com', 'centerpoint.com',
        'prologis.com', 'commercialsearch.com', 'commercialcafe.com', 'cityfeet.com', 'crexi.com',
    ];

    public static function domain(mixed $source): ?string
    {
        if (!is_string($source) || strlen($source) > 500 || !filter_var($source, FILTER_VALIDATE_URL)) return null;
        $parts = parse_url($source);
        $domain = preg_replace('/^www\./', '', strtolower($parts['host'] ?? ''));
        $path = $parts['path'] ?? '';
        if (($parts['scheme'] ?? '') !== 'https' || !$path || $path === '/' || isset($parts['port']) || isset($parts['query']) ||
            isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass']) ||
            preg_match('~/(?:login|sign-in|signin|sign-up|signup|accounts?|contacts?|people|professionals|agents?|brokers?|privacy)(?:/|$)~i', rawurldecode($path))) return null;
        return in_array($domain, ['loopnet.com', ...self::BROKERS], true) ? $domain : null;
    }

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
        self::assertAddress($input, $expected);
        $source = $input['source'] ?? null;
        $domain = self::domain($source);
        $kind = $input['kind'] ?? null;
        $pattern = match ($kind) {
            'listing' => '~^https://(?:www\.)?loopnet\.com/listing/[^/?#]+/\d+/?$~iD',
            'off-market' => '~^https://(?:www\.)?loopnet\.com/property/[^/?#]+/[\w%.-]+/?$~iD',
            default => throw new BadRequest('Unsupported property source.'),
        };
        $market = $input['market'] ?? ($kind === 'listing' ? 'active' : 'off-market');
        if (!$domain || ($domain === 'loopnet.com' && !preg_match($pattern, $source)) ||
            !in_array($market, ['active', 'off-market', 'sold', 'leased'], true) || ($market === 'active') !== ($kind === 'listing')) {
            throw new BadRequest('Use a supported public listing or property record URL.');
        }
        $date = $input['date'] ?? null;
        if ($date !== null) {
            $parsed = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
            if (!$parsed || $parsed->format('Y-m-d') !== $date || $date > $today->format('Y-m-d')) {
                throw new BadRequest('Incorrect property source date.');
            }
        }
        if ($kind === 'off-market' && (!$date || $date <= $today->modify('-3 years')->format('Y-m-d'))) {
            throw new BadRequest('This source requires an update less than three years old.');
        }

        $values = [];
        $facts = (array) ($input['specs'] ?? []);
        foreach (['eliAvailableSf' => 20000000, 'eliBuildingSf' => 20000000, 'eliClearHeight' => 500, 'eliDocks' => 10000, 'eliInteriorDocks' => 10000, 'eliDriveIns' => 10000] as $key => $max) {
            if ($kind === 'off-market' && $key === 'eliAvailableSf') continue;
            $value = $facts[$key] ?? null;
            $integer = $key !== 'eliClearHeight';
            if ((is_int($value) || (!$integer && is_float($value))) && $value >= (in_array($key, ['eliDocks', 'eliInteriorDocks', 'eliDriveIns'], true) ? 0 : 1) && $value <= $max) {
                $values[$key] = $value;
            }
        }
        $amount = $facts['eliAskingRent'] ?? null;
        $basis = $facts['eliRentBasis'] ?? null;
        if ($kind === 'listing' && (is_int($amount) || is_float($amount)) && $amount > 0 && $amount <= 100000000 &&
            $basis === 'USD/SF/year') {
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
            if (!is_string($url) || strlen($url) > 700 || !self::allowedPhoto($url, $domain) ||
                !is_string($base64) || strlen($base64) > 950000) {
                throw new BadRequest('Invalid source photo.');
            }
            $bytes = base64_decode($base64, true);
            $info = $bytes === false ? false : @getimagesizefromstring($bytes);
            if (!$info || $info[0] > 4096 || $info[1] > 4096 || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
                throw new BadRequest('Only bounded JPEG, PNG, or WebP photos are supported.');
            }
            $photos[hash('sha256', $bytes)] = ['url' => $url, 'mime' => $info['mime'], 'data' => base64_encode($bytes)];
        }
        $notes = self::notes($input['notes'] ?? []);
        if (isset($values['eliAvailableSf'], $values['eliBuildingSf']) && $values['eliAvailableSf'] > $values['eliBuildingSf']) {
            $notes[] = "Area held: available {$values['eliAvailableSf']} SF exceeds building {$values['eliBuildingSf']} SF.";
            unset($values['eliAvailableSf'], $values['eliBuildingSf']);
        }
        if (!$values && !$photos && !$notes) throw new BadRequest('No verifiable property facts or photos were found.');

        return ['source' => $source, 'kind' => $kind, 'market' => $market, 'date' => $date, 'address' => $expected, 'specs' => $values,
            'notes' => $notes, 'marketSpecs' => self::marketSpecs($facts), 'photos' => array_values($photos)];
    }

    private static function notes(mixed $input): array
    {
        return is_array($input) ? array_values(array_map(
            static fn (string $note): string => mb_substr($note, 0, 800),
            array_filter(array_slice($input, 0, 25), 'is_string'),
        )) : [];
    }

    public static function warning(string $key, mixed $value): ?string
    {
        return match (true) {
            $key === 'eliClearHeight' && ($value < 8 || $value > 45) => 'Outside the usual 8–45 ft range.',
            $key === 'eliAskingRent' && ($value < 3 || $value > 30) => 'Outside the usual $3–30/SF/year range.',
            default => null,
        };
    }

    public static function assertAddress(array $input, array $expected): void
    {
        $address = (array) ($input['address'] ?? []);
        foreach (['street', 'town', 'state', 'zip'] as $key) {
            if ($key === 'zip' && $expected[$key] === '') continue;
            if (!is_string($address[$key] ?? null) ||
                self::normalize($address[$key]) !== self::normalize($expected[$key])) {
                throw new BadRequest('The source did not return an exact address match.');
            }
        }
    }

    public static function marketSpecs(array $facts): array
    {
        $result = [];
        foreach (['eliSaleTotal' => 1000000000, 'eliSalePerSf' => 1000000, 'eliAvailableSf' => 20000000] as $key => $max) {
            $value = $facts[$key] ?? null;
            if ((is_int($value) || ($key !== 'eliAvailableSf' && is_float($value))) && $value > 0 && $value <= $max) $result[$key] = $value;
        }
        $rent = $facts['eliAskingRent'] ?? null;
        if ((is_int($rent) || is_float($rent)) && $rent > 0 && $rent <= 100000000 &&
            in_array($facts['eliRentBasis'] ?? null, ['USD/SF/year', 'USD/month', 'USD/year'], true)) {
            $result += ['eliAskingRent' => $rent, 'eliRentBasis' => $facts['eliRentBasis']];
        }
        return $result;
    }

    private static function allowedPhoto(string $url, string $domain): bool
    {
        return $domain === 'loopnet.com' ? (bool) preg_match('~^https://images[1-4]?\.loopnet\.com/[^?#\s]+$~iD', $url) :
            self::domain($url) === $domain;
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
