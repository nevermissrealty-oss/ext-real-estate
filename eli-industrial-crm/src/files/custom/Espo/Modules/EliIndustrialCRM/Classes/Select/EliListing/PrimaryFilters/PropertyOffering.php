<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Classes\Select\EliListing\PrimaryFilters;

use Espo\Core\Acl;
use Espo\Core\Select\Primary\Filter;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\SelectBuilder;

abstract class PropertyOffering implements Filter
{
    public function __construct(private Acl $acl, private SelectBuilderFactory $select) {}

    abstract protected function offering(): string;

    public function apply(SelectBuilder $queryBuilder): void
    {
        if (!$this->acl->checkScope('RealEstateProperty', 'read') ||
            !$this->acl->checkField('RealEstateProperty', 'eliOffering')) {
            $queryBuilder->where(['id' => null]);
            return;
        }

        $properties = $this->select->create()
            ->from('RealEstateProperty')
            ->withStrictAccessControl()
            ->buildQueryBuilder()
            ->select(['id'])
            ->where(['eliOffering' => [$this->offering(), 'Both']])
            ->build();
        $queryBuilder->where(Condition::in(Condition::column('propertyId'), $properties));
    }
}
