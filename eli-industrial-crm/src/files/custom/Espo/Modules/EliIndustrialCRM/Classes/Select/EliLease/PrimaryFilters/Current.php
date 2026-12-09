<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Classes\Select\EliLease\PrimaryFilters;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Select\Helpers\UserTimeZoneProvider;
use Espo\Core\Select\Primary\Filter;
use Espo\ORM\Query\SelectBuilder;

final class Current implements Filter
{
    public function __construct(private UserTimeZoneProvider $timeZone) {}

    public function apply(SelectBuilder $queryBuilder): void
    {
        $today = (new DateTimeImmutable('today', new DateTimeZone($this->timeZone->get())))->format('Y-m-d');
        $queryBuilder->where(['endsOn>=' => $today, 'OR' => [['startsOn' => null], ['startsOn<=' => $today]]]);
    }
}
