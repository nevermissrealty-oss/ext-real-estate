<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Modules\EliIndustrialCRM\Classes\DuplicateWhereBuilders\PropertyAddress;
use Espo\ORM\EntityManager;
use Espo\ORM\Entity;

final class EmailIntakeDedupe
{
    public function __construct(private EntityManager $entities) {}

    public function match(object $fields): array
    {
        $id = trim($fields->listingId ?? '');
        $key = $this->addressKey($fields);
        if ($id === '' || $key === null) {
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
        foreach ($this->entities->getRDBRepository('RealEstateProperty')
            ->select(['id', 'addressStreet', 'addressCity', 'addressState'])
            ->where(['addressStreet!=' => null, 'addressCity!=' => null, 'addressState!=' => null])->find() as $property) {
            if ($key === PropertyAddress::key((array) $property->getValueMap())) {
                return ['dedupeState' => 'AddressReview', 'matchedPropertyId' => null];
            }
        }
        return ['dedupeState' => 'NoMatch', 'matchedPropertyId' => null];
    }

    public function sameAddress(object $fields, Entity $property): bool
    {
        $key = $this->addressKey($fields);
        $zip = substr(self::tokens($fields->postalCode ?? ''), 0, 5);
        $propertyZip = substr(self::tokens((string) $property->get('addressPostalCode')), 0, 5);
        return $key !== null && $key === PropertyAddress::key((array) $property->getValueMap()) &&
            ($zip === '' || $propertyZip === '' || $zip === $propertyZip);
    }

    private function addressKey(object $fields): ?string
    {
        return PropertyAddress::key(['addressStreet' => $fields->address ?? '', 'addressCity' => $fields->city ?? '',
            'addressState' => $fields->state ?? '']);
    }

    private static function tokens(string $value): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtoupper($value)));
    }
}
