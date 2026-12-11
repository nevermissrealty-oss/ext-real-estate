<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use RuntimeException;

final class FixtureAssistProvider implements AssistProvider
{
    public function choose(string $model, string $prompt, string $question, array $tools): array
    {
        if (str_contains($question, 'FAKE provider error') || str_contains($question, 'FAKE timeout') ||
            str_contains($question, 'FAKE rate limit')) {
            throw new RuntimeException('Synthetic provider failure.');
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
}
