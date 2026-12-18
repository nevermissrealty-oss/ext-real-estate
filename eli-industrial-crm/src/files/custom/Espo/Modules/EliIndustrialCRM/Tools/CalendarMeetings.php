<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use DateTimeImmutable;
use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Select\Helpers\RelationQueryHelper;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\User;
use Espo\ORM\EntityManager;

final class CalendarMeetings
{
    public function __construct(private Acl $acl, private Records $records, private User $user,
        private EntityManager $entities, private SelectBuilderFactory $select, private RelationQueryHelper $relations) {}

    public function list(?string $from, ?string $to): array
    {
        if (!$this->acl->check('Calendar') || !$this->acl->checkScope('Meeting', 'read')) throw new Forbidden();
        $this->records->requireFields('Meeting', ['name', 'dateStart', 'dateEnd', 'status']);
        foreach ([$from, $to] as $value) {
            if (strlen($value ?? '') === 16) $value .= ':00';
            $format = 'Y-m-d H:i:s';
            if (!$value || (DateTimeImmutable::createFromFormat('!' . $format, $value) ?: null)?->format($format) !== $value) {
                throw new BadRequest('Choose a valid calendar date range.');
            }
        }
        if (strlen($from) === 16) $from .= ':00';
        if (strlen($to) === 16) $to .= ':00';
        if ($from >= $to || (new DateTimeImmutable($from))->modify('+45 days') < new DateTimeImmutable($to)) {
            throw new BadRequest('Choose a calendar date range of up to 45 days.');
        }
        $teams = $this->user->getTeamIdList();
        if (!$teams) return [];
        $query = $this->select->create()->from('Meeting')->withStrictAccessControl()
            ->buildQueryBuilder()
            ->where($this->relations->prepareLinkWhereMany('Meeting', 'teams', $teams))
            ->select(['id', 'name', 'dateStart', 'dateEnd', 'status'])
            ->where(['dateStart<' => $to, 'OR' => [['dateEnd>' => $from], ['dateEnd' => null, 'dateStart>=' => $from]]])
            ->build();
        $events = [];
        foreach ($this->entities->getRDBRepository('Meeting')->clone($query)->find() as $meeting) {
            $events[] = ['scope' => 'Meeting', 'id' => $meeting->getId(), 'name' => $meeting->get('name'),
                'dateStart' => $meeting->get('dateStart'), 'dateEnd' => $meeting->get('dateEnd'), 'status' => $meeting->get('status')];
        }
        return $events;
    }
}
