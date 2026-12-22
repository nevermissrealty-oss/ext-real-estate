<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Hooks\EliNote;

use Espo\Core\Acl;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class RelatedStreams
{
    public function __construct(private EntityManager $entities, private Acl $acl, private User $user) {}

    public function afterSave(Entity $record): void
    {
        if (!$record->isNew() && !$record->isAttributeChanged('contactId') && !$record->isAttributeChanged('propertyId')) return;
        $parents = ['Contact' => $record->get('contactId'), 'RealEstateProperty' => $record->get('propertyId')];
        $repo = $this->entities->getRDBRepositoryByClass(Note::class);
        foreach ($this->entries($record) as $note) {
            if (($parents[$note->get('parentType')] ?? null) === $note->get('parentId')) {
                unset($parents[$note->get('parentType')]);
            } else {
                $this->entities->removeEntity($note, ['silent' => true]);
            }
        }
        foreach (array_filter($parents) as $scope => $id) {
            $parent = $this->entities->getEntityById($scope, $id);
            if (!$parent || !$this->acl->checkEntityRead($parent) || !$this->acl->checkEntityStream($parent)) continue;
            $note = $repo->getNew();
            $note->set(['type' => Note::TYPE_CREATE_RELATED, 'parentType' => $scope, 'parentId' => $id,
                'relatedType' => 'EliNote', 'relatedId' => $record->getId(), 'createdById' => $this->user->getId(),
                'data' => (object) ['eliWorkingNote' => true]]);
            $note->setAclIsProcessed();
            $note->setTeamsIds($record->getLinkMultipleIdList('teams'));
            $note->setUsersIds(array_values(array_filter([$record->get('assignedUserId')])));
            $this->entities->saveEntity($note, ['silent' => true]);
        }
    }

    public function afterRemove(Entity $record): void
    {
        foreach ($this->entries($record) as $note) $this->entities->removeEntity($note, ['silent' => true]);
    }

    public static function isProjection(mixed $data): bool
    {
        return ($data->eliWorkingNote ?? false) === true;
    }

    private function entries(Entity $record): iterable
    {
        foreach ($this->entities->getRDBRepositoryByClass(Note::class)->where([
            'relatedType' => 'EliNote', 'relatedId' => $record->getId(), 'type' => Note::TYPE_CREATE_RELATED,
        ])->find() as $note) {
            if (self::isProjection($note->get('data'))) yield $note;
        }
    }
}
