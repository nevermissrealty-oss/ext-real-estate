<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class EmailIntakeStore
{
    private const RETENTION_SECONDS = 14 * 86400;

    public function __construct(private EntityManager $entities, private EmailIntakeDedupe $dedupe) {}

    public function find(string $inbox, string $messageId): ?Entity
    {
        return $this->entities->getRDBRepository('EliIntakeMessage')
            ->where(['sourceKey' => hash('sha256', $inbox . "\0" . $messageId)])->findOne();
    }

    // Call under the per-database intake worker lock; the database also enforces uniqueness.
    public function capture(string $account, array $mail, string $now): Entity
    {
        $key = hash('sha256', $account . "\0" . $mail['id']);
        $reason = $mail['parseSkipReason'] ?? null;
        return $this->find($account, $mail['id']) ?? $this->entities->createEntity('EliIntakeMessage', [
            'name' => 'Inbox message', 'sourceKey' => $key, 'inboxKey' => $account, 'messageId' => $mail['id'],
            'sender' => $mail['sender'], 'subject' => $mail['subject'], 'body' => $mail['body'],
            'attachments' => $mail['attachments'], 'fetchedAt' => $now,
            'parseSkipReason' => $reason, 'parsedAt' => $reason === null ? null : $now,
        ]);
    }

    public function checkpoint(string $key): Entity
    {
        return $this->entities->getRDBRepository('EliIntakeCheckpoint')->where(['pollKey' => $key])->findOne() ??
            $this->entities->getNewEntity('EliIntakeCheckpoint')->set(['pollKey' => $key, 'name' => 'Inbox scan continuation']);
    }

    public function saveCheckpoint(Entity $checkpoint, ?string $cursor, string $since, string $started): void
    {
        if ($cursor === null && $checkpoint->isNew()) return;
        $checkpoint->set(['cursor' => $cursor, 'windowSince' => $since, 'windowStartedAt' => $started]);
        $this->entities->saveEntity($checkpoint);
    }

    public function stage(Entity $message, array $items, string $now): int
    {
        return $this->entities->getTransactionManager()->run(function () use ($message, $items, $now): int {
            $current = $this->entities->getRDBRepository('EliIntakeMessage')
                ->forUpdate()->where(['id' => $message->getId()])->findOne();
            if (!$current || $current->get('parsedAt')) return 0;
            $expires = gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + self::RETENTION_SECONDS);
            foreach (array_values($items) as $index => $item) {
                $this->entities->createEntity('EliIntakeItem', [
                    'name' => 'Inbox property candidate', 'itemKey' => hash('sha256', $current->getId() . ':' . $index),
                    'sourceId' => $current->getId(), 'sourceMessageId' => $current->get('messageId'),
                    'sender' => $current->get('sender'), 'status' => 'Pending', 'expiresAt' => $expires,
                ] + $this->dedupe->match($item['fields']) + $item);
            }
            $current->set('parsedAt', $now);
            $this->entities->saveEntity($current);
            return count($items);
        });
    }

    public function expire(string $now): int
    {
        $query = $this->entities->getQueryBuilder()->update()->in('EliIntakeItem')
            ->set(['status' => 'Expired'])
            ->where(['status' => 'Pending', 'expiresAt<=' => $now, 'deleted' => false])->build();
        return $this->entities->getQueryExecutor()->execute($query)->rowCount();
    }
}
