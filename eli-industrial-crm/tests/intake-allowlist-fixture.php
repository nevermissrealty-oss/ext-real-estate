<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools {
    function curl_init(string $url): \stdClass { return (object) ['url' => $url]; }
    function curl_setopt_array(\stdClass $handle, array $options): bool { $handle->options = $options; return true; }
    function curl_setopt(\stdClass $handle, int $option, mixed $value): bool { $handle->options[$option] = $value; return true; }
    function curl_getinfo(\stdClass $handle, int $option): int { return 200; }
    function curl_exec(\stdClass $handle): string
    {
        $next = array_shift($GLOBALS['sampleRequests']);
        if (!$next) throw new \LogicException('Unexpected provider call.');
        return json_encode($next($handle), JSON_THROW_ON_ERROR);
    }
}

namespace {
    use Espo\Core\Api\RequestNull;
    use Espo\Core\Application;
    use Espo\Core\Exceptions\BadRequest;
    use Espo\Core\Exceptions\Forbidden;
    use Espo\Entities\User;
    use Espo\Modules\EliIndustrialCRM\Api\Workspace;
    use Espo\Modules\EliIndustrialCRM\Jobs\EliEmailIntake;
    use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeAllowlist;
    use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeFetch;
    use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeTray;

    if (PHP_SAPI !== 'cli' || $argc !== 2 || getenv('ELI_PRIVATE_FIXTURE') !== '1') {
        throw new RuntimeException('Use a disposable fixture.');
    }
    chdir($argv[1]);
    require 'bootstrap.php';
    $app = new Application();
    $app->setupSystemUser();
    $container = $app->getContainer();
    $config = $container->get('config');
    if (!preg_match('/^eli_fixture_[a-z0-9]+$/D', (string) $config->get('database.dbname')) ||
        !in_array($config->get('database.host'), ['127.0.0.1', 'localhost', '::1'], true)) {
        throw new RuntimeException('Use a loopback fixture.');
    }
    $checks = 0;
    $check = static function (bool $ok, string $label) use (&$checks): void {
        if (!$ok) throw new LogicException($label);
        $checks++;
    };
    $entities = $container->get('entityManager');
    $users = $entities->getRDBRepository('User');
    $eli = $users->where(['userName' => 'eli.fixture'])->findOne();
    $joseph = $users->where(['userName' => 'admin'])->findOne();
    $ai = $users->where(['userName' => 'broker.fixture'])->findOne();
    if (!$eli || !$joseph || !$ai) throw new RuntimeException('Expected synthetic role fixtures.');
    $config->set('eliApproverId', $eli->getId());
    $config->set('cryptKey', 'fake-preview-owner-key');
    putenv('ELI_GOOGLE_JOSEPH_USERNAME=admin');
    putenv('ELI_IMPORT_ADMIN_USERNAME=another-admin.fixture');
    putenv('ELI_EMAIL_INTAKE_ENABLED=0');
    putenv('COMPOSIO_API_KEY=fake-provider-key');
    putenv('COMPOSIO_OUTLOOK_AUTH_CONFIG=fake-outlook');
    putenv('COMPOSIO_GMAIL_AUTH_CONFIG=fake-gmail');
    $outlookScopes = ['Mail.Read', 'Calendars.Read', 'MailboxSettings.Read', 'offline_access', 'User.Read'];
    putenv('COMPOSIO_OUTLOOK_AUTH_CONFIG_READ_SCOPES=' . implode(',', $outlookScopes));
    $pdo = $entities->getPDO();
    $snapshot = static function () use ($pdo): array {
        $counts = [];
        foreach (['email', 'job', 'eli_intake_item', 'eli_intake_message', 'eli_intake_checkpoint', 'eli_intake_allowlist',
            'eli_assist_usage', 'real_estate_property', 'contact', 'account', 'opportunity'] as $table) {
            $counts[$table] = (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
        }
        $counts['activePoll'] = (int) $pdo->query("SELECT COUNT(*) FROM scheduled_job WHERE job='EliEmailIntake' AND status='Active' AND deleted=0")->fetchColumn();
        $counts['sent'] = (int) $pdo->query("SELECT COUNT(*) FROM eli_approval_draft WHERE status='Sent'")->fetchColumn();
        return $counts;
    };
    $baseline = $snapshot();
    $factory = $app->getInjectableFactory();
    $allowlist = $factory->create(EmailIntakeAllowlist::class);
    if ($baseline['eli_intake_allowlist'] || $baseline['eli_intake_item'] || $baseline['activePoll']) {
        throw new RuntimeException('Expected a new fixture schema with no intake state or active polling.');
    }
    $request = static function (User $actor, string $op, ?array $body = null) use ($factory): array {
        $tray = $factory->createWith(EmailIntakeTray::class, ['user' => $actor]);
        $workspace = $factory->createWith(Workspace::class, ['user' => $actor, 'intake' => $tray]);
        $response = $workspace->process(new class($op, $body) extends RequestNull {
            public function __construct(private string $op, private ?array $body) {}
            public function getRouteParam(string $name): ?string { return $name === 'operation' ? $this->op : null; }
            public function getMethod(): string { return $this->body === null ? 'GET' : 'POST'; }
            public function getParsedBody(): stdClass { return (object) ($this->body ?? []); }
        });
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    };
    $fake = static function (string $method, string $path, array $payload, ?callable $inspect = null): Closure {
        return static function (stdClass $h) use ($method, $path, $payload, $inspect): array {
            if ($h->options[CURLOPT_CUSTOMREQUEST] !== $method || parse_url($h->url, PHP_URL_PATH) !== "/api/v3.1/$path") {
                throw new LogicException("Expected only $method $path.");
            }
            if ($inspect) $inspect($h);
            return $payload;
        };
    };
    $accounts = static function (User $user, string $toolkit, bool $active) use ($fake, $check): Closure {
        $owner = EmailIntakeFetch::owner($user, 'fake-preview-owner-key');
        return $fake('GET', 'connected_accounts', ['items' => $active ? [[
            'id' => 'fake-inbox', 'status' => 'ACTIVE', 'user_id' => $owner, 'auth_config' => ['id' => 'fake-' . $toolkit],
            'toolkit' => ['slug' => $toolkit],
        ]] : []], static function (stdClass $h) use ($owner, $check): void {
            parse_str(parse_url($h->url, PHP_URL_QUERY), $query);
            $check($query['user_ids'] === $owner && $query['account_type'] === 'PRIVATE', 'Account lookup is private and actor-bound.');
        });
    };
    $auth = static fn (string $toolkit, array $scopes) => $fake('GET', 'auth_configs/fake-' . $toolkit, [
        'id' => 'fake-' . $toolkit, 'toolkit' => ['slug' => $toolkit], 'auth_scheme' => 'OAUTH2', 'status' => 'ENABLED',
        'is_composio_managed' => $toolkit === 'outlook', 'type' => $toolkit === 'outlook' ? 'default' : 'custom',
        'credentials' => ['scopes' => $scopes],
    ]);
    $tx = $entities->getTransactionManager();
    $tx->start();
    try {
        $GLOBALS['sampleRequests'] = [];
        putenv('ELI_INTAKE_COSTAR_SENDERS=LEGACY@example.invalid, legacy@example.invalid');
        $check($allowlist->senders() === [], 'Runtime does not read the legacy environment.');
        $allowlist->migrate();
        $check($allowlist->senders() === ['legacy@example.invalid'], 'Migration normalized and deduplicated the legacy bundle.');
        putenv('ELI_INTAKE_COSTAR_SENDERS=must-not-return@example.invalid');
        $allowlist->migrate();
        $check($allowlist->senders() === ['legacy@example.invalid'], 'Migration is one-time.');
        $check($request($joseph, 'intake-count')['pending'] === 0 && $request($eli, 'intake-count')['pending'] === 0,
            'Joseph and Eli can see zero pending; the dedicated Joseph identity takes precedence.');
        foreach (['intake-count', 'intake-settings', 'intake-allowlist', 'intake-test-parse'] as $op) {
            try {
                $request($ai, $op, in_array($op, ['intake-allowlist', 'intake-test-parse'], true) ? [] : null);
                throw new LogicException("$op allowed the non-approver.");
            } catch (Forbidden) {
                $check(true, "$op denied the non-approver.");
            }
        }
        foreach (['*@example.invalid', 'User <sender@example.invalid>', 'one@example.invalid,two@example.invalid'] as $invalid) {
            try {
                $request($eli, 'intake-allowlist', ['action' => 'add', 'address' => $invalid]);
                throw new LogicException('Invalid input was accepted.');
            } catch (BadRequest) {
                $check(true, 'Invalid address rejected.');
            }
        }
        $original = 'listings@example.invalid';
        $forwarder = 'forwarder@example.invalid';
        $added = $request($joseph, 'intake-allowlist', ['action' => 'add', 'address' => strtoupper($original)]);
        $check($added['audit'][0]['by'] === 'admin' && $added['audit'][0]['address'] === $original &&
            $added['audit'][0]['action'] === 'Added' && strtotime($added['audit'][0]['at']) > 0, 'Addition is normalized and audited.');
        $check($request($eli, 'intake-allowlist', ['action' => 'add', 'address' => $original]) === $added,
            'A repeated add does not duplicate the sender or audit entry.');
        foreach (['Approved', 'Rejected', 'Pending', 'Expired'] as $status) {
            $entities->createEntity('EliIntakeItem', ['name' => 'FAKE approval-rate item', 'itemKey' => "fake-rate-$status",
                'sender' => $original, 'status' => $status, 'expiresAt' => '2000-01-01 00:00:00']);
        }
        $row = array_column($request($eli, 'intake-settings')['senders'], null, 'address')[$original];
        $check($row === ['address' => $original, 'approved' => 1, 'rejected' => 1, 'approvalRate' => 0.5],
            'Approval-rate counts only Approved and Rejected decisions.');
        $removed = $request($eli, 'intake-allowlist', ['action' => 'remove', 'address' => $original]);
        $check($removed['audit'][0]['by'] === 'eli.fixture' && $removed['audit'][0]['action'] === 'Removed',
            'Removal is audited.');
        $request($eli, 'intake-allowlist', ['action' => 'remove', 'address' => 'legacy@example.invalid']);
        $allowlist->migrate();
        $fetch = $factory->create(EmailIntakeFetch::class);
        $check($allowlist->senders() === [] && $fetch->poll($eli, gmdate('Y-m-d H:i:s')) === null,
            'Removing the last sender fails closed and never reads mail or reimports the environment.');

        $beforePreview = $snapshot();
        $beforeSettings = $request($eli, 'intake-settings');
        $GLOBALS['sampleRequests'] = [$accounts($joseph, 'outlook', false)];
        $missing = $request($joseph, 'intake-test-parse', ['mailbox' => 'outlook', 'address' => $forwarder]);
        $check(str_contains($missing['message'], 'do not have one verified') && !$GLOBALS['sampleRequests'],
            'Joseph without a connection does not fall back to Eli’s Inbox.');
        $GLOBALS['sampleRequests'] = [$accounts($eli, 'outlook', true), $auth('outlook', [...$outlookScopes, 'Mail.Send'])];
        $denied = $request($eli, 'intake-test-parse', ['mailbox' => 'outlook', 'address' => $forwarder]);
        $check(!isset($denied['sample']) && !$GLOBALS['sampleRequests'], 'A write-capable Outlook bundle is denied before reading.');

        $text = "Address: 42 FAKE Test Way\nCity: Edison\nState: NJ\nAvailable SF: 27,000 SF";
        $outlook = $fake('POST', 'tools/execute/OUTLOOK_QUERY_EMAILS', ['successful' => true, 'data' => ['response_data' => ['value' => [[
            'from' => ['emailAddress' => ['address' => $forwarder]], 'subject' => 'Fwd: FAKE Listing',
            'receivedDateTime' => '2026-12-21T14:00:00Z',
            'body' => ['content' => "---------- Forwarded message ---------\nFrom: FAKE Listings <$original>\nDate: Dec 21\n\n$text"],
        ]]]]], static function (stdClass $h) use ($eli, $forwarder, $check): void {
            $body = json_decode($h->options[CURLOPT_POSTFIELDS], true, flags: JSON_THROW_ON_ERROR);
            $check($body['user_id'] === EmailIntakeFetch::owner($eli, 'fake-preview-owner-key') &&
                $body['connected_account_id'] === 'fake-inbox' && $body['arguments']['folder'] === 'inbox' &&
                $body['arguments']['top'] === 1 && $body['arguments']['orderby'] === 'receivedDateTime desc' &&
                $body['arguments']['filter'] === "from/emailAddress/address eq '$forwarder'", 'Only Eli’s newest Inbox message from the exact sender was requested.');
        });
        $GLOBALS['sampleRequests'] = [$accounts($eli, 'outlook', true), $auth('outlook', $outlookScopes), $outlook];
        $result = $request($eli, 'intake-test-parse', ['mailbox' => 'outlook', 'address' => $forwarder]);
        $check($result['sample']['sender'] === $forwarder && $result['forwarded'] && $result['originalSender'] === $original &&
            $result['items'][0]['fields']['sf'] === '27,000 SF' && $result['items'][0]['confidence'] === 'Review' &&
            !isset($result['sample']['body']) && !$GLOBALS['sampleRequests'], 'Forwarder and quoted original remain separate; preview contains fields and confidence.');

        $gmail = ['https://www.googleapis.com/auth/gmail.readonly'];
        $id = 'aabbccdd01234567';
        $GLOBALS['sampleRequests'] = [$accounts($joseph, 'gmail', true), $auth('gmail', $gmail),
            $fake('POST', 'tools/execute/GMAIL_FETCH_EMAILS', ['successful' => true, 'data' => ['messages' => [['id' => $id]]]]),
            $fake('POST', 'tools/execute/GMAIL_FETCH_MESSAGE_BY_MESSAGE_ID', ['successful' => true, 'data' => [
                'id' => $id, 'labelIds' => ['INBOX'], 'internalDate' => '1797861600000',
                'payload' => ['mimeType' => 'multipart/mixed',
                    'headers' => [['name' => 'From', 'value' => "FAKE Listings <$original>"]],
                    'parts' => [['mimeType' => 'text/plain', 'body' => ['data' => rtrim(strtr(base64_encode($text), '+/', '-_'), '=')]]]],
            ]])];
        $result = $request($joseph, 'intake-test-parse', ['mailbox' => 'gmail', 'address' => $original]);
        $check($result['sample']['sender'] === $original && !$result['forwarded'] &&
            $result['items'][0]['fields']['address'] === '42 FAKE Test Way' && !$GLOBALS['sampleRequests'],
            'Joseph can use his own verified Gmail Inbox and receives a body-only preview.');
        $check($beforePreview === $snapshot() && $request($eli, 'intake-settings') === $beforeSettings,
            'Test-parse creates no records, adds no senders and logs no paid usage.');
        $factory->create(EliEmailIntake::class)->run();
        $check(!$GLOBALS['sampleRequests'] && $beforePreview === $snapshot(), 'Polling is off, with no new job or inbox rows.');
    } finally {
        $tx->rollback();
    }
    $check($baseline === $snapshot(), 'Test records and allowlist state rolled back.');
    $check($baseline['email'] === 0 && $baseline['sent'] === 0, 'Zero Email rows and Sent drafts.');
    echo "PASS: $checks intake allowlist and preview checks.\n";
}
