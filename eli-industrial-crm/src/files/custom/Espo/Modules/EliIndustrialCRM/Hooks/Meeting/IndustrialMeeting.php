<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Hooks\Meeting;

use Espo\Core\Exceptions\BadRequest;
use Espo\Modules\EliIndustrialCRM\Tools\MeetingAccess;
use Espo\Modules\EliIndustrialCRM\Tools\MeetingProperties;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class IndustrialMeeting
{
    public function __construct(private EntityManager $entities, private MeetingAccess $access) {}

    public function beforeSave(Entity $meeting): void
    {
        $type = $meeting->get('eliMeetingType');
        if ($type && !in_array($type, ['General', ...MeetingAccess::FIELD_TYPES], true)) {
            throw new BadRequest('Choose a meeting type.');
        }
        if (in_array($type, MeetingAccess::FIELD_TYPES, true) ||
            in_array($meeting->getFetched('eliMeetingType'), MeetingAccess::FIELD_TYPES, true)) {
            $this->access->requireApprover();
        }
        if ($type === 'Canvass' && trim((string) $meeting->get('eliFieldArea')) === '') {
            throw new BadRequest('Enter the canvass area or town.');
        }
    }

    public function afterSave(Entity $meeting): void
    {
        MeetingProperties::syncLegacy($this->entities, $meeting);
    }
}
