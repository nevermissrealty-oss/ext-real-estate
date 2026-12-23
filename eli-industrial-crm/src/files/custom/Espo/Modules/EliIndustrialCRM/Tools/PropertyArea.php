<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class PropertyArea
{
    public const PARTS = ['officeSf' => 'Office SF', 'warehouseSf' => 'Warehouse SF'];
    public const FIELDS = ['eliBuildingSf' => 'Total Building SF', ...self::PARTS];
    public const MAX = 2147483647;

    public static function blank(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    public static function validate(Entity $property, Acl $acl): void
    {
        if (!self::changed($property)) return;
        $parts = [];
        foreach (self::PARTS as $field => $label) {
            $value = $property->get($field);
            $parts[$field] = $value;
            if (!self::blank($value) && (!is_numeric($value) || $value < 0 ||
                $value > self::MAX || (float) $value !== (float) (int) $value)) {
                throw new BadRequest("$label must be a non-negative whole number within the supported range.");
            }
        }
        $sum = self::sum($parts);
        if ($sum !== null && $sum > self::MAX && self::canFill($property, $acl)) {
            throw new BadRequest('Office SF plus Warehouse SF exceeds the supported building size.');
        }
    }

    public static function fillBlankTotal(Entity $property, Acl $acl, EntityManager $entities): void
    {
        if (!self::changed($property) ||
            (self::blank($property->get('officeSf')) && self::blank($property->get('warehouseSf'))) ||
            !self::canFill($property, $acl)) return;

        // Use the saved parts and check the blank total in the same update as the write.
        // A concurrent edit to the total must take precedence over a derived value.
        $pdo = $entities->getPDO();
        $update = $pdo->prepare('UPDATE real_estate_property SET eli_building_sf = office_sf + warehouse_sf
            WHERE id = ? AND deleted = 0 AND eli_building_sf IS NULL
                AND office_sf >= 0 AND warehouse_sf >= 0 AND office_sf + warehouse_sf <= ?');
        $update->execute([$property->getId(), self::MAX]);
        $select = $pdo->prepare('SELECT eli_building_sf FROM real_estate_property WHERE id = ? AND deleted = 0');
        $select->execute([$property->getId()]);
        $total = $select->fetchColumn();
        if ($total !== false && $total !== null) {
            $property->set('eliBuildingSf', (int) $total);
            $property->setFetched('eliBuildingSf', (int) $total);
        }
    }

    private static function changed(Entity $property): bool
    {
        return $property->isNew() || $property->isAttributeChanged('officeSf') ||
            $property->isAttributeChanged('warehouseSf') || $property->isAttributeChanged('eliBuildingSf');
    }

    private static function canFill(Entity $property, Acl $acl): bool
    {
        return self::blank($property->get('eliBuildingSf')) &&
            $acl->checkField('RealEstateProperty', 'eliBuildingSf', 'edit') &&
            $acl->checkField('RealEstateProperty', 'officeSf') && $acl->checkField('RealEstateProperty', 'warehouseSf');
    }

    public static function sum(array $values): ?int
    {
        $office = $values['officeSf'] ?? null;
        $warehouse = $values['warehouseSf'] ?? null;
        return self::blank($office) || self::blank($warehouse) ? null : (int) $office + (int) $warehouse;
    }

    public static function summary(array $values): ?string
    {
        $areas = [];
        foreach (self::FIELDS as $field => $label) {
            if (!self::blank($values[$field] ?? null)) $areas[] = $label . ': ' . number_format((float) $values[$field]);
        }
        return $areas ? implode(' · ', $areas) : null;
    }

    public static function readableFields(Acl $acl): array
    {
        return array_values(array_filter(array_keys(self::FIELDS),
            static fn (string $field) => $acl->checkField('RealEstateProperty', $field)));
    }
}
