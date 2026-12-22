<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class EmailIntakeAllowlist
{
    private const STATE_KEY = 'sender-allowlist-v1';
    private const MAX_SENDERS = 100;

    public function __construct(private EntityManager $entities) {}

    public static function address(mixed $value): string
    {
        $address = is_string($value) ? strtolower(trim($value)) : '';
        if (strlen($address) > 254 || !filter_var($address, FILTER_VALIDATE_EMAIL) ||
            !preg_match('/^[a-z0-9._%+\-]+@[a-z0-9.\-]+$/D', $address)) {
            throw new BadRequest('Enter one exact sender email address, without a display name or wildcard.');
        }
        return $address;
    }

    public function migrate(): void
    {
        $this->entities->getTransactionManager()->run(function (): void {
            if ($this->state(true)) return;
            $entries = preg_split('/[\s,]+/', trim((string) getenv('ELI_INTAKE_COSTAR_SENDERS')), -1, PREG_SPLIT_NO_EMPTY);
            $senders = $audit = [];
            try {
                $senders = array_values(array_unique(array_map(self::address(...), $entries)));
                if (count($senders) > self::MAX_SENDERS) throw new BadRequest('Too many sender addresses.');
                foreach ($senders as $address) $audit[] = $this->event('Imported', $address, null);
            } catch (BadRequest) {
                $senders = [];
                $audit = [$this->event('Legacy allowlist rejected: enter valid exact addresses in settings.', null, null)];
            }
            sort($senders, SORT_STRING);
            $this->entities->createEntity('EliIntakeAllowlist', [
                'stateKey' => self::STATE_KEY, 'name' => 'Email intake sender settings', 'senders' => $senders,
                'auditLog' => json_encode($audit, JSON_THROW_ON_ERROR),
            ]);
        });
    }

    public function senders(): array
    {
        return $this->state()?->get('senders') ?? [];
    }

    public function settings(): array
    {
        $state = $this->state();
        $senders = $state?->get('senders') ?? [];
        $stats = [];
        if ($senders) {
            $parameters = implode(',', array_fill(0, count($senders), '?'));
            $query = $this->entities->getPDO()->prepare(
                "SELECT sender, status, COUNT(*) AS total FROM eli_intake_item
                 WHERE deleted = 0 AND sender IN ($parameters) AND status IN ('Approved', 'Rejected')
                 GROUP BY sender, status"
            );
            $query->execute($senders);
            foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $stats[$row['sender']][$row['status']] = (int) $row['total'];
            }
        }
        return [
            'senders' => array_map(static function (string $address) use ($stats): array {
                $approved = $stats[$address]['Approved'] ?? 0;
                $rejected = $stats[$address]['Rejected'] ?? 0;
                $total = $approved + $rejected;
                return ['address' => $address, 'approved' => $approved, 'rejected' => $rejected,
                    'approvalRate' => $total ? $approved / $total : null];
            }, $senders),
            'audit' => array_slice(array_reverse($this->audit($state)), 0, 100),
        ];
    }

    public function change(User $actor, mixed $action, mixed $value): array
    {
        if (!in_array($action, ['add', 'remove'], true)) throw new BadRequest('Choose Add or Remove.');
        $address = self::address($value);
        $this->entities->getTransactionManager()->run(function () use ($actor, $action, $address): void {
            $state = $this->state(true) ?? throw new Conflict('Email intake settings have not been initialized.');
            $senders = $state->get('senders') ?? [];
            $present = in_array($address, $senders, true);
            if (($action === 'add') === $present) return;
            if ($action === 'add' && count($senders) >= self::MAX_SENDERS) {
                throw new BadRequest('The allowlist can contain at most 100 addresses.');
            }
            $senders = $action === 'add' ? [...$senders, $address] : array_values(array_diff($senders, [$address]));
            sort($senders, SORT_STRING);
            $audit = [...$this->audit($state), $this->event($action === 'add' ? 'Added' : 'Removed', $address, $actor)];
            $state->set(['senders' => $senders, 'auditLog' => json_encode($audit, JSON_THROW_ON_ERROR)]);
            $this->entities->saveEntity($state);
        });
        return $this->settings();
    }

    private function state(bool $lock = false): ?Entity
    {
        $repo = $this->entities->getRDBRepository('EliIntakeAllowlist');
        return ($lock ? $repo->forUpdate() : $repo)->where(['stateKey' => self::STATE_KEY])->findOne();
    }

    private function audit(?Entity $state): array
    {
        return $state ? json_decode((string) $state->get('auditLog'), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    private function event(string $action, ?string $address, ?User $actor): array
    {
        return ['action' => $action, 'address' => $address, 'by' => $actor?->get('userName') ?? 'Server configuration',
            'userId' => $actor?->getId(), 'at' => gmdate('Y-m-d\TH:i:s\Z')];
    }
}
