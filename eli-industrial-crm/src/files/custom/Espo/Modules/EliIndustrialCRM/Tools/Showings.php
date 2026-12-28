<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class Showings
{
    public function __construct(
        private EntityManager $entities,
        private Records $records,
        private Acl $acl,
        private Fixtures $fixtures,
        private CreateContext $context,
        private User $user,
        private MeetingAccess $meetingAccess,
    ) {}

    public function forRecord(string $scope, string $id): array
    {
        if (!in_array($scope, ['Contact', 'RealEstateProperty', 'RealEstateRequest'], true)) throw new BadRequest('Choose a contact, property, or requirement.');
        if (!$this->acl->checkScope('Meeting', 'read')) throw new Forbidden();
        $source = $this->records->read($scope, MeetingProperties::id($id));
        $this->records->requireFields('Meeting', ['name', 'dateStart', 'status', 'eliShowing', 'eliMeetingType']);
        $repo = $this->entities->getRDBRepository($scope);
        $meetings = $this->entities->getRDBRepository('Meeting');
        $groups = [];
        if ($this->acl->checkField('Meeting', 'parent')) {
            $groups[] = $meetings->where(['parentType' => $scope, 'parentId' => $id])->find();
        }
        $link = match ($scope) {'Contact' => 'meetings', 'RealEstateProperty' => 'eliMeetings', default => null};
        if ($link !== null && $this->acl->checkField($scope, $link)) {
            $groups[] = $repo->getRelation($source, $link)->find();
        }
        if ($scope === 'RealEstateRequest' && $this->acl->checkField('Meeting', 'eliRequirement')) {
            $groups[] = $repo->getRelation($source, 'eliShowings')->find();
        }
        if ($scope === 'RealEstateRequest' && $this->acl->checkScope('Opportunity', 'read') &&
            $this->acl->checkField('Opportunity', 'request') && $this->acl->checkField('Meeting', 'eliOpportunity')) {
            $ids = [];
            foreach ($this->entities->getRDBRepository('Opportunity')->where(['requestId' => $id])->find() as $deal) {
                if ($this->acl->checkEntityRead($deal)) $ids[] = $deal->getId();
            }
            if ($ids) $groups[] = $meetings->where(['eliOpportunityId' => $ids])->find();
        }
        $result = [];
        foreach ($groups as $group) {
            foreach ($group as $meeting) {
                if (isset($result[$meeting->getId()]) || !$this->isReadableShowing($meeting)) continue;
                $people = [];
                if ($this->acl->checkField('Meeting', 'contacts') && $this->acl->checkScope('Contact', 'read') &&
                    $this->acl->checkField('Contact', 'name')) {
                    foreach ($this->entities->getRDBRepository('Meeting')->getRelation($meeting, 'contacts')->find() as $contact) {
                        if ($this->acl->checkEntityRead($contact)) $people[] = ['id' => $contact->getId(), 'name' => $contact->get('name')];
                    }
                }
                $result[$meeting->getId()] = ['id' => $meeting->getId(), 'name' => $meeting->get('name'),
                    'start' => $meeting->get('dateStart'), 'status' => $meeting->get('status'), 'people' => $people,
                    'outcome' => $this->acl->checkField('Meeting', 'eliOutcome') ? $meeting->get('eliOutcome') : null];
            }
        }
        usort($result, static fn (array $a, array $b): int => $b['start'] <=> $a['start']);
        return $result;
    }

    public function propertyPeople(string $id): array
    {
        $this->records->read('RealEstateProperty', MeetingProperties::id($id));
        $this->records->requireFields('Contact', ['name']);
        $result = [];
        if ($this->acl->checkScope('Meeting', 'read') &&
            $this->acl->checkField('Meeting', 'name') && $this->acl->checkField('Meeting', 'dateStart') &&
            $this->acl->checkField('Meeting', 'status') && $this->acl->checkField('Meeting', 'eliShowing') &&
            $this->acl->checkField('Meeting', 'eliMeetingType')) {
            foreach ($this->forRecord('RealEstateProperty', $id) as $showing) {
                foreach ($showing['people'] as $contact) $result[$contact['id']] = $contact + ['title' => 'Showing contact'];
            }
        }
        if ($this->acl->checkScope('Opportunity', 'read') && $this->acl->checkField('Opportunity', 'property')) {
            $repo = $this->entities->getRDBRepository('Opportunity');
            foreach ($repo->where(['propertyId' => $id])->find() as $deal) {
                if (!$this->acl->checkEntityRead($deal)) continue;
                $contacts = [];
                if ($this->acl->checkField('Opportunity', 'contact') && $deal->get('contactId')) {
                    $contacts[] = $this->entities->getEntityById('Contact', $deal->get('contactId'));
                }
                if ($this->acl->checkField('Opportunity', 'contacts')) {
                    foreach ($repo->getRelation($deal, 'contacts')->find() as $contact) $contacts[] = $contact;
                }
                foreach ($contacts as $contact) {
                    if ($contact && $this->acl->checkEntityRead($contact)) {
                        $result[$contact->getId()] ??= ['id' => $contact->getId(), 'name' => $contact->get('name'),
                            'title' => 'Opportunity contact'];
                    }
                }
            }
        }
        return array_values($result);
    }

    public function isReadableShowing(Entity $meeting): bool
    {
        $type = $meeting->get('eliMeetingType');
        return $this->acl->checkField('Meeting', 'eliShowing') && $this->acl->checkField('Meeting', 'eliMeetingType') &&
            ($meeting->get('eliShowing') || $type === 'Site Tour') && $this->acl->checkEntityRead($meeting) &&
            (!in_array($type, MeetingAccess::FIELD_TYPES, true) || $this->meetingAccess->allowed());
    }

    public function contactProperties(string $id): array
    {
        $contact = $this->records->read('Contact', MeetingProperties::id($id));
        if (!$this->acl->checkScope('RealEstateProperty', 'read')) throw new Forbidden();
        $this->records->requireFields('RealEstateProperty', ['name']);
        $properties = [];
        $append = function (?Entity $property, string $reason) use (&$properties): void {
            if (!$property || !$this->acl->checkEntityRead($property)) return;
            $id = $property->getId();
            $properties[$id] ??= $this->propertySummary($property) + ['links' => []];
            $properties[$id]['links'][$reason] = $reason;
        };
        $repo = $this->entities->getRDBRepository('Contact');
        if ($this->acl->checkField('Contact', 'properties')) {
            foreach ($repo->getRelation($contact, 'properties')->find() as $property) $append($property, 'Direct link');
        }
        foreach (['opportunities' => 'Opportunity', 'opportunitiesPrimary' => 'Opportunity',
            'eliQuickActivities' => 'EliQuickActivity', 'eliWorkingNotes' => 'EliNote'] as $link => $scope) {
            if (!$this->acl->checkField('Contact', $link) || !$this->acl->checkScope($scope, 'read') ||
                !$this->acl->checkField($scope, 'property')) continue;
            foreach ($repo->getRelation($contact, $link)->find() as $record) {
                $propertyId = $record->get('propertyId');
                if (!$propertyId || !$this->acl->checkEntityRead($record)) continue;
                $append($this->entities->getEntityById('RealEstateProperty', $propertyId), match ($scope) {
                    'Opportunity' => 'Opportunity', 'EliNote' => 'Working note', default => 'Activity',
                });
            }
        }
        if ($this->acl->checkScope('Meeting', 'read')) {
            $meetings = $this->entities->getRDBRepository('Meeting');
            $groups = [];
            $readParent = $this->acl->checkField('Meeting', 'parent');
            $readProperties = $this->acl->checkField('Meeting', 'eliProperties');
            if ($this->acl->checkField('Contact', 'meetings')) {
                $groups[] = $repo->getRelation($contact, 'meetings')->find();
            }
            if ($readParent && $readProperties) {
                $groups[] = $meetings->where(['parentType' => 'Contact', 'parentId' => $id])->find();
            }
            $seen = [];
            foreach ($groups as $group) {
                foreach ($group as $meeting) {
                    if (isset($seen[$meeting->getId()]) || !$this->isReadableShowing($meeting)) continue;
                    $seen[$meeting->getId()] = true;
                    if ($readProperties) {
                        foreach ($meetings->getRelation($meeting, 'eliProperties')->find() as $property) {
                            $append($property, 'Showing');
                        }
                    }
                    if ($readParent && $meeting->get('parentType') === 'RealEstateProperty' && $meeting->get('parentId')) {
                        $append($this->entities->getEntityById('RealEstateProperty', $meeting->get('parentId')), 'Showing');
                    }
                }
            }
        }
        usort($properties, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return array_map(static fn (array $row): array => array_replace($row, ['links' => array_values($row['links'])]), $properties);
    }

    public function connectedProperties(string $scope, string $id): array
    {
        if ($scope === 'Contact') return $this->contactProperties($id);
        if (!in_array($scope, ['Account', 'Opportunity'], true)) throw new BadRequest('Choose a record type.');
        $source = $this->records->read($scope, MeetingProperties::id($id));
        if (!$this->acl->checkScope('RealEstateProperty', 'read')) throw new Forbidden();
        $this->records->requireFields('RealEstateProperty', ['name']);
        $link = $scope === 'Account' ? 'properties' : 'property';
        $this->records->requireFields($scope, [$link]);
        if ($scope === 'Opportunity') {
            $propertyId = $source->get('propertyId');
            $property = $propertyId ? $this->entities->getEntityById('RealEstateProperty', $propertyId) : null;
            return $property && $this->acl->checkEntityRead($property) ? [$this->propertySummary($property)] : [];
        }
        $result = [];
        foreach ($this->entities->getRDBRepository('Account')->getRelation($source, $link)->find() as $property) {
            if ($this->acl->checkEntityRead($property)) $result[] = $this->propertySummary($property);
        }
        usort($result, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return $result;
    }

    private function propertySummary(Entity $property): array
    {
        $result = ['id' => $property->getId(), 'name' => $property->get('name')];
        foreach (['eliAvailableSf', 'eliBuildingSf', 'addressCity', 'status', 'eliAskingRent', 'eliRentBasis'] as $field) {
            if ($this->acl->checkField('RealEstateProperty', $field === 'addressCity' ? 'address' : $field)) {
                $result[$field] = $property->get($field);
            }
        }
        return $result;
    }

    public function list(): array
    {
        if (!$this->acl->checkScope('Meeting', 'read')) {
            throw new Forbidden();
        }
        $this->records->requireFields('Meeting', ['name', 'eliShowing', 'dateStart', 'status']);
        $result = [];
        foreach ($this->records->visible('Meeting') as $meeting) {
            if ($meeting->get('eliShowing')) {
                $result[] = ['id' => $meeting->getId(), 'name' => $meeting->get('name'),
                    'start' => $meeting->get('dateStart'), 'status' => $meeting->get('status')];
            }
        }
        usort($result, static fn ($a, $b) => ($b['start'] ?? '') <=> ($a['start'] ?? ''));
        return $result;
    }

    public function create(array $input): array
    {
        $followUp = $input['followUp'] ?? '';
        if (!$this->acl->checkScope('Meeting', 'create') ||
            ($followUp !== '' && !$this->acl->checkScope('Task', 'create'))) {
            throw new Forbidden();
        }
        $propertyId = $this->id($input, 'propertyId');
        $property = $this->records->read('RealEstateProperty', $propertyId);
        $this->records->requireFields('RealEstateProperty', ['name']);
        $start = $this->date($input['start'] ?? null);
        $end = $this->date($input['end'] ?? null);
        if ($end <= $start) {
            throw new BadRequest('Showing end must be after start.');
        }
        $due = $followUp === '' ? null : $this->date($followUp);
        $requirement = $this->id($input, 'requirementId', false);
        $opportunity = $this->id($input, 'opportunityId', false);
        if ($opportunity) {
            $deal = $this->records->read('Opportunity', $opportunity);
            $this->records->requireFields('Opportunity', ['property', 'request']);
            if ($deal->get('propertyId') !== $propertyId ||
                ($requirement && $deal->get('requestId') && $requirement !== $deal->get('requestId'))) {
                throw new BadRequest('Choose an opportunity for the selected property and requirement.');
            }
            $requirement ??= $deal->get('requestId');
        }
        $contact = $this->id($input, 'contactId', false);
        if ($requirement) {
            $request = $this->records->read('RealEstateRequest', $requirement);
            $contact ??= $request->get('contactId');
        }
        if ($contact) {
            $this->records->read('Contact', $contact);
        }
        $feedback = $input['feedback'] ?? '';
        $title = $input['name'] ?? '';
        if (!is_string($title) || mb_strlen($title) > 255) throw new BadRequest('Use a name of at most 255 characters.');
        if (!is_string($feedback) || mb_strlen($feedback) > 4000) {
            throw new BadRequest('Showing feedback must be 4,000 characters or fewer.');
        }
        return $this->entities->getTransactionManager()->run(function () use (
            $property, $propertyId, $start, $end, $due, $requirement, $contact, $feedback, $opportunity, $title
        ): array {
            // Serialize bookings for the same property, including concurrent submissions.
            $this->entities->getRDBRepository('RealEstateProperty')->forUpdate()->where(['id' => $propertyId])->findOne();
            $overlap = $this->entities->getRDBRepository('Meeting')->where([
                'parentType' => 'RealEstateProperty', 'parentId' => $propertyId, 'eliShowing' => true,
                'status' => 'Planned', 'dateStart<' => $end, 'dateEnd>' => $start,
            ])->findOne();
            if ($overlap) {
                throw new BadRequest('This property already has a showing during that time. Choose another time.');
            }
            $name = $property->get('name');
            $owner = $this->user->getId();
            $team = $this->user->get('defaultTeamId') ?: $this->context->assignment()[1];
            $showing = $this->records->save('Meeting', [
                'name' => trim($title) ?: mb_substr("Showing — $name", 0, 255), 'description' => "Property: $name",
                'status' => 'Planned', 'eliShowing' => true,
                'parentType' => 'RealEstateProperty', 'parentId' => $propertyId,
                'dateStart' => $start, 'dateEnd' => $end, 'eliRequirementId' => $requirement,
                'eliOpportunityId' => $opportunity, 'eliOutcome' => trim($feedback),
            ], $owner, $team, ['silent' => true]);
            if ($contact) {
                $this->entities->getRDBRepository('Meeting')->getRelation($showing, 'contacts')->relateById($contact);
            }
            $task = $due ? $this->records->save('Task', [
                'name' => "Showing follow-up — $name", 'status' => 'Not Started', 'dateEnd' => $due,
                'parentType' => 'RealEstateProperty', 'parentId' => $propertyId,
            ], $owner, $team, ['silent' => true]) : null;
            if ($this->fixtures->contains('RealEstateProperty', $propertyId) &&
                (!$requirement || $this->fixtures->contains('RealEstateRequest', $requirement)) &&
                (!$opportunity || $this->fixtures->contains('Opportunity', $opportunity))) {
                $this->fixtures->register($showing);
                if ($task) {
                    $this->fixtures->register($task);
                }
            }
            return ['showingId' => $showing->getId(), 'taskId' => $task?->getId()];
        });
    }

    private function id(array $input, string $field, bool $required = true): ?string
    {
        $id = $input[$field] ?? '';
        if (!$required && $id === '') {
            return null;
        }
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id)) {
            throw new BadRequest("A valid $field is required.");
        }
        return $id;
    }

    private function date(mixed $input): string
    {
        if (!is_string($input) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{3})?Z$/D', $input)) {
            throw new BadRequest('Enter a valid showing or follow-up date.');
        }
        $utc = new DateTimeZone('UTC');
        $date = new DateTimeImmutable($input, $utc);
        if ($date->format('Y-m-d\TH:i:s') !== substr($input, 0, 19)) {
            throw new BadRequest('Enter a valid calendar date.');
        }
        return $date->format('Y-m-d H:i:s');
    }
}
