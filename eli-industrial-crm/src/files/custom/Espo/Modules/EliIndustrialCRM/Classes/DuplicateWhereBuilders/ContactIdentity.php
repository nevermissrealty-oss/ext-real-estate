<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Classes\DuplicateWhereBuilders;

use Espo\Classes\DuplicateWhereBuilders\General;
use Espo\Core\Duplicate\WhereBuilder;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\WhereItem;

final class ContactIdentity implements WhereBuilder
{
    public function __construct(private General $stock, private EntityManager $entities) {}

    public function build(Entity $entity): ?WhereItem
    {
        $stock = $this->stock->build($entity);
        $key = self::nameKey((array) $entity->getValueMap());
        if (!$entity->isNew() || $key === '') return $stock;

        $ids = [];
        foreach ($this->entities->getRDBRepository('Contact')->select(['id', 'firstName', 'lastName'])->find() as $row) {
            if (self::nameKey((array) $row->getValueMap()) === $key) $ids[] = $row->getId();
        }
        if (!$ids) return $stock;
        $names = Condition::in(Condition::column('id'), $ids);

        return $stock ? Condition::or($stock, $names) : $names;
    }

    public static function nameKey(array $attributes): string
    {
        $name = ($attributes['firstName'] ?? '') . ' ' . ($attributes['lastName'] ?? '');

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($name)) ?? '');
    }
}
