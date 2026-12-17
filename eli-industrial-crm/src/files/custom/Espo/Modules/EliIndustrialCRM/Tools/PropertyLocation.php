<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\BadRequest;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Throwable;

final class PropertyLocation
{
    private const TYPE = 'RealEstateProperty';
    private const ADDRESS = [
        'street' => 'addressStreet', 'city' => 'addressCity', 'state' => 'addressState',
        'zip' => 'addressPostalCode', 'country' => 'addressCountry',
    ];
    public const SAVE_OPTION = 'eliGeocodeBackfill';

    public function __construct(
        private AddressGeocoder $geocoder,
        private Records $records,
        private Acl $acl,
        private EntityManager $entities,
    ) {}

    public static function valid(mixed $latitude, mixed $longitude): bool
    {
        return is_numeric($latitude) && is_numeric($longitude) && is_finite((float) $latitude) &&
            is_finite((float) $longitude) && abs((float) $latitude) <= 90 && abs((float) $longitude) <= 180;
    }

    public function updateOnSave(Entity $property): void
    {
        $moved = false;
        if (!$property->isNew()) {
            foreach (self::ADDRESS as $field) {
                $moved = $moved || $property->isAttributeChanged($field);
            }
        }
        $changed = $property->isAttributeChanged('eliLatitude') || $property->isAttributeChanged('eliLongitude');
        if (!$changed && $this->located($property) && $property->get('eliGeocodeSource') === 'Manual coordinates') {
            return;
        }
        if (!$moved && ($property->isNew() || $changed) && $this->located($property)) {
            $property->set(['eliGeocodeStatus' => 'Located', 'eliGeocodeSource' => 'Manual coordinates',
                'eliGeocodedAt' => gmdate('Y-m-d H:i:s')]);
            return;
        }
        if (!$moved && !$property->isNew()) {
            if ($changed) $this->apply($property, ['result' => 'manualMissing']);
            return;
        }
        $address = $this->address($property);
        $result = $address ? ($this->lookup(['1' => $address])[1] ?? ['result' => 'error']) : ['result' => 'incomplete'];
        $this->apply($property, $result);
    }

    public function canBackfill(): bool
    {
        return $this->acl->checkScope(self::TYPE, 'read') && $this->acl->checkScope(self::TYPE, 'edit') &&
            $this->acl->checkField(self::TYPE, 'address') &&
            $this->acl->checkField(self::TYPE, 'eliLatitude', 'edit') &&
            $this->acl->checkField(self::TYPE, 'eliLongitude', 'edit');
    }

    public function backfill(mixed $after = '', mixed $only = null): array
    {
        if (!$this->canBackfill()) throw new Forbidden();
        $counts = ['located' => 0, 'noMatch' => 0, 'error' => 0, 'incomplete' => 0, 'skipped' => 0, 'remaining' => 0];
        if (!is_string($after) || !preg_match('/^[a-zA-Z0-9_-]{0,36}$/D', $after)) {
            throw new BadRequest('Invalid geocode batch cursor.');
        }
        if ($only !== null && (!is_string($only) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $only))) {
            throw new BadRequest('Select a valid property.');
        }
        $batch = $ids = $candidates = [];
        foreach ($only === null ? $this->records->visible(self::TYPE) : [$this->records->read(self::TYPE, $only)] as $property) {
            if (strcmp($property->getId(), $after) <= 0 || $this->located($property) || !$this->acl->checkEntityEdit($property) || !trim((string) $property->get('addressStreet'))) continue;
            $address = $this->address($property);
            if (!$address) {
                if ($after === '') ++$counts['incomplete'];
                continue;
            }
            $candidates[$property->getId()] = $address;
        }
        ksort($candidates, SORT_STRING);
        $counts['remaining'] = max(0, count($candidates) - 50);
        foreach (array_slice($candidates, 0, 50, true) as $id => $address) {
            $key = count($batch) + 1;
            $ids[$key] = (string) $id;
            $batch[$key] = $address;
        }
        $counts['next'] = $counts['remaining'] ? end($ids) : null;
        foreach ($this->lookup($batch) as $key => $result) {
            try {
                $outcome = $this->entities->getTransactionManager()->run(function () use ($ids, $batch, $key, $result): string {
                    $property = $this->entities->getRDBRepository(self::TYPE)->forUpdate()->where(['id' => $ids[$key]])->findOne();
                    if (!$property || !$this->acl->checkEntityRead($property) || !$this->acl->checkEntityEdit($property) ||
                        $this->located($property) || $this->address($property) !== $batch[$key]) return 'skipped';
                    $outcome = $this->apply($property, $result);
                    if ($property->isAttributeChanged('eliGeocodeStatus') || $property->isAttributeChanged('eliLatitude') ||
                        $property->isAttributeChanged('eliLongitude')) {
                        $this->entities->saveEntity($property, ['silent' => true, self::SAVE_OPTION => true]);
                    }
                    return $outcome;
                });
                ++$counts[$outcome];
            } catch (Throwable) {
                ++$counts['error'];
            }
        }
        return $counts;
    }

    private function lookup(array $batch): array
    {
        if (!$batch) return [];
        try {
            return array_intersect_key($this->geocoder->locate($batch), $batch) +
                array_fill_keys(array_keys($batch), ['result' => 'error']);
        } catch (Throwable) {
            return array_fill_keys(array_keys($batch), ['result' => 'error']);
        }
    }

    private function address(Entity $property): ?array
    {
        $address = [];
        foreach (self::ADDRESS as $key => $attribute) {
            $address[$key] = trim(preg_replace('/\s+/u', ' ', (string) $property->get($attribute)) ?? '');
        }
        if (!in_array(strtolower($address['country']), ['', 'us', 'usa', 'united states', 'united states of america'], true) ||
            $address['street'] === '' || $address['city'] === '' || $address['state'] === '') return null;
        unset($address['country']);
        return $address;
    }

    private function located(Entity $property): bool
    {
        return self::valid($property->get('eliLatitude'), $property->get('eliLongitude'));
    }

    private function apply(Entity $property, array $result): string
    {
        $outcome = $result['result'] ?? 'error';
        if ($outcome === 'located' && self::valid($result['latitude'] ?? null, $result['longitude'] ?? null)) {
            $property->set(['eliLatitude' => $result['latitude'], 'eliLongitude' => $result['longitude'],
                'eliGeocodeStatus' => 'Located', 'eliGeocodeSource' => 'US Census (Exact address match)',
                'eliGeocodedAt' => gmdate('Y-m-d H:i:s')]);
            return 'located';
        }
        $status = match ($outcome) {
            'noMatch' => 'Missing — no exact Census address match',
            'incomplete' => 'Missing — enter a US street address, city and state',
            'manualMissing' => 'Missing — enter both latitude and longitude',
            default => 'Missing — Census lookup unavailable. Retry from Properties.',
        };
        $property->set(['eliLatitude' => null, 'eliLongitude' => null, 'eliGeocodeStatus' => $status,
            'eliGeocodeSource' => null, 'eliGeocodedAt' => null]);
        return in_array($outcome, ['noMatch', 'incomplete'], true) ? $outcome : 'error';
    }
}
