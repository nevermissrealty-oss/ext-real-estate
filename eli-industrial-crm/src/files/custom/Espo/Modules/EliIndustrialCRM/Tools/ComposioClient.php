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

    public function authConfig(string $id, ?float $deadline = null): array
    {
        return $this->request('GET', '/auth_configs/' . rawurlencode($id), deadline: $deadline);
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

    public function accounts(string $owner, string $toolkit, string $authConfig, ?float $deadline = null): array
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
            $result = $this->request('GET', '/connected_accounts?' . http_build_query($query), deadline: $deadline);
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

    /** Explicit post-approval send only. No attachments until provider encoding is proven. */
    public function sendEmail(string $provider, string $owner, string $account, string $to,
        string $subject, string $body): array
    {
        $tool = ConnectorCatalog::SENDERS[$provider][2] ?? throw new RuntimeException('Unsupported mailbox.');
        $args = $provider === 'gmail'
            ? ['recipient_email' => $to, 'subject' => $subject, 'body' => $body, 'is_html' => false, 'user_id' => 'me']
            : ['to' => $to, 'subject' => $subject, 'body' => $body, 'is_html' => false, 'save_to_sent_items' => true];
        $result = $this->request('POST', '/tools/execute/' . $tool, [
            'connected_account_id' => $account, 'user_id' => $owner, 'arguments' => $args,
        ]);
        if (($result['successful'] ?? false) !== true) {
            throw new RuntimeException('The provider did not confirm sending. Do not retry until reconciled.');
        }
        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        $row = is_array($data['response_data'] ?? null) ? $data['response_data'] : $data;
        return ['providerMessageId' => is_string($row['id'] ?? null) ? $row['id'] : null,
            'providerThreadId' => is_string($row['threadId'] ?? null) ? $row['threadId'] : null];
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
                'linkedin-profile' => ['FAKE Eli', 'FAKE', 'Eli'],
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
        if ($action === 'LINKEDIN_GET_MY_INFO') {
            $profile = $data['response_data'] ?? $data;
            $rows = is_string($profile['name'] ?? null) || is_string($profile['given_name'] ?? null) ? [$profile] : null;
        }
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

    /** Read only Inbox metadata. No write transport or arbitrary tool name is accepted. */
    public function inbox(string $toolkit, string $owner, string $account, string $sender, int $since,
        array $phrases, float $deadline): array
    {
        if (!filter_var($sender, FILTER_VALIDATE_EMAIL) || !preg_match('/^[a-z0-9._%+\-]+@[a-z0-9.\-]+$/iD', $sender)) {
            throw new RuntimeException('Unsupported sender address.');
        }
        if ($toolkit === 'outlook') {
            $result = $this->inboxRead('OUTLOOK_QUERY_EMAILS', $owner, $account, [
                'folder' => 'inbox', 'top' => 25, 'orderby' => 'receivedDateTime desc',
                'filter' => 'receivedDateTime ge ' . gmdate('Y-m-d\TH:i:s\Z', $since) . " and from/emailAddress/address eq '$sender'",
                'select' => ['from', 'subject', 'bodyPreview', 'receivedDateTime', 'conversationId', 'internetMessageHeaders'],
            ], $deadline);
            $data = $result['response_data'] ?? $result;
            $rows = $data['value'] ?? null;
            if (!is_array($rows) || !array_is_list($rows)) throw new RuntimeException('Unsupported Inbox response.');
            return ['rows' => $rows, 'complete' => empty($result['next_page_token']) &&
                empty($data['next_page_token']) && empty($data['@odata.nextLink'])];
        }
        if ($toolkit !== 'gmail') throw new RuntimeException('Unsupported Inbox.');
        $query = "from:$sender after:$since";
        if ($phrases) {
            $query .= ' {' . implode(' ', array_map(static fn ($phrase) => '"' . $phrase . '"', $phrases)) . '}';
        }
        $result = $this->inboxRead('GMAIL_FETCH_EMAILS', $owner, $account, [
            'query' => $query, 'user_id' => 'me', 'label_ids' => ['INBOX'],
            'include_spam_trash' => false, 'ids_only' => true, 'max_results' => 6,
        ], $deadline);
        $data = $result['response_data'] ?? $result;
        $messages = $data['messages'] ?? (($data['resultSizeEstimate'] ?? null) === 0 ? [] : null);
        if (!is_array($messages) || !array_is_list($messages)) throw new RuntimeException('Unsupported Inbox response.');
        $rows = [];
        $complete = empty($data['nextPageToken']) && empty($data['next_page_token']) &&
            empty($result['nextPageToken']) && empty($result['next_page_token']) && count($messages) <= 6;
        foreach (array_slice($messages, 0, 6) as $message) {
            $id = $message['id'] ?? null;
            if (!is_string($id) || !preg_match('/^[a-f0-9]{12,32}$/iD', $id)) {
                $complete = false;
                continue;
            }
            try {
                $response = $this->inboxRead('GMAIL_FETCH_MESSAGE_BY_MESSAGE_ID', $owner, $account,
                    ['user_id' => 'me', 'message_id' => $id, 'format' => 'metadata'], $deadline);
                $row = $response['response_data'] ?? $response;
                if (($row['id'] ?? null) !== $id) throw new RuntimeException('Unsupported message metadata.');
                $rows[] = $row;
            } catch (RuntimeException) {
                $complete = false;
                break;
            }
        }
        return ['rows' => $rows, 'complete' => $complete];
    }

    private function inboxRead(string $action, string $owner, string $account, array $args, float $deadline): array
    {
        $result = $this->request('POST', '/tools/execute/' . $action, [
            'connected_account_id' => $account, 'user_id' => $owner, 'arguments' => $args,
        ], deadline: $deadline);
        if (($result['successful'] ?? false) !== true || !is_array($result['data'] ?? null)) {
            throw new RuntimeException('The inbox read could not be verified.');
        }
        return $result['data'];
    }

    public function intakeSample(string $toolkit, string $owner, string $account, string $sender, float $deadline): ?array
    {
        $sender = EmailIntakeAllowlist::address($sender);
        if ($toolkit === 'outlook') {
            $result = $this->inboxRead('OUTLOOK_QUERY_EMAILS', $owner, $account, [
                'folder' => 'inbox', 'top' => 1, 'orderby' => 'receivedDateTime desc',
                'filter' => "from/emailAddress/address eq '$sender'",
                'select' => ['from', 'subject', 'body', 'receivedDateTime'],
            ], $deadline);
            $data = $result['response_data'] ?? $result;
            $rows = $data['value'] ?? null;
            if ($rows === []) return null;
            $row = $rows[0] ?? [];
            return $this->sample($sender, $row['from']['emailAddress']['address'] ?? null,
                $row['subject'] ?? '', $row['body']['content'] ?? null, $row['receivedDateTime'] ?? null);
        }
        if ($toolkit !== 'gmail') throw new RuntimeException('Unsupported intake mailbox.');

        $result = $this->inboxRead('GMAIL_FETCH_EMAILS', $owner, $account, [
            'query' => "from:$sender", 'user_id' => 'me', 'label_ids' => ['INBOX'],
            'include_spam_trash' => false, 'ids_only' => true, 'max_results' => 1,
        ], $deadline);
        $data = $result['response_data'] ?? $result;
        $messages = $data['messages'] ?? (($data['resultSizeEstimate'] ?? null) === 0 ? [] : null);
        if ($messages === []) return null;
        $id = $messages[0]['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{12,32}$/iD', $id)) {
            throw new RuntimeException('The sample email could not be verified.');
        }
        $result = $this->inboxRead('GMAIL_FETCH_MESSAGE_BY_MESSAGE_ID', $owner, $account,
            ['user_id' => 'me', 'message_id' => $id, 'format' => 'full'], $deadline);
        $row = $result['response_data'] ?? $result;
        $payload = $row['payload'] ?? null;
        if (($row['id'] ?? null) !== $id || !is_array($row['labelIds'] ?? null) ||
            !in_array('INBOX', $row['labelIds'], true) || !is_array($payload) || !is_array($payload['headers'] ?? null)) {
            throw new RuntimeException('The sample email could not be verified.');
        }
        $headers = [];
        foreach ($payload['headers'] as $header) {
            if (!is_string($header['name'] ?? null) || !is_string($header['value'] ?? null)) continue;
            $headers[strtolower($header['name'])][] = $header['value'];
        }
        $from = count($headers['from'] ?? []) === 1 ? $headers['from'][0] : null;
        if (is_string($from) && preg_match('/<([^<>]+)>\\s*$/D', $from, $address)) $from = $address[1];
        $time = filter_var($row['internalDate'] ?? null, FILTER_VALIDATE_INT);
        $body = $this->gmailSampleBody($payload, 'text/plain') ?? $this->gmailSampleBody($payload, 'text/html');
        return $this->sample($sender, $from, $headers['subject'][0] ?? '', $body,
            $time > 0 ? gmdate('c', intdiv($time, 1000)) : null);
    }

    private function sample(string $sender, mixed $from, mixed $subject, mixed $body, mixed $date): array
    {
        $time = is_string($date) ? strtotime($date) : false;
        if (!is_string($from) || strtolower(trim($from)) !== $sender || !$time || !is_string($subject) ||
            !mb_check_encoding($subject, 'UTF-8')) {
            throw new RuntimeException('The sample email sender or received date could not be verified.');
        }
        $text = is_string($body) && strlen($body) <= 1_000_000 && mb_check_encoding($body, 'UTF-8') ? $body : '';
        return ['sender' => $sender, 'subject' => mb_substr($subject, 0, 255), 'body' => $text,
            'receivedAt' => gmdate('Y-m-d\TH:i:s\Z', $time)];
    }

    private function gmailSampleBody(array $part, string $mime, int $depth = 0): ?string
    {
        if ($depth > 5 || !empty($part['filename']) || !empty($part['body']['attachmentId'])) return null;
        if (($part['mimeType'] ?? null) === $mime) {
            $data = $part['body']['data'] ?? null;
            if (!is_string($data) || strlen($data) > 1_333_336) return null;
            return base64_decode(strtr($data, '-_', '+/'), true) ?: null;
        }
        if (!str_starts_with((string) ($part['mimeType'] ?? ''), 'multipart/')) return null;
        foreach (array_slice(is_array($part['parts'] ?? null) ? $part['parts'] : [], 0, 20) as $child) {
            if (is_array($child) && ($body = $this->gmailSampleBody($child, $mime, $depth + 1)) !== null) return $body;
        }
        return null;
    }

    private function request(string $method, string $path, ?array $body = null, bool $disconnect = false,
        ?float $deadline = null): array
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
        if ($deadline !== null) {
            $budget = (int) (($deadline - microtime(true)) * 1000);
            if ($budget <= 0) throw new RuntimeException('The inbox read reached its time limit.');
            curl_setopt($curl, CURLOPT_TIMEOUT_MS, min(8000, $budget));
        }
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
