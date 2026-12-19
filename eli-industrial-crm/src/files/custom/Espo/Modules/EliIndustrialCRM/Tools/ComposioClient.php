<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use RuntimeException;
use Espo\Core\Utils\Config;
use Espo\ORM\EntityManager;

final class ComposioClient
{
    private const BASE = 'https://backend.composio.dev/api/v3.1';

    public function __construct(
        private Config $config,
        private EntityManager $entities,
        private Fixtures $fixtures,
    ) {}

    public function fixture(): bool
    {
        return getenv('ELI_CONNECTOR_FIXTURE') === '1' && getenv('ELI_PRIVATE_FIXTURE') === '1' &&
            PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1' &&
            preg_match('/^eli_fixture(?:_[a-z0-9]+)?$/D', (string) $this->config->get('database.dbname'));
    }

    public function configId(string $key, string $variable): string
    {
        return $this->fixture() ? $key : ($variable === '' ? '' : trim((string) getenv($variable)));
    }

    public function configured(): bool
    {
        return $this->fixture() || trim((string) getenv('COMPOSIO_API_KEY')) !== '';
    }

    public function authConfig(string $id): array
    {
        return $this->request('GET', '/auth_configs/' . rawurlencode($id));
    }

    public function verifiedReadConfig(string $id, string $toolkit, array $allowedScopes): bool
    {
        $config = $this->authConfig($id);
        $scopes = $config['credentials']['scopes'] ?? null;
        $scopes = is_string($scopes) ? preg_split('/[\s,]+/', trim($scopes)) : $scopes;
        if (is_array($scopes)) sort($scopes);
        sort($allowedScopes);
        return ($config['id'] ?? null) === $id && ($config['toolkit']['slug'] ?? null) === $toolkit &&
            ($config['type'] ?? null) === 'custom' && ($config['is_composio_managed'] ?? null) === false &&
            ($config['auth_scheme'] ?? null) === 'OAUTH2' && ($config['status'] ?? null) === 'ENABLED' &&
            $scopes === $allowedScopes;
    }

    public function outlookInboxPage(string $owner, string $account, array $senders, string $since, ?string $cursor): array
    {
        $senderFilter = implode(' or ', array_map(static fn (string $address) =>
            "from/emailAddress/address eq '" . str_replace("'", "''", $address) . "'", $senders));
        $args = [
            'folder' => 'inbox', 'top' => 25,
            'filter' => "receivedDateTime ge $since and ($senderFilter)",
            'select' => ['id', 'internetMessageId', 'from', 'subject', 'body', 'hasAttachments'],
        ];
        if ($cursor !== null) $args['page_token'] = $cursor;
        return $this->readOutlookIntake('OUTLOOK_QUERY_EMAILS', $owner, $account, $args);
    }

    public function outlookAttachmentMetadata(string $owner, string $account, string $message): array
    {
        $data = $this->readOutlookIntake('OUTLOOK_LIST_OUTLOOK_ATTACHMENTS', $owner, $account,
            ['message_id' => $message, 'response_detail' => 'minimal']);
        return array_values(array_map(static fn (array $row): array => array_intersect_key($row, array_flip([
            'id', 'name', 'size', 'contentType', 'isInline',
        ])), array_filter($data['rows'], 'is_array')));
    }

    private function readOutlookIntake(string $action, string $owner, string $account, array $arguments): array
    {
        $result = $this->request('POST', '/tools/execute/' . $action, [
            'connected_account_id' => $account, 'user_id' => $owner, 'arguments' => $arguments,
        ]);
        $data = $result['data'] ?? null;
        $rows = $data['response_data']['value'] ?? $data['value'] ?? $data['messages'] ?? null;
        $cursor = $data['next_page_token'] ?? $data['response_data']['next_page_token'] ?? null;
        if (($result['successful'] ?? false) !== true || !is_array($rows) || !array_is_list($rows) ||
            ($cursor !== null && !is_string($cursor))) {
            throw new RuntimeException('Outlook returned an unsupported inbox response.');
        }
        return ['rows' => $rows, 'cursor' => $cursor ?: null];
    }

    public function accounts(string $owner, string $toolkit, string $authConfig): array
    {
        if ($this->fixture()) {
            $row = $this->fixtureAccount($owner, $authConfig);
            return $row?->get('active') ? [$row->getId() => 'ACTIVE'] : [];
        }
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
                    ($item['user_id'] ?? null) !== $owner ||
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

    public function connect(string $owner, string $authConfig, string $callback): ?string
    {
        if ($this->fixture()) {
            $this->entities->getTransactionManager()->run(function () use ($owner, $authConfig): void {
                $row = $this->entities->getRDBRepository('EliConnectorFixture')->forUpdate()
                    ->where(['connectionKey' => $owner . ':' . $authConfig])->findOne()
                    ?? $this->entities->getNewEntity('EliConnectorFixture');
                $row->set(['connectionKey' => $owner . ':' . $authConfig, 'active' => true]);
                $this->entities->saveEntity($row);
                if (!$this->fixtures->contains('EliConnectorFixture', $row->getId())) {
                    $this->fixtures->register($row);
                }
            });
            return null;
        }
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

    public function disconnect(string $id, string $status): void
    {
        if ($this->fixture()) {
            $row = $this->entities->getEntityById('EliConnectorFixture', $id);
            if ($row) {
                $row->set('active', false);
                $this->entities->saveEntity($row);
            }
            return;
        }
        $path = '/connected_accounts/' . rawurlencode($id);
        match ($status) {
            'ACTIVE' => $this->request('POST', $path . '/revoke', disconnect: true),
            'INITIATED', 'INITIALIZING' => $this->request('DELETE', $path, disconnect: true),
            default => throw new RuntimeException('The connection state could not be verified.'),
        };
    }

    private function fixtureAccount(string $owner, string $toolkit): ?\Espo\ORM\Entity
    {
        return $this->entities->getRDBRepository('EliConnectorFixture')
            ->where(['connectionKey' => $owner . ':' . $toolkit])->findOne();
    }

    public function read(string $toolkit, string $kind, string $owner, string $account): array
    {
        [, $action, $fields] = ConnectorCatalog::READS[$toolkit][$kind];
        if ($this->fixture()) {
            return [array_combine($fields, match ($kind) {
                'ranges' => ['FAKE Leases', 'A1:C3', 3],
                'mail' => ['FAKE Warehouse inquiry', '2026-12-09', 'Normal', 'FAKE tenant asks about available space.'],
                'calendar' => ['FAKE Warehouse showing', '2026-12-09 10:00', '2026-12-09 11:00'],
                'files' => ['FAKE Warehouse flyer', 'application/pdf', 'https://drive.google.com/file/d/fake-flyer/view'],
                'audiences' => ['FAKE Warehouse contacts', 4],
                'campaigns' => ['FAKE Quarterly update', 'Draft'],
                'envelopes' => ['FAKE Lease document', 'Created'],
            })];
        }
        if (!$action) {
            throw new RuntimeException('This provider read is available only in the synthetic fixture.');
        }
        $result = $this->request('POST', '/tools/execute/' . $action, [
            'connected_account_id' => $account, 'user_id' => $owner, 'arguments' => (object) [],
        ]);
        if (($result['successful'] ?? false) !== true) {
            throw new RuntimeException('The connector read could not complete.');
        }
        $data = $result['data'] ?? [];
        $rows = $data['files'] ?? $data['value'] ?? $data['response_data']['value'] ??
            $data['response_data']['files'] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('The connector read returned an unsupported response.');
        }
        return array_map(static function (array $row) use ($fields): array {
            $output = [];
            foreach ($fields as $field) {
                $value = $row[$field] ?? null;
                if (in_array($field, ['start', 'end'], true) && is_array($value)) {
                    $value = $value['dateTime'] ?? null;
                }
                $output[$field] = is_scalar($value) ? mb_substr((string) $value, 0, 1000) : null;
            }
            return $output;
        }, array_slice(array_filter($rows, 'is_array'), 0, 100));
    }

    private function request(string $method, string $path, ?array $body = null, bool $disconnect = false): array
    {
        $key = trim((string) getenv('COMPOSIO_API_KEY'));
        if ($this->fixture() || $key === '' || preg_match('/[\r\n]/', $key) || !function_exists('curl_init')) {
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
        if ($disconnect && $status >= 200 && $status < 300 && $raw === '') {
            return [];
        }
        if ($status < 200 || $status >= 300 || !is_array($result)) {
            if ($disconnect && $status >= 400) {
                // Report the provider's error message, never the full response or credentials.
                $message = $result['error']['message'] ?? $result['message'] ?? $result['error'] ?? null;
                if (is_string($message) && trim($message) !== '') {
                    $message = str_replace($key, '[redacted]', $message);
                    throw new RuntimeException(mb_substr(str_replace(["\r", "\n"], ' ', $message), 0, 500));
                }
                throw new RuntimeException("The connector service rejected disconnect (HTTP $status).");
            }
            throw new RuntimeException('The connector service could not complete the request.');
        }
        return $result;
    }
}
