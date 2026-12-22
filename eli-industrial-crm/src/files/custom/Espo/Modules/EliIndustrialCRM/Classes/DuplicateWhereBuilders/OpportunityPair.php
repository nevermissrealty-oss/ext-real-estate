<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Classes\DuplicateWhereBuilders;

use Espo\Core\Duplicate\WhereBuilder;
use Espo\ORM\Entity;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\WhereItem;

final class OpportunityPair implements WhereBuilder
{
    public function build(Entity $entity): ?WhereItem
    {
        $requirement = $entity->get('requestId');
        $property = $entity->get('propertyId');
        if (!$entity->isNew() || !$requirement || !$property) return null;

        return Condition::and(
            Condition::equal(Condition::column('requestId'), $requirement),
            Condition::equal(Condition::column('propertyId'), $property),
        );
    }
}
