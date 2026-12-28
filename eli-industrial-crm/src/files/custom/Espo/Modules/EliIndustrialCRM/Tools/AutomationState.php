<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\ORM\EntityManager;

final class AutomationState
{
    private const PLANS = [
        'missing-specs' => [
            'name' => 'Missing-specs tray',
            'trigger' => 'Scheduled check for Properties with blank industrial specifications',
            'frequency' => 'Daily at 08:00 America/New_York',
            'reads' => 'Property name, status, building SF, available SF and clear height',
            'creates' => 'One internal review item per Property with a missing specification',
            'lands' => 'CRM review tray',
        ],
        'stale-opportunity' => [
            'name' => 'Stale-opportunity draft',
            'trigger' => 'Scheduled check for open Opportunities with no logged activity for 14 days',
            'frequency' => 'Daily at 08:15 America/New_York',
            'reads' => 'Opportunity name, stage, creation date and linked activity dates',
            'creates' => 'One internal next-step draft per qualifying Opportunity',
            'lands' => 'CRM Approval Queue',
        ],
        'follow-up' => [
            'name' => 'Follow-up draft',
            'trigger' => 'Scheduled check for incomplete Tasks due today with a title starting “Follow up”',
            'frequency' => 'Daily at 08:30 America/New_York',
            'reads' => 'Task name, due date, status and linked record label',
            'creates' => 'One internal follow-up draft per qualifying Task',
            'lands' => 'CRM Approval Queue',
        ],
    ];

    public function __construct(private EntityManager $entities) {}

    public function page(): array
    {
        // Read kill and toggle state in one database snapshot.
        $events = $this->entities->getPDO()->query("SELECT e.workflow_key, e.event FROM eli_automation_event e
            INNER JOIN (
                SELECT MAX(sequence) AS sequence FROM eli_automation_event
                WHERE event IN ('on', 'off', 'kill') GROUP BY workflow_key
            ) latest ON latest.sequence = e.sequence")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $killed = ($events[''] ?? '') === 'kill';
        $rows = [];
        foreach (self::PLANS as $key => $plan) {
            $rows[] = $plan + ['key' => $key, 'enabled' => !$killed && ($events[$key] ?? '') === 'on',
                'confirmation' => $this->confirmation($key), 'lastRunAt' => null];
        }
        return ['engine' => 'stubbed', 'killSwitch' => $killed, 'workflows' => $rows];
    }

    public function audit(int $before): array
    {
        $query = $this->entities->getPDO()->prepare('SELECT sequence, workflow_key AS workflowKey, event, reason,
            actor_id AS actorId, recorded_at AS recordedAt FROM eli_automation_event
            WHERE (? <= 0 OR sequence < ?) ORDER BY sequence DESC LIMIT 51');
        $query->execute([$before, $before]);
        $rows = $query->fetchAll(\PDO::FETCH_ASSOC);
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        return ['events' => $rows, 'before' => $more ? end($rows)['sequence'] : null];
    }

    public function change(string $actor, string $operation, array $input): array
    {
        return $this->entities->getTransactionManager()->run(function () use ($actor, $operation, $input): array {
            // Authorization admits one configured administrator. Serialize their ledger appends.
            $this->entities->getRDBRepository('User')->forUpdate()->where(['id' => $actor])->findOne();
            $pdo = $this->entities->getPDO();
            $key = $input['key'] ?? null;
            $known = is_string($key) && isset(self::PLANS[$key]);
            $write = function (string $event, string $reason, int $status) use ($pdo, $actor, $known, $key): array {
                $pdo->prepare('INSERT INTO eli_automation_event (workflow_key, event, reason, actor_id, recorded_at)
                    VALUES (?, ?, ?, ?, UTC_TIMESTAMP())')->execute([$known ? $key : null, $event, $reason, $actor]);
                return [$status, ['message' => $reason] + $this->page()];
            };

            if (!in_array($operation, ['toggle', 'kill'], true)) {
                return $write('refused', 'Execution and sending are unavailable. The engine is disconnected.', 409);
            }
            if ($operation === 'kill') {
                if ($input) return $write('refused', 'The kill switch takes no parameters.', 400);
                return $write('kill', 'Kill switch active. All workflows are off and enabling is blocked.', 200);
            }
            if (!$known) return $write('refused', 'Workflow refused. Only the three internal draft or tray concepts are allowed.', 400);
            if (array_diff(array_keys($input), ['key', 'enabled', 'confirmation']) || !is_bool($input['enabled'] ?? null)) {
                return $write('refused', 'Use only the displayed workflow toggle and its confirmation.', 400);
            }
            if (!$input['enabled']) return $write('off', 'Workflow turned off.', 200);
            if ($pdo->query("SELECT 1 FROM eli_automation_event WHERE event = 'kill' LIMIT 1")->fetchColumn()) {
                return $write('refused', 'Enabling is blocked by the kill switch.', 409);
            }
            if (($input['confirmation'] ?? null) !== $this->confirmation($key)) {
                return $write('refused', 'Review and confirm the current workflow plan before enabling.', 409);
            }
            return $write('on', 'Saved as on for planning. The disconnected engine cannot run it.', 200);
        });
    }

    private function confirmation(string $key): string
    {
        return hash('sha256', json_encode([$key, self::PLANS[$key]], JSON_THROW_ON_ERROR));
    }
}
