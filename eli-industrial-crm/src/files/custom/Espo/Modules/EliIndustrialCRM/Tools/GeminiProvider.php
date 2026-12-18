<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use RuntimeException;

final class GeminiProvider implements AssistProvider
{
    public function choose(string $model, string $prompt, string $question, array $tools): array
    {
        ProviderToolSchema::assertValid($tools);
        $key = trim((string) getenv('GEMINI_API_KEY'));
        if ($key === '' || preg_match('/[\r\n]/', $key) || !function_exists('curl_init')) {
            throw new RuntimeException('AI is offline.');
        }
        $curl = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent');
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => AssistMode::timeout(),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
            CURLOPT_POSTFIELDS => json_encode([
                'systemInstruction' => ['parts' => [['text' => $prompt]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $question]]]],
                'tools' => [['functionDeclarations' => $tools]],
                'toolConfig' => ['functionCallingConfig' => ['mode' => 'ANY']],
                'generationConfig' => ['maxOutputTokens' => 512] + (str_starts_with($model, 'gemini-3') ?
                    ['thinkingConfig' => ['thinkingLevel' => 'MINIMAL']] : []),
            ], JSON_THROW_ON_ERROR),
        ]);
        $deadline = hrtime(true) + min(10000, AssistMode::timeout() * 1000) * 1_000_000;
        for ($attempt = 0; ; $attempt++) {
            $remaining = (int) (($deadline - hrtime(true)) / 1_000_000);
            if ($remaining <= 0) throw new RuntimeException('AI request timed out.', 28);
            curl_setopt($curl, CURLOPT_TIMEOUT_MS, $remaining);
            $body = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($attempt >= AssistMode::retries() || !in_array($status, [502, 503, 504], true)) break;
        }
        if ($status !== 200 || !is_string($body)) {
            throw new RuntimeException('AI provider request failed.', curl_errno($curl) ?: $status);
        }
        $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $parts = $result['candidates'][0]['content']['parts'] ?? [];
        $calls = array_values(array_filter($parts, static fn ($part) => isset($part['functionCall'])));
        if (count($calls) !== 1) {
            throw new RuntimeException('AI could not interpret the request.');
        }
        return $calls[0]['functionCall'] + [
            'input' => (int) ($result['usageMetadata']['promptTokenCount'] ?? 0),
            'output' => (int) ($result['usageMetadata']['candidatesTokenCount'] ?? 0) +
                (int) ($result['usageMetadata']['thoughtsTokenCount'] ?? 0),
        ];
    }
}
