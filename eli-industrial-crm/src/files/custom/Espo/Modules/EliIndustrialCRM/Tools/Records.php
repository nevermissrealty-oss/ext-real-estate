<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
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

    public function visible(string $type): iterable
    {
        return $this->entities->getRDBRepository($type)
            ->clone($this->select->create()->from($type)->withStrictAccessControl()->build())
            ->find();
    }

    public function team(): string
    {
        $id = $this->user->get('defaultTeamId');
        if (!$id || !in_array($id, $this->user->getLinkMultipleIdList('teams'), true)) {
            throw new Forbidden('A default CRE team is required.');
        }
        return $id;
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
