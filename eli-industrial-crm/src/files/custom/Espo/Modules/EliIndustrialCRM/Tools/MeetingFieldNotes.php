<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorage;
use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\Entities\Attachment;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Throwable;

final class MeetingFieldNotes
{
    private const OUTCOMES = [
        'Canvass' => ['Visited', 'Not home', 'Spoke to tenant', 'Spoke to owner', 'Looks vacant', 'For lease sign', 'Not industrial'],
        'Site Tour' => ['Toured', 'No access', 'Spoke to tenant', 'Spoke to owner', 'Follow-up needed', 'Not suitable'],
        'General' => ['Meeting note'],
    ];
    private const PROPERTY = 'RealEstateProperty';
    private const NOTE = 'EliMeetingNote';

    public function __construct(private Config $config, private EntityManager $entities,
        private Records $records, private Acl $acl, private FileStorage $files,
        private MeetingAccess $access, private MeetingProperties $links) {}

    public function overview(string $id): array
    {
        $this->access->requireApprover();
        $meeting = $this->records->read('Meeting', MeetingProperties::id($id));
        $data = $this->links->overview($id);
        $grouped = [];
        $new = [];
        $conversations = 0;
        foreach ($this->entities->getRDBRepository(self::NOTE)->where(['meetingId' => $id])->order('notedAt')->order('id')->find() as $note) {
            $property = $this->entities->getEntityById(self::PROPERTY, $note->get('propertyId'));
            if (!$property || !$this->acl->checkEntityRead($property)) continue;
            $grouped[$property->getId()] ??= ['id' => $property->getId(), 'name' => $property->get('name'), 'notes' => []];
            $grouped[$property->getId()]['notes'][] = $this->noteData($note);
            if ($note->get('newProperty')) $new[$property->getId()] = true;
            if (in_array($note->get('outcome'), ['Spoke to tenant', 'Spoke to owner'], true)) $conversations++;
        }
        $area = (string) $meeting->get('eliFieldArea');
        return $data + ['groups' => array_values($grouped), 'outcomes' => self::OUTCOMES[$data['type']],
            'area' => $area, 'areaProperties' => $area !== '' && $data['canEdit'] ? $this->areaProperties($area) : [],
            'summary' => ['visited' => count($grouped), 'conversations' => $conversations, 'newLeads' => count($new)]];
    }

    private function areaProperties(string $area): array
    {
        $area = mb_strtolower($area);
        $this->records->requireFields(self::PROPERTY, ['name', 'address']);
        $coordinates = $this->acl->checkField(self::PROPERTY, 'eliLatitude') &&
            $this->acl->checkField(self::PROPERTY, 'eliLongitude');
        $fields = ['addressStreet', 'addressCity', 'addressState', 'addressPostalCode'];
        if ($coordinates) $fields = [...$fields, 'eliLatitude', 'eliLongitude'];
        $properties = [];
        foreach ($this->records->visible(self::PROPERTY, $fields) as $property) {
            if (mb_strtolower(trim((string) $property->get('addressCity'))) !== $area) continue;
            $row = ['id' => $property->getId(), 'name' => $property->get('name')];
            foreach ($fields as $field) $row[$field] = $property->get($field);
            $properties[] = $row;
        }
        return $properties;
    }

    public function update(array $data): array
    {
        $this->access->requireApprover();
        return match ($data['action'] ?? null) {
            'start' => $this->start($data),
            'add-note', 'edit-note', 'delete-note' => $this->changeNote($data),
            default => throw new BadRequest('Choose a meeting action.'),
        };
    }

    private function start(array $data): array
    {
        $type = $data['type'] ?? 'General';
        if (!is_string($type) || !isset(self::OUTCOMES[$type])) throw new BadRequest('Choose a meeting type.');
        $area = $this->text($data, 'area', 100, $type === 'Canvass');
        $name = $this->text($data, 'name', 150, true);
        $partner = $this->text($data, 'partner', 100);
        $startRaw = $data['start'] ?? null;
        $format = 'Y-m-d H:i:s';
        $start = is_string($startRaw) ? DateTimeImmutable::createFromFormat('!' . $format, $startRaw, new DateTimeZone('UTC')) : false;
        if (!$start || $start->format($format) !== $startRaw) throw new BadRequest('Choose a valid meeting start.');
        $propertyIds = $data['propertyIds'] ?? [];
        if (!is_array($propertyIds) || !array_is_list($propertyIds) || count($propertyIds) > 50) {
            throw new BadRequest('Choose up to 50 properties.');
        }
        $this->requireCreate('Meeting', ['name', 'dateStart', 'dateEnd', 'status', 'eliMeetingType', 'eliFieldArea', 'eliFieldPartner']);
        [$eli, $team] = $this->owner();
        return $this->entities->getTransactionManager()->run(function () use ($name, $type, $area, $partner, $start,
            $format, $propertyIds, $eli, $team): array {
            $meeting = $this->records->save('Meeting', ['name' => $name, 'eliMeetingType' => $type, 'eliFieldArea' => $area,
                'eliFieldPartner' => $partner, 'dateStart' => $start->format($format), 'dateEnd' => $start->modify('+1 hour')->format($format),
                'status' => 'Planned'], $eli->getId(), $team, ['silent' => true]);
            foreach ($propertyIds as $id) {
                $property = $this->records->read(self::PROPERTY, MeetingProperties::id($id));
                $this->link($meeting, $property);
            }
            return ['meetingId' => $meeting->getId()];
        });
    }

    private function changeNote(array $data): array
    {
        $id = MeetingProperties::id($data['meetingId'] ?? null);
        $action = $data['action'];
        $photos = $action === 'delete-note' ? [] : $this->photos($data['photos'] ?? []);
        $uploads = [];
        try {
            return $this->entities->getTransactionManager()->run(function () use (
                $id, $action, $photos, $data, &$uploads
            ): array {
                $this->discardPhotos($uploads);
                $uploads = [];
                $meeting = $this->links->lockEditable($id);
                if ($action !== 'add-note') {
                    return $this->updateExisting($meeting, $data, $photos, $uploads);
                }
                return $this->addNote($meeting, $data, $photos, $uploads);
            });
        } catch (Throwable $error) {
            $this->discardPhotos($uploads);
            throw $error;
        }
    }

    private function addNote(Entity $meeting, array $data, array $photos, array &$uploads): array
    {
        $key = MeetingProperties::id($data['submissionKey'] ?? null);
        [$eli, $team] = $this->owner(true);
        $existing = $this->entities->getRDBRepository(self::NOTE)
            ->where(['submissionKey' => $key])->findOne();
        if ($existing) {
            if ($existing->get('meetingId') !== $meeting->getId()) throw new Conflict('This note key was already used.');
            $this->records->read(self::PROPERTY, $existing->get('propertyId'));
            return $this->noteData($existing);
        }
        $fields = $this->noteFields($meeting, $data);
        $propertyId = $data['propertyId'] ?? '';
        $new = $propertyId === '';
        $property = $new
            ? $this->createProperty($meeting, (array) ($data['newProperty'] ?? []), $eli->getId(), $team)
            : $this->records->read(self::PROPERTY, MeetingProperties::id($propertyId));
        $this->link($meeting, $property);
        $now = gmdate('Y-m-d H:i:s');
        $this->requireCreate('EliQuickActivity', ['name', 'property', 'loggedOn', 'communicationType', 'notes']);
        $activity = $this->records->save('EliQuickActivity', $this->historyFields($meeting, $fields) + [
            'eliMeetingId' => $meeting->getId(), 'propertyId' => $property->getId(),
            'loggedOn' => substr($now, 0, 10), 'submissionKey' => 'meeting-note:' . $key,
        ], $eli->getId(), $team, ['silent' => true, 'eliMeetingNoteSync' => true]);
        $photoIds = $this->addPhotos($activity, $photos, $uploads);
        $task = $this->task($meeting, $property, $eli->getId(), $team);
        $note = $this->records->save(self::NOTE, $fields + ['name' => $fields['outcome'],
            'submissionKey' => $key, 'meetingId' => $meeting->getId(), 'propertyId' => $property->getId(),
            'activityId' => $activity->getId(), 'taskId' => $task, 'photoIds' => $photoIds,
            'notedAt' => $now, 'newProperty' => $new, 'revision' => 0,
        ], $eli->getId(), $team, ['silent' => true]);
        return $this->noteData($note);
    }

    private function updateExisting(Entity $meeting, array $data, array $photos, array &$uploads): array
    {
        $id = MeetingProperties::id($data['noteId'] ?? null);
        $note = $this->entities->getRDBRepository(self::NOTE)->forUpdate()
            ->where(['id' => $id, 'meetingId' => $meeting->getId()])->findOne() ?? throw new NotFound();
        $this->records->read(self::PROPERTY, $note->get('propertyId'));
        if (($data['revision'] ?? null) !== (int) $note->get('revision')) throw new Conflict('Reload the edited note.');
        $activity = $this->records->read('EliQuickActivity', $note->get('activityId'));
        if (!$this->acl->checkEntityEdit($activity)) throw new Forbidden();
        $prior = $note->get('photoIds') ?? [];
        $options = ['silent' => true, 'eliMeetingNoteSync' => true];
        if ($data['action'] === 'delete-note') {
            $this->removePhotos($activity, $prior);
            $this->entities->removeEntity($activity, $options);
            $this->entities->removeEntity($note, ['silent' => true]);
            return ['id' => $id, 'deleted' => true];
        }
        $fields = $this->noteFields($meeting, $data);
        $remove = $data['removePhotoIds'] ?? [];
        if (!is_array($remove) || !array_is_list($remove)) {
            throw new BadRequest('Choose photos attached to this note.');
        }
        foreach ($remove as $photo) {
            if (!in_array($photo, $prior, true)) throw new BadRequest('Choose photos attached to this note.');
        }
        $kept = array_values(array_diff($prior, $remove));
        if (count($kept) + count($photos) > 3) throw new BadRequest('A note can have up to three photos.');
        $ids = [...$kept, ...$this->addPhotos($activity, $photos, $uploads)];
        $this->removePhotos($activity, $remove);
        $activity->set($this->historyFields($meeting, $fields));
        $this->entities->saveEntity($activity, $options);
        $note->set($fields + ['name' => $fields['outcome'], 'photoIds' => $ids, 'revision' => (int) $note->get('revision') + 1]);
        $this->entities->saveEntity($note, ['silent' => true]);
        return $this->noteData($note);
    }

    private function link(Entity $meeting, Entity $property): void
    {
        $relation = $this->entities->getRDBRepository('Meeting')->getRelation($meeting, 'eliProperties');
        if (!$relation->where(['id' => $property->getId()])->findOne()) $relation->relateById($property->getId());
    }

    private function noteFields(Entity $meeting, array $data): array
    {
        $type = $meeting->get('eliMeetingType') ?: 'General';
        $outcome = $data['outcome'] ?? null;
        if (!in_array($outcome, self::OUTCOMES[$type], true)) throw new BadRequest('Choose an outcome for this meeting type.');
        $phone = $this->text($data, 'signPhone', 35);
        if ($phone && !preg_match('/^[0-9+(). x-]{7,35}$/Di', $phone)) {
            throw new BadRequest('Enter the sign phone as shown, or leave it blank.');
        }
        return ['outcome' => $outcome, 'body' => $this->text($data, 'body', 5000),
            'occupancy' => $this->text($data, 'occupancy', 100), 'condition' => $this->text($data, 'condition', 100),
            'signPhone' => $phone];
    }

    private function historyFields(Entity $meeting, array $fields): array
    {
        $kind = match ($meeting->get('eliMeetingType')) {
            'Canvass' => 'Field Canvass',
            'Site Tour' => 'Site Tour',
            default => 'Meeting Note',
        };
        return ['name' => "$kind — " . $fields['outcome'], 'communicationType' => $kind, 'notes' => implode("\n", array_filter([
            'Outcome: ' . $fields['outcome'], $meeting->get('eliFieldPartner') ? 'Partner: ' . $meeting->get('eliFieldPartner') : '',
            $fields['occupancy'] ? 'Occupancy: ' . $fields['occupancy'] : '',
            $fields['condition'] ? 'Condition: ' . $fields['condition'] : '',
            $fields['signPhone'] ? 'Sign phone: ' . $fields['signPhone'] : '', $fields['body'],
        ]))];
    }

    private function task(Entity $meeting, Entity $property, string $owner, string $team): ?string
    {
        $type = $meeting->get('eliMeetingType');
        if (!in_array($type, MeetingAccess::FIELD_TYPES, true)) return null;
        $values = ['eliFieldMeetingId' => $meeting->getId(), 'parentType' => self::PROPERTY, 'parentId' => $property->getId()];
        $existing = $this->entities->getRDBRepository('Task')->where($values)->findOne();
        if ($existing) return $existing->getId();
        $this->requireCreate('Task', ['name', 'status', 'dateEndDate', 'parent']);
        return $this->records->save('Task', $values + [
            'name' => mb_substr("$type follow-up — " . $property->get('name'), 0, 255), 'status' => 'Not Started',
            'dateEndDate' => gmdate('Y-m-d', time() + 86400),
        ], $owner, $team, ['silent' => true])->getId();
    }

    private function createProperty(Entity $meeting, array $data, string $owner, string $team): Entity
    {
        if (($data['confirmed'] ?? false) !== true) throw new BadRequest('Confirm the property address before saving.');
        $street = $this->text($data, 'street', 180, true);
        $state = strtoupper($this->text($data, 'state', 2, true));
        if (!preg_match('/^[A-Z]{2}$/D', $state)) throw new BadRequest('Enter the two-letter state code.');
        $zip = $this->text($data, 'zip', 10);
        if ($zip !== '' && !preg_match('/^\d{5}(?:-\d{4})?$/D', $zip)) throw new BadRequest('Enter a valid ZIP code.');
        $city = $this->text($data, 'city', 100) ?: trim((string) $meeting->get('eliFieldArea'));
        if ($city === '') throw new BadRequest('Enter the property town.');
        $this->requireCreate(self::PROPERTY, ['name', 'status', 'address']);
        $values = ['name' => mb_substr($street . ', ' . $city, 0, 255), 'addressStreet' => $street, 'addressCity' => $city,
            'addressState' => $state, 'addressPostalCode' => $zip, 'status' => 'Off Market', 'type' => null];
        foreach ($this->entities->getRDBRepository(self::PROPERTY)
            ->forUpdate()->select(['id', 'addressStreet', 'addressCity'])->where(['addressState' => $state])->find() as $candidate) {
            if ($this->addressKey($street) === $this->addressKey((string) $candidate->get('addressStreet')) &&
                $this->addressKey($city) === $this->addressKey((string) $candidate->get('addressCity'))) {
                throw new Conflict('A property already has that address. Review the town list and select the existing record.');
            }
        }
        if (isset($data['latitude']) || isset($data['longitude'])) {
            if (!PropertyLocation::valid($data['latitude'] ?? null, $data['longitude'] ?? null)) {
                throw new BadRequest('Location must be a valid latitude and longitude.');
            }
            $this->requireCreate(self::PROPERTY, ['eliLatitude', 'eliLongitude']);
            $values += ['eliLatitude' => (float) $data['latitude'], 'eliLongitude' => (float) $data['longitude'],
                'eliGeocodeStatus' => 'Located', 'eliGeocodeSource' => 'Manual coordinates', 'eliGeocodedAt' => gmdate('Y-m-d H:i:s')];
        }
        return $this->records->save(self::PROPERTY, $values, $owner, $team,
            ['silent' => true, PropertyLocation::SAVE_OPTION => true]);
    }

    private function noteData(Entity $note): array
    {
        $data = ['id' => $note->getId(), 'revision' => (int) $note->get('revision')];
        foreach (['propertyId', 'taskId', 'activityId', 'outcome', 'body', 'occupancy', 'condition', 'signPhone', 'notedAt', 'photoIds'] as $field) {
            $data[$field] = $note->get($field);
        }
        return $data;
    }

    private function owner(bool $lock = false): array
    {
        $repo = $this->entities->getRDBRepository('User')->where(['id' => (string) $this->config->get('eliApproverId')]);
        $eli = ($lock ? $repo->forUpdate() : $repo)->findOne();
        $team = $eli?->get('defaultTeamId');
        if (!$eli instanceof User || !$eli->isActive() || !$team || !in_array($team, $eli->getTeamIdList(), true)) {
            throw new Conflict('Set up an active Eli approver with a default team first.');
        }
        return [$eli, $team];
    }

    private function photos(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > 3) throw new BadRequest('Choose up to three photos.');
        $photos = [];
        $bytes = 0;
        foreach ($input as $base64) {
            $image = is_string($base64) && strlen($base64) <= 5_600_000 ? base64_decode($base64, true) : false;
            $info = $image ? @getimagesizefromstring($image) : false;
            $ext = match ($info[2] ?? null) { IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', default => null };
            if (!$ext || ($bytes += strlen($image)) > 4_194_304 || $info[0] * $info[1] > 30_000_000) {
                throw new BadRequest('Choose JPEG or PNG photos under 4 MB total.');
            }
            $photos[] = ['name' => 'Meeting photo.' . $ext, 'type' => $info['mime'], 'contents' => $image];
        }
        return $photos;
    }

    private function addPhotos(Entity $activity, array $photos, array &$uploads): array
    {
        $ids = [];
        foreach ($photos as $photo) {
            $attachment = $this->entities->getNewEntity('Attachment');
            $uploads[] = $attachment;
            $attachment->set($photo + ['role' => Attachment::ROLE_ATTACHMENT, 'storage' => 'EspoUploadDir',
                'parentId' => $activity->getId(), 'parentType' => 'EliQuickActivity',
                'relatedType' => 'EliQuickActivity', 'field' => 'eliMeetingPhotos']);
            $this->entities->saveEntity($attachment, ['silent' => true]);
            $ids[] = $attachment->getId();
        }
        return $ids;
    }

    private function removePhotos(Entity $activity, array $ids): void
    {
        foreach ($ids as $id) {
            $photo = $this->entities->getEntityById('Attachment', $id);
            if (!$photo || $photo->get('parentId') !== $activity->getId() || $photo->get('parentType') !== 'EliQuickActivity' ||
                $photo->get('field') !== 'eliMeetingPhotos') continue;
            $this->entities->removeEntity($photo, ['silent' => true]);
        }
    }

    private function discardPhotos(array $uploads): void
    {
        foreach ($uploads as $photo) {
            if ($photo->getId() && $this->files->exists($photo)) $this->files->unlink($photo);
        }
    }

    private function addressKey(string $value): string
    {
        return strtr(' ' . trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtoupper($value))) . ' ',
            [' STREET ' => ' ST ', ' AVENUE ' => ' AVE ', ' ROAD ' => ' RD ', ' DRIVE ' => ' DR ']);
    }

    private function text(array $input, string $key, int $limit, bool $required = false): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) || mb_strlen($value) > $limit || ($required && trim($value) === '')) {
            throw new BadRequest("Check the $key field.");
        }
        return trim($value);
    }

    private function requireCreate(string $scope, array $fields): void
    {
        if (!$this->acl->checkScope($scope, 'create')) throw new Forbidden();
        foreach ($fields as $field) {
            if (!$this->acl->checkField($scope, $field, 'edit')) throw new Forbidden();
        }
    }
}
