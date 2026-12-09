<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use RuntimeException;

final class ComposioClient
{
    private const BASE = 'https://backend.composio.dev/api/v3.1';

    public function configured(): bool
    {
        return trim((string) getenv('COMPOSIO_API_KEY')) !== '';
    }

    public function authConfig(string $id): array
    {
        return $this->request('GET', '/auth_configs/' . rawurlencode($id));
    }

    public function accounts(string $owner, string $toolkit, string $authConfig): array
    {
        $query = [
            'user_ids' => $owner,
            'auth_config_ids' => $authConfig,
            'toolkit_slugs' => $toolkit,
            'account_type' => 'PRIVATE',
            'statuses' => 'ACTIVE,INITIALIZING,INITIATED',
        ];
        // Composio v3.1 uses comma-separated array query parameters.
        $accounts = [];
        for ($page = 0; $page < 10; $page++) {
            $result = $this->request('GET', '/connected_accounts?' . http_build_query($query));
            if (!is_array($result['items'] ?? null)) {
                throw new RuntimeException('Connector status is temporarily unavailable.');
            }
            foreach ($result['items'] as $item) {
                if (($item['auth_config']['id'] ?? null) !== $authConfig ||
                    ($item['toolkit']['slug'] ?? null) !== $toolkit ||
                    ($item['user_id'] ?? $owner) !== $owner ||
                    ($item['experimental']['account_type'] ?? 'PRIVATE') !== 'PRIVATE') {
                    throw new RuntimeException('Connector status could not be verified.');
                }
                if (in_array($item['status'] ?? null, ['ACTIVE', 'INITIALIZING', 'INITIATED'], true) &&
                    is_string($item['id'] ?? null) && $item['id'] !== '') {
                    $accounts[$item['id']] = $item['status'];
                }
            }
            $query['cursor'] = $result['next_cursor'] ?? null;
            if (!$query['cursor']) {
                return $accounts;
            }
        }
        throw new RuntimeException('Connector status is temporarily unavailable.');
    }

    public function connect(string $owner, string $authConfig, string $callback): string
    {
        $result = $this->request('POST', '/connected_accounts/link', [
            'user_id' => $owner, 'auth_config_id' => $authConfig, 'callback_url' => $callback,
        ]);
        $url = $result['redirect_url'] ?? null;
        $parts = is_string($url) ? parse_url($url) : false;
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' ||
            !in_array($parts['host'] ?? '', ['connect.composio.dev', 'link.composio.dev', 'app.composio.dev'], true) ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            throw new RuntimeException('The connector authorization link could not be verified.');
        }
        return $url;
    }

    public function revoke(string $id): void
    {
        $this->request('POST', '/connected_accounts/' . rawurlencode($id) . '/revoke');
    }

    private function request(string $method, string $path, ?array $body = null): array
    {
        $key = trim((string) getenv('COMPOSIO_API_KEY'));
        if ($key === '' || preg_match('/[\r\n]/', $key) || !function_exists('curl_init')) {
            throw new RuntimeException('The server connection to the connector service is unavailable.');
        }
        $curl = curl_init(self::BASE . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'x-api-key: ' . $key],
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $result = is_string($raw) ? json_decode($raw, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($result)) {
            // Provider responses may contain credentials. Never return or log them.
            throw new RuntimeException('The connector service could not complete the request.');
        }
        return $result;
    }
}
