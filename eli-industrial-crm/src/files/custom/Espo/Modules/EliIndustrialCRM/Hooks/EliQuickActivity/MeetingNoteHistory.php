<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Hooks\EliQuickActivity;

use Espo\Core\Exceptions\Forbidden;
use Espo\ORM\Entity;

final class MeetingNoteHistory
{
    public function beforeSave(Entity $activity, array $options): void
    {
        $this->requireMeetingEdit($activity, $options);
    }

    public function beforeRemove(Entity $activity, array $options): void
    {
        $this->requireMeetingEdit($activity, $options);
    }

    private function requireMeetingEdit(Entity $activity, array $options): void
    {
        if (($activity->get('eliMeetingId') || $activity->getFetched('eliMeetingId')) &&
            empty($options['eliMeetingNoteSync'])) {
            throw new Forbidden('Edit this note from the meeting.');
        }
    }
}
