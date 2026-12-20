<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class MeetingProperties
{
    public function __construct(private EntityManager $entities, private Acl $acl, private Records $records,
        private MeetingAccess $access, private QuickLog $quickLog) {}

    public function overview(string $id, ?string $query = null): array
    {
        $meeting = $this->records->read('Meeting', self::id($id));
        $type = $meeting->get('eliMeetingType') ?: 'General';
        if (in_array($type, MeetingAccess::FIELD_TYPES, true)) $this->access->requireApprover();
        $this->records->requireFields('Meeting', ['eliProperties', 'eliMeetingType']);
        $this->records->requireFields('RealEstateProperty', ['name']);
        $linked = [];
        foreach ($this->relation($meeting)->find() as $property) {
            if ($this->acl->checkEntityRead($property)) $linked[$property->getId()] = $this->propertyRow($property);
        }
        if ($meeting->get('parentType') === 'RealEstateProperty') {
            $primary = $this->entities->getEntityById('RealEstateProperty', (string) $meeting->get('parentId'));
            if ($primary && $this->acl->checkEntityRead($primary)) $linked[$primary->getId()] ??= $this->propertyRow($primary);
        }
        $editable = $this->access->allowed() && $this->acl->checkEntityEdit($meeting);
        $choices = $editable && trim($query ?? '') !== '' ? $this->quickLog->search('property', $query) : [];
        return ['type' => $type, 'canEdit' => $editable, 'properties' => array_values($linked),
            'choices' => array_values(array_filter($choices, static fn (array $p): bool => !isset($linked[$p['id']])))];
    }

    public function propertyMeetings(string $id): array
    {
        $property = $this->records->read('RealEstateProperty', self::id($id));
        $this->records->requireFields('Meeting', ['name', 'dateStart', 'status', 'eliMeetingType']);
        $meetings = [];
        $linked = $this->entities->getRDBRepository('RealEstateProperty')->getRelation($property, 'eliMeetings')->find();
        $primary = $this->entities->getRDBRepository('Meeting')->where([
            'parentType' => 'RealEstateProperty', 'parentId' => $id,
        ])->find();
        foreach ([$linked, $primary] as $rows) {
            foreach ($rows as $meeting) {
                if (!$this->acl->checkEntityRead($meeting)) continue;
                $type = $meeting->get('eliMeetingType') ?: 'General';
                if (in_array($type, MeetingAccess::FIELD_TYPES, true) && !$this->access->allowed()) continue;
                $meetings[$meeting->getId()] = [
                    'id' => $meeting->getId(), 'name' => $meeting->get('name'), 'type' => $type,
                    'start' => $meeting->get('dateStart'), 'status' => $meeting->get('status'),
                    'primary' => $meeting->get('parentType') === 'RealEstateProperty' && $meeting->get('parentId') === $id,
                ];
            }
        }
        usort($meetings, static fn (array $a, array $b): int => $b['start'] <=> $a['start']);
        return ['meetings' => $meetings];
    }

    public function change(array $input): array
    {
        $this->access->requireApprover();
        $id = self::id($input['meetingId'] ?? null);
        $propertyId = self::id($input['propertyId'] ?? null);
        $operation = $input['action'] ?? null;
        if (!in_array($operation, ['add', 'remove'], true)) throw new BadRequest('Choose Add or Remove.');
        $this->records->read('RealEstateProperty', $propertyId);
        return $this->entities->getTransactionManager()->run(function () use ($id, $propertyId, $operation): array {
            $meeting = $this->lockEditable($id);
            $relation = $this->relation($meeting);
            if ($operation === 'add') {
                if (!$relation->where(['id' => $propertyId])->findOne()) $relation->relateById($propertyId);
            } else {
                if ($meeting->get('parentType') === 'RealEstateProperty' && $meeting->get('parentId') === $propertyId) {
                    if (!$this->acl->checkField('Meeting', 'parent', 'edit')) throw new Forbidden();
                    $meeting->set(['parentType' => null, 'parentId' => null]);
                    $this->entities->saveEntity($meeting, ['silent' => true]);
                }
                if ($relation->where(['id' => $propertyId])->findOne()) $relation->unrelateById($propertyId);
            }
            return $this->overview($id);
        });
    }

    public function lockEditable(string $id): Entity
    {
        $this->access->requireApprover();
        $meeting = $this->entities->getRDBRepository('Meeting')->forUpdate()->where(['id' => $id])->findOne();
        if (!$meeting || !$this->acl->checkEntityRead($meeting)) throw new NotFound();
        if (!$this->acl->checkEntityEdit($meeting) || !$this->acl->checkField('Meeting', 'eliProperties')) {
            throw new Forbidden();
        }
        return $meeting;
    }

    public static function syncLegacy(EntityManager $entities, Entity $meeting): void
    {
        $id = $meeting->get('parentId');
        if ($meeting->get('parentType') !== 'RealEstateProperty' || !$id ||
            !$entities->getEntityById('RealEstateProperty', $id)) return;
        $relation = $entities->getRDBRepository('Meeting')->getRelation($meeting, 'eliProperties');
        if (!$relation->where(['id' => $id])->findOne()) $relation->relateById($id);
    }

    public static function id(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $value)) throw new BadRequest('Choose a valid record.');
        return $value;
    }

    private function relation(Entity $meeting): \Espo\ORM\Repository\RDBRelation
    {
        return $this->entities->getRDBRepository('Meeting')->getRelation($meeting, 'eliProperties');
    }

    private function propertyRow(Entity $property): array
    {
        $address = $this->acl->checkField('RealEstateProperty', 'address') ?
            implode(', ', array_filter([$property->get('addressStreet'), $property->get('addressCity'), $property->get('addressState')])) : '';
        return ['id' => $property->getId(), 'name' => $property->get('name'), 'address' => $address];
    }
}
