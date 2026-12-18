<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Exceptions\NotFound;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use PDOException;

final class AlertAcknowledgements
{
    private const TYPE = 'EliAlertAcknowledgement';

    public function __construct(private EntityManager $entities, private User $user) {}

    public function annotate(array $rows, string $kind, string $idField, string $dateField): array
    {
        if (!$rows) return [];
        $lookup = [];
        foreach ($rows as $index => $row) {
            $lookup[$this->key($kind, $row[$idField], $row[$dateField])][] = $index;
        }
        foreach ($this->entities->getRDBRepository(self::TYPE)->where(['ackKey' => array_keys($lookup)])->find() as $ack) {
            foreach ($lookup[$ack->get('ackKey')] as $index) {
                $rows[$index]['acknowledgement'] = ['who' => $ack->get('actorName'), 'when' => $ack->get('acknowledgedAt')];
            }
        }
        return $rows;
    }

    public function acknowledge(array $eligible, string $kind, string $idField, string $dateField, mixed $id): array
    {
        foreach ($eligible as $row) {
            if (!is_string($id) || $row[$idField] !== $id) continue;
            $key = $this->key($kind, $id, $row[$dateField]);
            $repo = $this->entities->getRDBRepository(self::TYPE);
            if (!$repo->where(['ackKey' => $key])->findOne()) {
                $ack = $this->entities->getNewEntity(self::TYPE);
                $ack->set(['name' => 'Alert acknowledgement', 'ackKey' => $key, 'recordId' => $id,
                    'actorId' => $this->user->getId(), 'actorName' => $this->user->get('name'),
                    'acknowledgedAt' => gmdate('Y-m-d H:i:s')]);
                try {
                    $this->entities->saveEntity($ack, ['silent' => true]);
                } catch (PDOException $error) {
                    if (!$repo->where(['ackKey' => $key])->findOne()) throw $error;
                }
            }
            return $this->annotate([$row], $kind, $idField, $dateField)[0]['acknowledgement'];
        }
        throw new NotFound('This record has no current alert you can acknowledge.');
    }

    private function key(string $kind, string $id, string $date): string
    {
        return hash('sha256', "$kind:$id:$date");
    }
}
