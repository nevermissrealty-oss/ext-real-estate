<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use RuntimeException;

final class FixtureAssistProvider implements AssistProvider
{
    public function choose(string $model, string $prompt, string $question, array $tools, ?int $timeoutSeconds = null): array
    {
        ProviderToolSchema::assertValid($tools);
        if (str_contains($question, 'FAKE timeout')) throw new RuntimeException('Synthetic provider timeout.', 28);
        if (str_contains($question, 'FAKE provider error') ||
            str_contains($question, 'FAKE rate limit')) {
            throw new RuntimeException('Synthetic provider failure.');
        }
        if (count($tools) === 1 && $tools[0]['name'] === 'extract_quick_log') {
            $args = $this->quickLog($question);
            if (preg_match('/^called Eric about Nicholas\b/i', $question)) {
                $args += $model === AssistMode::HYDROGEN ?
                    ['contact' => 'Eric', 'property' => 'Nicholas'] : ['ambiguous' => true];
            }
            return ['name' => 'extract_quick_log', 'args' => $args, 'input' => 110,
                'output' => $model === AssistMode::HYDROGEN ? 180 : 30];
        }
        if (count($tools) === 1 && $tools[0]['name'] === 'draft_email') {
            return ['name' => 'draft_email', 'args' => ['subject' => 'Industrial property follow-up',
                'body' => str_contains($question, 'FAKE malformed') ? 'Invented price: $100' : 'Here is an update on your space search.'],
                'input' => 120, 'output' => 20];
        }
        if (count($tools) === 1 && $tools[0]['name'] === 'explain_evidence') {
            return ['name' => 'explain_evidence', 'args' => ['focus' => 'missing'], 'input' => 200, 'output' => 20];
        }
        $q = mb_strtolower($question);
        $name = match (true) {
            str_contains($q, 'fake invalid tool') => 'invalid',
            str_contains($q, 'expire') => 'leases',
            str_contains($q, 'missing') => 'missing',
            str_contains($q, 'what happened'), str_contains($q, 'history') => 'history',
            str_contains($q, 'why'), str_contains($q, 'fit'), str_contains($q, 'shortlist') => 'match',
            str_contains($q, 'follow-ups') => 'tasks',
            default => 'search',
        };
        $args = match ($name) {
            'search' => str_contains($q, 'edison') ? ['scope' => 'property', 'query' => 'Edison',
                'status' => 'Available', 'minDocks' => 2, 'propertyType' => 'Warehouse'] : ['query' => $question],
            'match' => preg_match('/(?:requirement [0-9]+|broker contact(?: [0-9]+)?)/i', $question, $match) ? ['query' => $match[0]] : [],
            'history' => ['query' => trim(preg_replace('/^(what happened with|history of)\s+/i', '', $question), ' ?'),
                'scope' => str_contains($q, 'warehouse') ? 'property' : 'contact'],
            'missing' => str_contains($q, 'edison') ? ['query' => 'Edison'] : [],
            default => [],
        };
        return ['name' => $name, 'args' => str_contains($q, 'fake malformed') ? 'invalid' : $args, 'input' => 110, 'output' => 20];
    }

    private function quickLog(string $sentence): array
    {
        $patterns = [
            'contact' => '/(?:called|to|with) (Acme|FAKE Broker Contact(?: [0-9]+)?)/i',
            'property' => '/(?:about|showed|at) (30 Lake Drive|FAKE Warehouse(?: [0-9]+)?)/i',
            'street' => '/new listing (\d+ [A-Za-z ]+?(?:Drive|Road|Street|Avenue|Way))\b/i',
            'town' => '/\b(Edison|Newark)\b/i',
            'size' => '/\b([\d,]+k?\s*(?:sf|sq ft))\b/i',
            'docks' => '/\b(\d+ docks?)\b/i',
            'ceiling' => '/\b(\d+ (?:ft|feet) clear)\b/i',
            'driveIns' => '/\b(\d+ drive-ins?)\b/i',
            'followUp' => '/follow up ((?:next )?[a-z]+|\d{4}-\d{2}-\d{2})/i',
            'date' => '/\b(yesterday|today)\b/i',
            'interest' => '/\b(not interested|interested|under consideration)\b/i',
            'dealType' => '/\b(for sale|for lease)\b/i',
        ];
        $type = match (true) {
            preg_match('/\b(called|spoke)\b/i', $sentence) === 1 => 'Call',
            preg_match('/\bshowed\b/i', $sentence) === 1 => 'Showing',
            preg_match('/\bsent property details\b/i', $sentence) === 1 => 'Email',
            default => 'Note',
        };
        $change = match (true) {
            stripos($sentence, 'no longer available') !== false => 'status',
            stripos($sentence, 'new listing') !== false => 'listing',
            preg_match('/new requirement|wants/i', $sentence) === 1 => 'requirement',
            default => 'none',
        };
        $result = ['type' => $type, 'change' => $change];
        foreach ($patterns as $field => $pattern) {
            if (preg_match($pattern, $sentence, $match)) $result[$field] = $match[1];
        }
        return $result;
    }
}
