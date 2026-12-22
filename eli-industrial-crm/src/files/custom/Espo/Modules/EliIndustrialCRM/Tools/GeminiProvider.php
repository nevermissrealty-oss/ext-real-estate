<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use RuntimeException;

final class GeminiProvider implements AssistProvider
{
    public function choose(string $model, string $prompt, string $question, array $tools, ?int $timeoutSeconds = null): array
    {
        ProviderToolSchema::assertValid($tools);
        $key = trim((string) getenv('GEMINI_API_KEY'));
        if ($key === '' || preg_match('/[\r\n]/', $key) || !function_exists('curl_init')) {
            throw new RuntimeException('AI is offline.');
        }
        if (strlen($prompt) + strlen($question) + strlen(json_encode($tools, JSON_THROW_ON_ERROR)) > 24000) {
            throw new RuntimeException('The review exceeds the reserved provider input size.');
        }
        $curl = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent');
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => min(AssistMode::timeout($model), $timeoutSeconds ?? PHP_INT_MAX),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
            CURLOPT_POSTFIELDS => json_encode([
                'systemInstruction' => ['parts' => [['text' => $prompt]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $question]]]],
                'tools' => [['functionDeclarations' => $tools]],
                'toolConfig' => ['functionCallingConfig' => ['mode' => 'ANY']],
                'generationConfig' => [
                    'maxOutputTokens' => $model === AssistMode::HYDROGEN ? 4096 : 512,
                    'thinkingConfig' => ['thinkingLevel' => $model === AssistMode::HYDROGEN ? 'MEDIUM' : 'MINIMAL'],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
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
