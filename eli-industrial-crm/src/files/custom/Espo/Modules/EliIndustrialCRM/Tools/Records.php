<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ConflictSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\ServiceFactory;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class Records
{
    public function __construct(
        private EntityManager $entities,
        private SelectBuilderFactory $select,
        private Acl $acl,
        private User $user,
        private ServiceFactory $services,
    ) {}

    public function read(string $type, string $id): Entity
    {
        $entity = $this->entities->getEntityById($type, $id);
        if (!$entity || !$this->acl->checkEntityRead($entity)) {
            throw new NotFound();
        }
        return $entity;
    }

    public function requireFields(string $type, array $fields): void
    {
        foreach ($fields as $field) {
            if (!$this->acl->checkField($type, $field)) {
                throw new Forbidden("Access to $type.$field is required for this view.");
            }
        }
    }

    public function visible(string $type, ?array $attributes = null): iterable
    {
        $query = $this->entities->getRDBRepository($type)
            ->clone($this->select->create()->from($type)->withStrictAccessControl()->build());
        if ($attributes !== null) {
            $query->select(array_values(array_unique(['id', 'name', ...$attributes])));
        }
        $rows = $query->find();
        if ($this->user->isAdmin() || getenv('ELI_PRIVATE_FIXTURE') === '1') {
            yield from $rows;
            return;
        }
        $fixtures = [];
        foreach ($this->entities->getRDBRepository('EliFixture')->where(['recordType' => $type])->find() as $entry) {
            $fixtures[$entry->get('recordId')] = true;
        }
        foreach ($rows as $row) {
            if (isset($fixtures[$row->getId()]) ||
                ($row->hasAttribute('name') && preg_match('/\(example\)/i', (string) $row->get('name')))) continue;
            yield $row;
        }
    }

    public function team(): string
    {
        $id = $this->user->get('defaultTeamId');
        if (!$id || !in_array($id, $this->user->getLinkMultipleIdList('teams'), true)) {
            throw new Forbidden('A default CRE team is required.');
        }
        return $id;
    }

    public function warnDuplicate(string $type, array $values, mixed $confirmed): void
    {
        if ($confirmed === true) return;
        $entity = $this->entities->getNewEntity($type);
        $entity->set($values);
        $service = $this->services->create($type);
        $duplicates = $service->findDuplicates($entity);
        if (!$duplicates || count($duplicates) === 0) return;
        $list = [];
        foreach ($duplicates as $record) {
            $service->prepareEntityForOutput($record);
            $list[] = ['id' => $record->getId(), 'name' => $record->get('name')];
        }
        throw ConflictSilent::createWithBody('eli-duplicate', json_encode(['scope' => $type, 'list' => $list], JSON_THROW_ON_ERROR));
    }

    public function contactDetails(array $input): array
    {
        $values = [];
        foreach (['emailAddress' => 254, 'phoneNumber' => 50] as $field => $maximum) {
            $value = $input[$field] ?? '';
            if (!is_string($value) || mb_strlen($value) > $maximum) throw new BadRequest('Enter valid contact details.');
            $value = trim($value);
            if ($value === '') continue;
            if (!$this->acl->checkField('Contact', $field, 'edit')) throw new Forbidden();
            if ($field === 'emailAddress' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                throw new BadRequest('Enter a valid email address.');
            }
            $values[$field] = $value;
        }
        return $values;
    }

    public function save(string $type, array $values, ?string $owner = null, ?string $team = null, array $options = []): Entity
    {
        $entity = $this->entities->getNewEntity($type);
        $team ??= $this->team();
        $entity->set($values + ['assignedUserId' => $owner ?? $this->user->getId()]);
        $entity->set('teamsIds', [$team]);
        $this->entities->saveEntity($entity, $options);
        $this->entities->getRDBRepository($type)->getRelation($entity, 'teams')->relateById($team);

        return $entity;
    }
}
