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
        $key = $this->key($entity);
        if (!$entity->isNew() || in_array('', $key, true)) return null;
        $ids = [];
        foreach ($this->entities->getRDBRepository('RealEstateProperty')
            ->select(['id', 'addressStreet', 'addressCity', 'addressState'])
            ->where(['addressStreet!=' => null, 'addressCity!=' => null, 'addressState!=' => null])->find() as $row) {
            if ($this->key($row) === $key) $ids[] = $row->getId();
        }
        // Espo applies strict read ACLs and the normal create-anyway confirmation to these IDs.
        return $ids ? Condition::in(Condition::column('id'), $ids) : null;
    }

    private function key(Entity $value): array
    {
        $normalize = static fn (string $text): string => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
        $street = $normalize(str_replace('#', ' unit ', (string) $value->get('addressStreet')));
        $street = strtr(' ' . $street . ' ', [' street ' => ' st ', ' avenue ' => ' ave ', ' road ' => ' rd ',
            ' drive ' => ' dr ', ' boulevard ' => ' blvd ', ' court ' => ' ct ']);
        return [trim($street), $normalize((string) $value->get('addressCity')),
            str_replace(' ', '', $normalize((string) $value->get('addressState')))];
    }
}
