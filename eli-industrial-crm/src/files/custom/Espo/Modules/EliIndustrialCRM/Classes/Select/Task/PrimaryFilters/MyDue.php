<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Classes\Select\Task\PrimaryFilters;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Select\Helpers\UserTimeZoneProvider;
use Espo\Core\Select\Primary\Filter;
use Espo\Entities\User;
use Espo\ORM\Query\SelectBuilder;

final class MyDue implements Filter
{
    public const CLOSED_STATUSES = ['Completed', 'Canceled', 'Deferred'];

    public function __construct(private User $user, private UserTimeZoneProvider $timeZone) {}

    public function apply(SelectBuilder $queryBuilder): void
    {
        $today = new DateTimeImmutable('today', new DateTimeZone($this->timeZone->get()));
        $tomorrowUtc = $today->modify('+1 day')->setTimezone(new DateTimeZone('UTC'));

        $queryBuilder->where([
            'assignedUserId' => $this->user->getId(),
            'AND' => [
                ['OR' => [['status' => null], ['status!=' => self::CLOSED_STATUSES]]],
                ['OR' => [
                    ['dateEndDate<=' => $today->format('Y-m-d')],
                    ['dateEndDate' => null, 'dateEnd<' => $tomorrowUtc->format('Y-m-d H:i:s')],
                ]],
            ],
        ]);
    }
}
