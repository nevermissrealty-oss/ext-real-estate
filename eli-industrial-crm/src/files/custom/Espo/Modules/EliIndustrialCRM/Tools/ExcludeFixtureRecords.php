<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Select\Applier\AdditionalApplier;
use Espo\Core\Select\SearchParams;
use Espo\Entities\User;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\SelectBuilder;

final class ExcludeFixtureRecords implements AdditionalApplier
{
    public function __construct(private User $user, private string $entityType) {}

    public function apply(SelectBuilder $queryBuilder, SearchParams $searchParams): void
    {
        if ($this->user->isAdmin() || !$this->user->isRegular() || getenv('ELI_PRIVATE_FIXTURE') === '1') return;

        $registered = SelectBuilder::create()->from('EliFixture')->select('recordId')
            ->where(['recordType' => $this->entityType, 'recordId!=' => null, 'deleted' => false])->build();
        $queryBuilder->where(Condition::notIn(Condition::column('id'), $registered));

        $name = Expression::lowerCase(Condition::column('name'));
        foreach (['%(example)%', '%(test)%', '%[fixture]%', '%(fixture)%', 'fake %'] as $pattern) {
            $queryBuilder->where(Condition::or(
                Condition::equal(Condition::column('name'), null),
                Condition::notLike($name, $pattern),
            ));
        }
    }
}
