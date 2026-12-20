<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorage;
use Espo\Core\Utils\Config;
use Espo\Entities\Attachment;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Throwable;

final class FieldCanvass
{
    public const OUTCOMES = ['Visited', 'Not home', 'Spoke to tenant', 'Spoke to owner', 'Looks vacant',
        'For lease sign', 'Not industrial'];
    private const PROPERTY = 'RealEstateProperty';
    private const SESSION = 'EliCanvassSession';
    private const VISIT = 'EliCanvassVisit';

    public function __construct(private User $user, private Config $config, private EntityManager $entities,
        private Records $records, private Acl $acl, private FileStorage $files) {}

    public function allowed(): bool
    {
        $joseph = trim((string) (getenv('ELI_IMPORT_ADMIN_USERNAME') ?: getenv('ELI_GOOGLE_JOSEPH_USERNAME')));
        return ($this->user->isAdmin() && $joseph !== '' && $this->user->get('userName') === $joseph) ||
            ($this->user->isRegular() && $this->user->getId() && $this->user->getId() === $this->config->get('eliApproverId'));
    }

    public function overview(?string $id): array
    {
        $this->requireAccess();
        if (!$id) {
            $sessions = [];
            foreach ($this->entities->getRDBRepository(self::SESSION)->order('startedAt', 'DESC')->limit(0, 25)->find() as $session) {
                $sessions[] = $this->summary($session);
            }
            return ['sessions' => $sessions, 'outcomes' => self::OUTCOMES];
        }
        $session = $this->entities->getEntityById(self::SESSION, $this->id($id)) ?? throw new NotFound();
        $area = mb_strtolower($session->get('area'));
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
        return ['session' => $this->summary($session), 'properties' => $properties, 'outcomes' => self::OUTCOMES];
    }

    public function update(array $data): array
    {
        $this->requireAccess();
        return match ($data['action'] ?? null) {
            'start' => $this->start($data),
            'finish' => $this->entities->getTransactionManager()->run(function () use ($data): array {
                $session = $this->lockedSession($data);
                if (!$session->get('finishedAt')) {
                    $session->set('finishedAt', gmdate('Y-m-d H:i:s'));
                    $this->entities->saveEntity($session, ['silent' => true]);
                }
                return $this->summary($session);
            }),
            'visit' => $this->visit($data),
            default => throw new BadRequest('Choose a canvass action.'),
        };
    }

    private function start(array $data): array
    {
        $area = $this->text($data, 'area', 100, true);
        [$eli, $team] = $this->owner();
        $session = $this->records->save(self::SESSION, [
            'name' => 'Field Canvass: ' . $area, 'area' => $area, 'partner' => $this->text($data, 'partner', 100),
            'startedAt' => gmdate('Y-m-d H:i:s'),
        ], $eli->getId(), $team, ['silent' => true]);
        return $this->summary($session);
    }

    private function visit(array $data): array
    {
        $key = $this->id($data['submissionKey'] ?? null);
        $outcome = $data['outcome'] ?? null;
        if (!in_array($outcome, self::OUTCOMES, true)) throw new BadRequest('Choose a visit outcome.');
        $details = ['occupancy' => $this->text($data, 'occupancy', 100), 'condition' => $this->text($data, 'condition', 100),
            'signPhone' => $this->text($data, 'signPhone', 35)];
        if ($details['signPhone'] && !preg_match('/^[0-9+(). x-]{7,35}$/Di', $details['signPhone'])) {
            throw new BadRequest('Enter the sign phone as shown, or leave it blank.');
        }
        $notes = $this->text($data, 'notes', 5000);
        $photo = $this->photo($data['photo'] ?? null);
        $attachment = null;
        try {
            return $this->entities->getTransactionManager()->run(function () use (
                $key, $outcome, $details, $notes, $photo, $data, &$attachment
            ): array {
                $this->discardPhoto($attachment);
                $attachment = null;
                $session = $this->lockedSession($data);
                [$eli, $team] = $this->owner(true);
                $prior = $this->entities->getRDBRepository(self::VISIT)->where(['submissionKey' => $key])->findOne();
                if ($prior) {
                    if ($prior->get('sessionId') !== $session->getId()) throw new Conflict('This visit key was already used.');
                    return $this->visitResult($prior);
                }
                if ($session->get('finishedAt')) throw new Conflict('This session is already finished.');
                $propertyId = $data['propertyId'] ?? '';
                $newProperty = $propertyId === '';
                $property = $newProperty
                    ? $this->createProperty($session, (array) ($data['newProperty'] ?? []), $eli->getId(), $team)
                    : $this->records->read(self::PROPERTY, $this->id($propertyId));
                if (mb_strtolower(trim((string) $property->get('addressCity'))) !== mb_strtolower($session->get('area'))) {
                    throw new BadRequest('Choose a property in the session town.');
                }
                $this->requireCreate('EliQuickActivity', ['name', 'property', 'loggedOn', 'communicationType', 'notes']);
                $this->requireCreate('Task', ['name', 'status', 'dateEndDate', 'parent']);
                $now = gmdate('Y-m-d H:i:s');
                $historyText = implode("\n", array_filter([
                    'Outcome: ' . $outcome, $session->get('partner') ? 'Partner: ' . $session->get('partner') : '',
                    $details['occupancy'] ? 'Occupancy: ' . $details['occupancy'] : '',
                    $details['condition'] ? 'Condition: ' . $details['condition'] : '',
                    $details['signPhone'] ? 'Sign phone: ' . $details['signPhone'] : '', $notes,
                ]));
                $activity = $this->records->save('EliQuickActivity', ['name' => 'Field Canvass — ' . $outcome,
                    'propertyId' => $property->getId(), 'loggedOn' => substr($now, 0, 10), 'communicationType' => 'Field Canvass',
                    'submissionKey' => 'canvass:' . $key, 'notes' => $historyText], $eli->getId(), $team, ['silent' => true]);
                $task = $this->records->save('Task', ['name' => mb_substr('Canvass follow-up — ' . $property->get('name'), 0, 255),
                    'status' => 'Not Started', 'dateEndDate' => gmdate('Y-m-d', time() + 86400),
                    'parentType' => self::PROPERTY, 'parentId' => $property->getId()], $eli->getId(), $team, ['silent' => true]);
                if ($photo) {
                    if (!$this->acl->checkEntityEdit($property) || !$this->acl->checkField(self::PROPERTY, 'images', 'edit')) {
                        throw new Forbidden();
                    }
                    $attachment = $this->entities->getNewEntity('Attachment');
                    $attachment->set($photo + ['role' => Attachment::ROLE_ATTACHMENT, 'storage' => 'EspoUploadDir',
                        'parentId' => $property->getId(), 'parentType' => self::PROPERTY,
                        'relatedType' => self::PROPERTY, 'field' => 'images']);
                    $this->entities->saveEntity($attachment, ['silent' => true]);
                }
                $visit = $this->records->save(self::VISIT, $details + [
                    'name' => $outcome, 'submissionKey' => $key, 'sessionId' => $session->getId(),
                    'propertyId' => $property->getId(), 'activityId' => $activity->getId(), 'taskId' => $task->getId(),
                    'photoId' => $attachment?->getId(), 'outcome' => $outcome, 'newProperty' => $newProperty, 'visitedAt' => $now,
                ], $eli->getId(), $team, ['silent' => true]);
                return $this->visitResult($visit);
            });
        } catch (Throwable $error) {
            $this->discardPhoto($attachment);
            throw $error;
        }
    }

    private function createProperty(Entity $session, array $data, string $owner, string $team): Entity
    {
        if (($data['confirmed'] ?? false) !== true) throw new BadRequest('Confirm the property address before saving.');
        $street = $this->text($data, 'street', 180, true);
        $state = strtoupper($this->text($data, 'state', 2, true));
        if (!preg_match('/^[A-Z]{2}$/D', $state)) throw new BadRequest('Enter the two-letter state code.');
        $zip = $this->text($data, 'zip', 10);
        if ($zip !== '' && !preg_match('/^\d{5}(?:-\d{4})?$/D', $zip)) throw new BadRequest('Enter a valid ZIP code.');
        $city = $session->get('area');
        $this->requireCreate(self::PROPERTY, ['name', 'status', 'address']);
        $values = ['name' => mb_substr($street . ', ' . $city, 0, 255), 'addressStreet' => $street, 'addressCity' => $city,
            'addressState' => $state, 'addressPostalCode' => $zip, 'status' => 'Off Market', 'type' => null];
        foreach ($this->entities->getRDBRepository(self::PROPERTY)
            ->select(['id', 'addressStreet', 'addressCity'])->where(['addressState' => $state])->find() as $candidate) {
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

    private function summary(Entity $session): array
    {
        $visits = $this->entities->getRDBRepository(self::VISIT)->where(['sessionId' => $session->getId()])->find();
        $properties = $new = [];
        $conversations = 0;
        foreach ($visits as $visit) {
            $properties[$visit->get('propertyId')] = true;
            if ($visit->get('newProperty')) $new[$visit->get('propertyId')] = true;
            if (in_array($visit->get('outcome'), ['Spoke to tenant', 'Spoke to owner'], true)) $conversations++;
        }
        return ['id' => $session->getId(), 'area' => $session->get('area'), 'partner' => $session->get('partner'),
            'startedAt' => $session->get('startedAt'), 'finishedAt' => $session->get('finishedAt'),
            'visited' => count($properties), 'conversations' => $conversations, 'newLeads' => count($new),
            'visitedPropertyIds' => array_keys($properties)];
    }

    private function visitResult(Entity $visit): array
    {
        return ['id' => $visit->getId(), 'propertyId' => $visit->get('propertyId'), 'photoId' => $visit->get('photoId'),
            'taskId' => $visit->get('taskId'), 'activityId' => $visit->get('activityId')];
    }

    private function lockedSession(array $data): Entity
    {
        return $this->entities->getRDBRepository(self::SESSION)->forUpdate()
            ->where(['id' => $this->id($data['sessionId'] ?? null)])->findOne() ?? throw new NotFound();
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

    private function photo(mixed $base64): array
    {
        if ($base64 === null || $base64 === '') return [];
        $image = is_string($base64) && strlen($base64) <= 5_600_000 ? base64_decode($base64, true) : false;
        $info = $image ? @getimagesizefromstring($image) : false;
        $ext = match ($info[2] ?? null) { IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', default => null };
        if (!$ext || strlen($image) > 4_194_304 || $info[0] * $info[1] > 30_000_000) {
            throw new BadRequest('Choose a JPEG or PNG photo under 4 MB.');
        }
        return ['name' => 'Canvass photo.' . $ext, 'type' => $info['mime'], 'contents' => $image];
    }

    private function discardPhoto(?Attachment $attachment): void
    {
        if ($attachment?->getId() && $this->files->exists($attachment)) $this->files->unlink($attachment);
    }

    private function addressKey(string $value): string
    {
        return strtr(' ' . trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtoupper($value))) . ' ',
            [' STREET ' => ' ST ', ' AVENUE ' => ' AVE ', ' ROAD ' => ' RD ', ' DRIVE ' => ' DR ']);
    }

    private function id(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $value)) throw new BadRequest('Invalid record key.');
        return $value;
    }

    private function text(array $input, string $key, int $limit, bool $required = false): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) || mb_strlen($value) > $limit || ($required && trim($value) === '')) {
            throw new BadRequest("Check the $key field.");
        }
        return trim($value);
    }

    private function requireAccess(): void
    {
        if (!$this->allowed()) throw new Forbidden('Field Canvass is limited to Eli and the designated administrator.');
    }

    private function requireCreate(string $scope, array $fields): void
    {
        if (!$this->acl->checkScope($scope, 'create')) throw new Forbidden();
        foreach ($fields as $field) {
            if (!$this->acl->checkField($scope, $field, 'edit')) throw new Forbidden();
        }
    }
}
