<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Entities\User;
use Espo\Core\Utils\Config;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class AssistUsage
{
    private const QUICK_LOG = 'Quick Log';
    private const QUICK_LOG_REVIEW = 'Quick Log second pass';

    public function __construct(private EntityManager $entities, private User $user, private Config $config) {}

    private function approverQuickLog(bool $quickLog): bool
    {
        return $quickLog && $this->user->getId() === $this->config->get('eliApproverId');
    }

    private function userCap(bool $quickLog): int
    {
        return (int) ($this->approverQuickLog($quickLog) ?
            $this->cap('ELI_AI_APPROVER_DAILY_REQUEST_CAP', 150) : $this->cap('ELI_AI_USER_DAILY_REQUEST_CAP', 25));
    }

    private function userDaily(bool $quickLog): int
    {
        $where = [
            'startedAt>=' => gmdate('Y-m-d') . ' 00:00:00', 'assignedUserId' => $this->user->getId(),
        ];
        if ($quickLog) $where['name!='] = self::QUICK_LOG_REVIEW;
        return $this->entities->getRDBRepository('EliAssistUsage')->where($where)->count();
    }

    private function dailySpendCap(bool $quickLog): float
    {
        return $this->cap('ELI_AI_DAILY_SPEND_CAP', $this->approverQuickLog($quickLog) ? 2.0 : 0.50);
    }

    public function remaining(string $provider): int
    {
        $remaining = $this->userCap(true) - $this->userDaily(true);
        $estimate = $this->estimate($provider, AssistMode::LITE, 1000, 128);
        $summary = $this->summary(true);
        $month = $summary['monthly'];
        if ($month['quickLogs'] > 0) $estimate = $month['quickLogCost'] / $month['quickLogs'];
        foreach (['daily', 'monthly'] as $period) {
            $usage = $summary[$period];
            $remaining = min($remaining, $usage['requestCap'] - $usage['requests']);
            $budget = $usage['spendCap'] - $usage['estimatedCost'];
            if ($budget <= 0) return 0;
            if ($estimate > 0) {
                $remaining = min($remaining, floor($budget / $estimate));
            }
        }
        return max(0, (int) $remaining);
    }

    public function summary(bool $quickLog = false): array
    {
        $result = [];
        foreach (['daily' => 'Y-m-d', 'monthly' => 'Y-m-01'] as $period => $date) {
            $totals = ['requests' => 0, 'estimatedCost' => 0.0, 'inputTokens' => 0, 'outputTokens' => 0];
            $quickLogs = 0;
            $quickLogCost = 0.0;
            foreach ($this->entities->getRDBRepository('EliAssistUsage')
                ->where(['startedAt>=' => gmdate($date) . ' 00:00:00'])->find() as $row) {
                $totals['requests']++;
                foreach (['estimatedCost', 'inputTokens', 'outputTokens'] as $field) {
                    $totals[$field] += $row->get($field) ?? 0;
                }
                if ($quickLog && $row->get('assignedUserId') === $this->user->getId() &&
                    $row->get('outcome') === 'Success') {
                    if ($row->get('name') === self::QUICK_LOG) $quickLogs++;
                    if (in_array($row->get('name'), [self::QUICK_LOG, self::QUICK_LOG_REVIEW], true)) {
                        $quickLogCost += (float) $row->get('estimatedCost');
                    }
                }
            }
            $result[$period] = $totals + [
                'requestCap' => (int) $this->cap('ELI_AI_' . strtoupper($period) . '_REQUEST_CAP',
                    $period === 'daily' ? ($this->approverQuickLog($quickLog) ? 200 : 50) : 500),
                'spendCap' => $period === 'monthly' ? min(2.0, $this->limit('ELI_AI_MONTHLY_SPEND_CAP', 2)) :
                    $this->dailySpendCap($quickLog),
                ...($quickLog ? ['quickLogs' => $quickLogs, 'quickLogCost' => $quickLogCost] : []),
            ];
        }
        return $result + ['perUserDailyCap' => $this->userCap($quickLog)];
    }

    public function reserve(string $provider, string $model, ?string &$denial = null, ?int $quickLogInputBound = null): ?Entity
    {
        $quickLog = $quickLogInputBound !== null;
        $secondPass = $quickLog && $model === AssistMode::HYDROGEN;
        if ($provider !== 'gemini-stub' && $model === AssistMode::HYDROGEN &&
            ($this->limit('ELI_AI_HYDROGEN_INPUT_PER_MILLION', 0) <= 0 ||
                $this->limit('ELI_AI_HYDROGEN_OUTPUT_PER_MILLION', 0) <= 0)) {
            $denial = 'Hydrogen pricing is not configured; AI could not safely reserve this review.';
            return null;
        }
        $pdo = $this->entities->getPDO();
        $lock = "CONCAT('eli-ai:', DATABASE())";
        if ((int) $pdo->query("SELECT GET_LOCK($lock, 3)")->fetchColumn() !== 1) {
            $denial = 'AI usage accounting is busy. Try again.';
            return null;
        }
        try {
            $repo = $this->entities->getRDBRepository('EliAssistUsage');
            $userDaily = $this->userDaily($quickLog);
            if (!$secondPass && $userDaily >= $this->userCap($quickLog)) {
                $denial = 'Your daily AI request limit has been reached.';
                return null;
            }
            $reservation = $this->estimate($provider, $model, $quickLogInputBound ?? 32000,
                $model === AssistMode::HYDROGEN ? 4096 : 2048);
            foreach ([
                ['Y-m-d', 'ELI_AI_DAILY_REQUEST_CAP', $this->approverQuickLog($quickLog) ? 200 : 50, 'ELI_AI_DAILY_SPEND_CAP',
                    $this->dailySpendCap($quickLog)],
                ['Y-m-01', 'ELI_AI_MONTHLY_REQUEST_CAP', 500, 'ELI_AI_MONTHLY_SPEND_CAP', 2],
            ] as [$date, $countVar, $count, $spendVar, $spend]) {
                $rows = $repo->where(['startedAt>=' => gmdate($date) . ' 00:00:00'])->find();
                $total = $requests = 0;
                foreach ($rows as $row) {
                    $requests++;
                    $total += $row->get('estimatedCost');
                }
                $spendLimit = $this->cap($spendVar, $spend);
                $period = $date === 'Y-m-d' ? 'daily' : 'monthly';
                $slotsForPrimary = $secondPass && $period === 'daily' ? max(0, $this->userCap(true) - $userDaily) : 0;
                if ($requests + $slotsForPrimary >= $this->cap($countVar, $count)) {
                    $denial = "The CRM $period AI request limit has been reached.";
                    return null;
                }
                if ($total + $reservation > $spendLimit) {
                    $denial = "This review would exceed the CRM $period AI spend cap.";
                    return null;
                }
            }
            $row = $this->entities->getNewEntity('EliAssistUsage');
            $row->set(['name' => !$quickLog ? 'Assistant request' : ($secondPass ? self::QUICK_LOG_REVIEW : self::QUICK_LOG),
                'provider' => $provider, 'model' => $model,
                'assignedUserId' => $this->user->getId(), 'startedAt' => gmdate('Y-m-d H:i:s'),
                'estimatedCost' => $reservation, 'outcome' => 'Pending']);
            $this->entities->saveEntity($row);
            return $row;
        } finally {
            $pdo->query("SELECT RELEASE_LOCK($lock)");
        }
    }

    public function finish(Entity $row, array $result, int $latency, bool $success): void
    {
        $input = max(0, (int) ($result['input'] ?? 0));
        $output = max(0, (int) ($result['output'] ?? 0));
        $row->set(['inputTokens' => $input, 'outputTokens' => $output, 'latencyMs' => $latency,
            'estimatedCost' => $input || $output ?
                $this->estimate($row->get('provider'), $row->get('model'), $input, $output) : $row->get('estimatedCost'),
            'outcome' => $success ? 'Success' : 'Failure']);
        $this->entities->saveEntity($row);
    }

    private function estimate(string $provider, string $model, int $input, int $output): float
    {
        $prefix = $model === AssistMode::HYDROGEN && $provider !== 'gemini-stub' ? 'ELI_AI_HYDROGEN_' : 'ELI_AI_';
        return ($input * $this->limit($prefix . 'INPUT_PER_MILLION', 0.25)
            + $output * $this->limit($prefix . 'OUTPUT_PER_MILLION', 1.50)) / 1_000_000;
    }

    private function cap(string $name, float $maximum): float
    {
        return min($maximum, $this->limit($name, $maximum));
    }

    private function limit(string $name, float $default): float
    {
        $value = getenv($name);
        return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0 ? (float) $value : $default;
    }
}
