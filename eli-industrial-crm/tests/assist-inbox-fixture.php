<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools {
    function curl_init(string $url): \stdClass { return (object) ['url' => $url]; }
    function curl_setopt_array(\stdClass $handle, array $options): bool { $handle->options = $options; return true; }
    function curl_setopt(\stdClass $handle, int $option, mixed $value): bool { $handle->options[$option] = $value; return true; }
    function curl_getinfo(\stdClass $handle, int $option): int { return 200; }
    function curl_exec(\stdClass $handle): string
    {
        $callback = array_shift($GLOBALS['fakeInboxCalls']);
        if (!$callback) throw new \LogicException('Unexpected provider request.');
        return json_encode($callback($handle), JSON_THROW_ON_ERROR);
    }
}

namespace {
    use Espo\Core\Application;
    use Espo\Core\Exceptions\BadRequest;
    use Espo\Core\Exceptions\Forbidden;
    use Espo\Modules\EliIndustrialCRM\Tools\AssistMode;
    use Espo\Modules\EliIndustrialCRM\Tools\AssistTools;
    use Espo\Modules\EliIndustrialCRM\Tools\BusselAi;
    use Espo\Modules\EliIndustrialCRM\Tools\PropertyLocation;
    use Espo\Modules\EliIndustrialCRM\Tools\Records;

    if (PHP_SAPI !== 'cli' || $argc !== 2 || getenv('ELI_PRIVATE_FIXTURE') !== '1') {
        throw new RuntimeException('Use a disposable fixture.');
    }
    chdir($argv[1]);
    require 'bootstrap.php';
    $app = new Application();
    $container = $app->getContainer();
    $config = $container->get('config');
    if (!preg_match('/^eli_fixture(?:_[a-z0-9]+)?$/D', (string) $config->get('database.dbname')) ||
        !in_array($config->get('database.host'), ['localhost', '127.0.0.1', '::1'], true)) {
        throw new RuntimeException('Expected a loopback fixture database.');
    }
    $entities = $container->get('entityManager');
    $user = $entities->getRDBRepository('User')->where(['userName' => 'eli.fixture'])->findOne();
    if (!$user) throw new RuntimeException('Expected the synthetic Eli account.');
    $container->set('user', $user);
    $config->set('cryptKey', 'synthetic-inbox-key');
    $factory = $app->getInjectableFactory();
    $tool = $factory->create(AssistTools::class);
    $records = $factory->create(Records::class);
    $checks = 0;
    $check = static function (bool $condition, string $message) use (&$checks): void {
        if (!$condition) throw new LogicException($message);
        $checks++;
    };
    $expect = static function (string $method, string $path, array $result, ?callable $inspect = null): Closure {
        return static function (stdClass $handle) use ($method, $path, $result, $inspect): array {
            if (($handle->options[CURLOPT_CUSTOMREQUEST] ?? (!empty($handle->options[CURLOPT_POST]) ? 'POST' : null)) !== $method ||
                parse_url($handle->url, PHP_URL_PATH) !== $path) throw new LogicException("Expected only $method $path.");
            if ($inspect) $inspect($handle);
            return $result;
        };
    };
    $owner = hash_hmac('sha256', 'eli-composio:' . $user->getId(), 'synthetic-inbox-key');
    $accounts = static fn (string $toolkit, string $id, array $statuses) => $expect('GET', '/api/v3.1/connected_accounts', [
        'items' => array_map(static fn ($status) => ['status' => $status, 'id' => 'fake-' . $status, 'user_id' => $owner,
            'auth_config' => ['id' => $id], 'toolkit' => ['slug' => $toolkit]], $statuses),
    ], static function (stdClass $h) use ($owner, $check): void {
        parse_str(parse_url($h->url, PHP_URL_QUERY), $params);
        $check(($params['user_ids'] ?? '') === $owner && ($params['account_type'] ?? '') === 'PRIVATE',
            'Only the signed-in synthetic owner’s private connections are queried.');
    });
    $auth = static fn (string $toolkit, string $id, array $scopes, bool $managed) =>
        $expect('GET', '/api/v3.1/auth_configs/' . $id, ['id' => $id, 'type' => $managed ? 'default' : 'custom',
            'status' => 'ENABLED', 'is_composio_managed' => $managed, 'auth_scheme' => 'OAUTH2',
            'toolkit' => ['slug' => $toolkit], 'credentials' => ['scopes' => $scopes]]);
    $gmail = $auth('gmail', 'fake-gmail', ['https://www.googleapis.com/auth/gmail.readonly'], false);
    $size = random_int(300000, 600000);
    $suffix = bin2hex(random_bytes(4));
    $name = "Adhive $suffix FAKE";
    $sender = "$suffix@example.invalid";
    $street = "70 FAKE $suffix Way";
    $property = "$size SF";
    $question = "Did $name reply about the $property building in the last 12 days?";
    $args = ['contact' => $name, 'property' => $property];
    $messageId = 'a1b2c3d4e5f6abcd';
    $reply = ['id' => $messageId, 'threadId' => 'a1b2c3d4e5f6aaaa', 'labelIds' => ['INBOX'],
        'internalDate' => (string) ((time() - 3600) * 1000), 'payload' => ['headers' => [
            ['name' => 'From', 'value' => "$name <$sender>"], ['name' => 'Subject', 'value' => "Re: $street"],
            ['name' => 'In-Reply-To', 'value' => '<fake-original@example.invalid>'],
        ]]];
    $list = static function (array $data) use ($expect, $owner, $sender, $street, $check): Closure {
        return $expect('POST', '/api/v3.1/tools/execute/GMAIL_FETCH_EMAILS', ['successful' => true, 'data' => $data],
            static function (stdClass $h) use ($owner, $sender, $street, $check): void {
                $body = json_decode($h->options[CURLOPT_POSTFIELDS], true, flags: JSON_THROW_ON_ERROR);
                $arguments = $body['arguments'];
                $check($body['user_id'] === $owner && $body['connected_account_id'] === 'fake-ACTIVE' &&
                    $arguments['label_ids'] === ['INBOX'] && $arguments['ids_only'] === true &&
                    str_contains($arguments['query'], "from:$sender") && str_contains($arguments['query'], "\"$street\""),
                    'Inbox queries are bounded and grounded in a verified address and property.');
            });
    };
    $read = $expect('POST', '/api/v3.1/tools/execute/GMAIL_FETCH_MESSAGE_BY_MESSAGE_ID',
        ['successful' => true, 'data' => $reply], static function (stdClass $h) use ($check, $messageId): void {
            $args = json_decode($h->options[CURLOPT_POSTFIELDS], true, flags: JSON_THROW_ON_ERROR)['arguments'];
            $check($args === ['user_id' => 'me', 'message_id' => $messageId, 'format' => 'metadata'], 'Only message metadata is fetched.');
        });
    $tx = $entities->getTransactionManager();
    $tx->start();
    try {
        $records->save('Contact', ['lastName' => $name, 'emailAddress' => $sender], options: ['silent' => true]);
        $records->save('RealEstateProperty', ['name' => "Warehouse $suffix FAKE", 'eliAvailableSf' => $size,
            'addressStreet' => $street, 'addressCity' => 'Edison', 'addressState' => 'NJ', 'status' => 'Off Market'],
            options: ['silent' => true, PropertyLocation::SAVE_OPTION => true]);
        putenv('COMPOSIO_API_KEY=fake-inbox-key');
        putenv('COMPOSIO_GMAIL_AUTH_CONFIG=fake-gmail');
        putenv('COMPOSIO_OUTLOOK_AUTH_CONFIG=fake-outlook');
        $modelConfig = clone $config;
        $modelConfig->set('database', ['dbname' => 'fake_paid_mode_only']);
        $modelConfig->set('siteUrl', 'https://crm.example.invalid');
        putenv('ELI_PRIVATE_FIXTURE');
        putenv('ELI_AI_ENABLED=1');
        putenv('ELI_AI_PROVIDER=gemini');
        putenv('ELI_AI_STUB=0');
        putenv('ELI_AI_DATA_TIER=paid');
        putenv('GEMINI_API_KEY=fake-gemini-key');
        putenv('ELI_AI_HYDROGEN_INPUT_PER_MILLION=0.01');
        putenv('ELI_AI_HYDROGEN_OUTPUT_PER_MILLION=0.01');
        $ai = $factory->createWith(BusselAi::class, ['mode' => new AssistMode($modelConfig, $user)]);
        $model = $expect('POST', '/v1beta/models/gemini-4-hydrogen:generateContent',
            ['candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'email_search', 'args' => $args]]]]]],
                'usageMetadata' => ['promptTokenCount' => 17, 'candidatesTokenCount' => 9]],
            static function (stdClass $h) use ($check, $sender): void {
                $body = json_decode($h->options[CURLOPT_POSTFIELDS], true, flags: JSON_THROW_ON_ERROR);
                $check($h->options[CURLOPT_TIMEOUT] === 45 &&
                    array_column($body['tools'][0]['functionDeclarations'], 'name') === ['email_search'] &&
                    !str_contains($h->options[CURLOPT_POSTFIELDS], $sender), 'Hydrogen sees the question and extraction tool, never inbox content.');
            });
        $GLOBALS['fakeInboxCalls'] = [$model, $accounts('gmail', 'fake-gmail', ['ACTIVE']), $gmail,
            $list(['messages' => [['id' => $messageId]]]), $read];
        $answer = $ai->reply(['question' => $question]);
        $check(!$GLOBALS['fakeInboxCalls'] && $answer['model'] === AssistMode::HYDROGEN && $answer['answer']['status'] === 'reply' &&
            $answer['answer']['messages'][0]['subject'] === "Re: $street", 'A reply header and actual metadata ground a yes answer: ' .
            json_encode($answer) . ' (' . count($GLOBALS['fakeInboxCalls']) . ' pending fake calls)');
        $check($entities->getRDBRepository('EliAssistUsage')->where(['assignedUserId' => $user->getId(), 'model' => AssistMode::HYDROGEN,
            'outcome' => 'Success', 'inputTokens' => 17])->count() > 0, 'The normal capped per-call usage row is written.');
        $run = static fn (?string $input = null): array => $tool->run('email_search', $args, ['question' => $input ?? $question], false);
        $GLOBALS['fakeInboxCalls'] = [$accounts('gmail', 'fake-gmail', ['ACTIVE']), $gmail, $list(['resultSizeEstimate' => 0])];
        $none = $run();
        $check($none['status'] === 'none' && str_contains($none['message'], 'last 12 days') && !$GLOBALS['fakeInboxCalls'],
            'A complete empty scan states its time window.');
        $GLOBALS['fakeInboxCalls'] = [$accounts('gmail', 'fake-gmail', ['ACTIVE']), $gmail,
            $list(['messages' => [], 'nextPageToken' => 'FAKE-next'])];
        $check($run()['status'] === 'incomplete' && !$GLOBALS['fakeInboxCalls'], 'Partial scans never conclude there was no reply.');
        $GLOBALS['fakeInboxCalls'] = [$accounts('gmail', 'fake-gmail', ['INITIALIZING']), $accounts('outlook', 'fake-outlook', [])];
        $check($run()['status'] === 'unavailable' && !$GLOBALS['fakeInboxCalls'], 'Pending and disconnected accounts dispatch no inbox reads.');

        $outlookScopes = ['Mail.Read', 'Calendars.Read', 'offline_access'];
        putenv('COMPOSIO_OUTLOOK_AUTH_CONFIG_READ_SCOPES=' . implode(',', $outlookScopes));
        $GLOBALS['fakeInboxCalls'] = [$accounts('outlook', 'fake-outlook', ['ACTIVE']),
            $auth('outlook', 'fake-outlook', [...$outlookScopes, 'Mail.Send'], true)];
        $check($run($question . ' Search Outlook.')['status'] === 'unavailable' && !$GLOBALS['fakeInboxCalls'],
            'Tampered Outlook config fails before any read.');
        $GLOBALS['fakeInboxCalls'] = [$accounts('outlook', 'fake-outlook', ['ACTIVE']),
            $auth('outlook', 'fake-outlook', $outlookScopes, true),
            $expect('POST', '/api/v3.1/tools/execute/OUTLOOK_QUERY_EMAILS', ['successful' => true, 'data' => ['response_data' => ['value' => [[
                'from' => ['emailAddress' => ['address' => $sender]], 'subject' => "Re: $street",
                'receivedDateTime' => gmdate('Y-m-d\TH:i:s\Z', time() - 300), 'internetMessageHeaders' => $reply['payload']['headers'],
            ]]]]], static function (stdClass $h) use ($check): void {
                $args = json_decode($h->options[CURLOPT_POSTFIELDS], true, flags: JSON_THROW_ON_ERROR)['arguments'];
                $check($args['folder'] === 'inbox' && !in_array('body', $args['select'], true), 'Pinned Outlook also fetches only Inbox metadata and preview.');
            })];
        $check($run($question . ' Search Outlook.')['status'] === 'reply' && !$GLOBALS['fakeInboxCalls'], 'Exact managed pin allows the fixed Outlook read.');
        $records->save('RealEstateProperty', ['name' => "Twin size $suffix FAKE", 'eliAvailableSf' => $size, 'status' => 'Off Market'],
            options: ['silent' => true, PropertyLocation::SAVE_OPTION => true]);
        $GLOBALS['fakeInboxCalls'] = [];
        $clarify = $run();
        $check($clarify['kind'] === 'clarify' && count($clarify['records']) === 2 && !$GLOBALS['fakeInboxCalls'],
            'Same-size buildings require clarification before touching mail.');
        $records->save('Contact', ['lastName' => $name, 'emailAddress' => "other-$sender"], options: ['silent' => true]);
        $clarify = $run();
        $check($clarify['kind'] === 'clarify' && count($clarify['records']) === 2 && !$GLOBALS['fakeInboxCalls'],
            'Ambiguous contact requires clarification before touching mail.');
        try {
            $tool->run('email_search', $args, ['question' => $question], true);
            throw new LogicException('Action mode should not dispatch the inbox tool.');
        } catch (BadRequest) { $checks++; }
        try {
            $ai->status();
            throw new LogicException('The status endpoint is admin only.');
        } catch (Forbidden) { $checks++; }
        $admin = $entities->getRDBRepository('User')->where(['userName' => 'admin'])->findOne();
        $status = $factory->createWith(BusselAi::class, ['user' => $admin, 'mode' => new AssistMode($modelConfig, $admin)])->status();
        $check($status['routes'] === [
            'lookup' => ['model' => AssistMode::LITE, 'timeout' => AssistMode::timeout(AssistMode::LITE)],
            'review' => ['model' => AssistMode::HYDROGEN, 'timeout' => 45],
        ] && $status['timeout'] === 45 && $status['retries'] === 0, 'The status card reports both routes and the 45-second review timeout.');
        $check($status['usage']['monthly']['spendCap'] <= 2, 'The monthly cap remains at or below $2.');
    } finally {
        putenv('ELI_PRIVATE_FIXTURE=1');
        $tx->rollback();
    }
    $pdo = $entities->getPDO();
    $check(!$entities->getRDBRepository('Contact')->where(['lastName' => $name])->count(), 'Synthetic fixtures rolled back.');
    $check((int) $pdo->query('SELECT COUNT(*) FROM email')->fetchColumn() === 0 &&
        (int) $pdo->query("SELECT COUNT(*) FROM eli_approval_draft WHERE status = 'Sent'")->fetchColumn() === 0,
        'Zero native Email rows and Sent drafts.');
    echo "PASS: $checks synthetic Assist inbox checks.\n";
}
