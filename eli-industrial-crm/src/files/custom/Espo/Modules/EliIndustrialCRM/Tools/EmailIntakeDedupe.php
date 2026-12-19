<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\ORM\EntityManager;
use Espo\ORM\Entity;

final class EmailIntakeDedupe
{
    public function __construct(private EntityManager $entities) {}

    public function match(object $fields): array
    {
        $id = trim($fields->listingId ?? '');
        $street = self::street($fields->address ?? '');
        $city = self::tokens($fields->city ?? '');
        $state = self::tokens($fields->state ?? '');
        if ($id === '' || $street === '' || $city === '' || $state === '') {
            return ['dedupeState' => 'Incomplete', 'matchedPropertyId' => null];
        }
        $matches = [];
        $hasId = false;
        foreach ($this->entities->getRDBRepository('RealEstateProperty')->where(['eliIntakeListingId' => $id])->find() as $property) {
            $hasId = true;
            if ($this->sameAddress($fields, $property)) {
                $matches[] = $property->getId();
            }
        }
        if (count($matches) === 1) {
            return ['dedupeState' => 'Match', 'matchedPropertyId' => $matches[0]];
        }
        if ($hasId) return ['dedupeState' => 'Ambiguous', 'matchedPropertyId' => null];
        foreach ($this->addressCandidates($fields) as $_) {
            return ['dedupeState' => 'AddressReview', 'matchedPropertyId' => null];
        }
        return ['dedupeState' => 'NoMatch', 'matchedPropertyId' => null];
    }

    private function addressCandidates(object $fields): iterable
    {
        foreach ($this->entities->getRDBRepository('RealEstateProperty')
            ->select(['id', 'name', 'addressStreet', 'addressCity', 'addressState', 'addressPostalCode'])
            ->where(['addressState' => trim($fields->state ?? '')])->find() as $property) {
            if ($this->sameAddress($fields, $property)) yield $property;
        }
    }

    public function sameAddress(object $fields, Entity $property): bool
    {
        $street = self::street($fields->address ?? '');
        $city = self::tokens($fields->city ?? '');
        $state = self::tokens($fields->state ?? '');
        $zip = substr(self::tokens($fields->postalCode ?? ''), 0, 5);
        $propertyZip = substr(self::tokens((string) $property->get('addressPostalCode')), 0, 5);
        return $street !== '' && $city !== '' && $state !== '' &&
            $street === self::street((string) $property->get('addressStreet')) &&
            $city === self::tokens((string) $property->get('addressCity')) &&
            $state === self::tokens((string) $property->get('addressState')) &&
            ($zip === '' || $propertyZip === '' || $zip === $propertyZip);
    }

    private static function street(string $value): string
    {
        $tokens = explode(' ', self::tokens(str_replace('#', ' UNIT ', $value)));
        $aliases = ['STREET' => 'ST', 'AVENUE' => 'AVE', 'ROAD' => 'RD', 'DRIVE' => 'DR',
            'BOULEVARD' => 'BLVD', 'LANE' => 'LN', 'SUITE' => 'UNIT', 'STE' => 'UNIT'];
        return implode(' ', array_map(static fn (string $token): string => $aliases[$token] ?? $token, $tokens));
    }

    private static function tokens(string $value): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtoupper($value)));
    }
}
