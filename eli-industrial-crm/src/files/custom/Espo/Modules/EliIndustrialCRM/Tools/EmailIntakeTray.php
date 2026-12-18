<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class EmailIntakeTray
{
    private const FIELDS = ['address', 'city', 'state', 'postalCode', 'sf', 'docks', 'ceiling',
        'rent', 'landlordContact', 'brokerContact', 'listingId'];

    public function __construct(private User $user, private Config $config, private EntityManager $entities,
        private EmailIntakeDedupe $dedupe) {}

    public function allowed(): bool
    {
        return $this->user->isAdmin() || ($this->user->isRegular() && $this->user->getId() &&
            $this->user->getId() === $this->config->get('eliApproverId'));
    }

    public function count(): ?int
    {
        return $this->allowed() ? $this->entities->getRDBRepository('EliIntakeItem')->where($this->pending())->count() : null;
    }

    public function list(int $offset): array
    {
        $this->requireAccess();
        $rows = [];
        foreach ($this->entities->getRDBRepository('EliIntakeItem')->where($this->pending())
            ->order('expiresAt')->order('id')->limit(max(0, $offset), 25)->find() as $item) {
            $message = $this->entities->getEntityById('EliIntakeMessage', $item->get('sourceId'));
            $rows[] = ['id' => $item->getId(), 'revision' => (int) $item->get('revision'),
                'fields' => $item->get('fields'), 'sender' => $item->get('sender'),
                'messageId' => $item->get('sourceMessageId'), 'subject' => $message?->get('subject'),
                'confidence' => $item->get('confidence'), 'ambiguities' => $item->get('ambiguities'),
                'dedupeState' => $item->get('dedupeState'), 'matchedPropertyId' => $item->get('matchedPropertyId'),
                'expiresAt' => $item->get('expiresAt')];
        }
        return ['items' => $rows, 'total' => $this->count()];
    }

    public function source(string $id): array
    {
        $this->requireAccess();
        $item = $this->entities->getRDBRepository('EliIntakeItem')->where(['id' => $id] + $this->pending())->findOne();
        if (!$item) throw new NotFound();
        $message = $this->entities->getEntityById('EliIntakeMessage', $item->get('sourceId'));
        if (!$message) throw new NotFound();
        [, $body] = EmailIntakeExtraction::prepare($message->get('subject'), $message->get('body'));
        return ['body' => mb_substr($body, 0, 20000), 'truncated' => mb_strlen($body) > 20000,
            'attachments' => $message->get('attachments')];
    }

    public function update(string $id, mixed $action, array $input): array
    {
        $this->requireAccess();
        return $this->entities->getTransactionManager()->run(function () use ($id, $action, $input): array {
            $item = $this->entities->getRDBRepository('EliIntakeItem')->forUpdate()->where(['id' => $id])->findOne();
            if (!$item) throw new NotFound();
            $this->requirePending($item, $input['revision'] ?? null);
            if ($action === 'reject') {
                $item->set(['status' => 'Rejected', 'decisionById' => $this->user->getId(), 'decidedAt' => gmdate('Y-m-d H:i:s')]);
            } elseif ($action === 'edit') {
                $fields = (array) $item->get('fields');
                $edits = (array) ($input['fields'] ?? []);
                if (array_diff(array_keys($edits), self::FIELDS)) throw new BadRequest('Unknown tray field.');
                foreach ($edits as $key => $value) {
                    if ($value !== null && (!is_string($value) || mb_strlen($value) > 255)) {
                        throw new BadRequest('Tray fields must be text of at most 255 characters.');
                    }
                    $fields[$key] = trim((string) $value) !== '' ? trim($value) : null;
                }
                $fields = (object) $fields;
                $item->set(['fields' => $fields] + $this->dedupe->match($fields));
            } else {
                throw new BadRequest('Choose Edit or Reject.');
            }
            $item->set('revision', (int) $item->get('revision') + 1);
            $this->entities->saveEntity($item);
            return ['status' => $item->get('status')];
        });
    }

    private function requireAccess(): void
    {
        if (!$this->allowed()) throw new Forbidden('Only the configured approver or an administrator can review inbox items.');
    }

    private function requirePending(Entity $item, mixed $revision): void
    {
        if ($item->get('status') !== 'Pending' || $item->get('expiresAt') <= gmdate('Y-m-d H:i:s')) {
            throw new Conflict('This intake item is no longer pending.');
        }
        if ($revision !== (int) $item->get('revision')) throw new Conflict('This intake item changed. Reload it before deciding.');
    }

    private function pending(): array
    {
        return ['status' => 'Pending', 'expiresAt>' => gmdate('Y-m-d H:i:s')];
    }
}
