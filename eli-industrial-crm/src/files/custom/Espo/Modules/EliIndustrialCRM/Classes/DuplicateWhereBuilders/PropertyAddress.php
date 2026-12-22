<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Classes\DuplicateWhereBuilders;

use Espo\Core\Duplicate\WhereBuilder;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\WhereItem;

final class PropertyAddress implements WhereBuilder
{
    public function __construct(private EntityManager $entities) {}

    public function build(Entity $entity): ?WhereItem
    {
        $key = self::key((array) $entity->getValueMap());
        if (!$entity->isNew() || $key === null) return null;
        $ids = [];
        foreach ($this->entities->getRDBRepository('RealEstateProperty')
            ->select(['id', 'addressStreet', 'addressCity', 'addressState'])
            ->where(['addressStreet!=' => null, 'addressCity!=' => null, 'addressState!=' => null])->find() as $row) {
            if (self::key((array) $row->getValueMap()) === $key) $ids[] = $row->getId();
        }
        // Espo applies strict read ACLs and the normal create-anyway confirmation to these IDs.
        return $ids ? Condition::in(Condition::column('id'), $ids) : null;
    }

    public static function key(array $value): ?string
    {
        $street = self::normalize(str_replace('#', ' unit ', (string) ($value['addressStreet'] ?? '')));
        $aliases = ['street' => 'st', 'avenue' => 'ave', 'road' => 'rd', 'drive' => 'dr',
            'boulevard' => 'blvd', 'court' => 'ct', 'lane' => 'ln', 'suite' => 'unit', 'ste' => 'unit'];
        $street = implode(' ', array_map(static fn ($token) => $aliases[$token] ?? $token, explode(' ', $street)));
        $parts = [$street, self::normalize((string) ($value['addressCity'] ?? '')),
            str_replace(' ', '', self::normalize((string) ($value['addressState'] ?? '')))];

        return in_array('', $parts, true) ? null : implode('|', $parts);
    }

    private static function normalize(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)) ?? '');
    }
}
