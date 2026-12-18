<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools {
    // Replace cURL for the entire provider namespace in this process; no network fallback exists.
    function curl_init(string $url): \stdClass { return (object) ['url' => $url]; }
    function curl_setopt_array(\stdClass $handle, array $options): bool { $handle->options = $options; return true; }
    function curl_setopt(\stdClass $handle, int $option, mixed $value): bool { $handle->options[$option] = $value; return true; }
    function curl_getinfo(\stdClass $handle, int $option): int { return 200; }
    function curl_exec(\stdClass $handle): string
    {
        $handler = array_shift($GLOBALS['intakeWire']);
        if (!$handler) throw new \LogicException('Unexpected provider call.');
        return json_encode($handler($handle), JSON_THROW_ON_ERROR);
    }
}

namespace {
    use Espo\Core\Application;
    use Espo\Core\InjectableFactory;
    use Espo\Modules\EliIndustrialCRM\Jobs\EliEmailIntake;
    use Espo\Modules\EliIndustrialCRM\Jobs\EliEmailIntakeExpire;
    use Espo\Modules\EliIndustrialCRM\Tools\AssistMode;
    use Espo\Modules\EliIndustrialCRM\Tools\AssistUsage;
    use Espo\Modules\EliIndustrialCRM\Tools\GeminiProvider;
    use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeExtraction;
    use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeFetch;
    use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeStore;

    if ($argc !== 2 || getenv('ELI_PRIVATE_FIXTURE') !== '1') throw new RuntimeException('Use a disposable fixture.');
    chdir($argv[1]);
    require 'bootstrap.php';
    $app = new Application();
    $app->setupSystemUser();
    $container = $app->getContainer();
    $config = $container->get('config');
    if (!preg_match('/^eli_fixture(?:_[a-z0-9]+)?$/D', (string) $config->get('database.dbname'))) {
        throw new RuntimeException('Wrong fixture database.');
    }
    $config->set('cryptKey', 'fake-intake-key');
    putenv('COMPOSIO_API_KEY=fake-intake-provider-key');
    putenv('COMPOSIO_OUTLOOK_AUTH_CONFIG=fake-outlook');
    putenv('ELI_INTAKE_COSTAR_SENDERS=costar-search@example.invalid');
    $entities = $container->get('entityManager');
    $user = $entities->getNewEntity('User');
    $user->set(['id' => 'fake-intake-user', 'type' => 'regular']);
    $owner = hash_hmac('sha256', 'eli-composio:' . $user->getId(), 'fake-intake-key');
    $run = bin2hex(random_bytes(6));
    $now = '2026-12-18 13:00:00';
    $fetch = $container->getByClass(InjectableFactory::class)->create(EmailIntakeFetch::class);
    $store = $container->getByClass(InjectableFactory::class)->create(EmailIntakeStore::class);
    $checks = 0;
    $check = static function (bool $condition, string $message) use (&$checks): void {
        if (!$condition) throw new LogicException($message);
        $checks++;
    };
    $fake = static function (string $method, string $path, array $response, ?callable $body = null): Closure {
        return static function (stdClass $handle) use ($method, $path, $response, $body): array {
            if ($handle->options[CURLOPT_CUSTOMREQUEST] !== $method ||
                parse_url($handle->url, PHP_URL_PATH) !== '/api/v3.1/' . $path) {
                throw new LogicException("Expected only $method $path.");
            }
            if ($body) $body(json_decode($handle->options[CURLOPT_POSTFIELDS], true, flags: JSON_THROW_ON_ERROR));
            return $response;
        };
    };
    $accounts = static fn (?string $status) => $fake('GET', 'connected_accounts', ['items' => $status ? [[
        'id' => 'fake-account', 'status' => $status, 'user_id' => $owner,
        'auth_config' => ['id' => 'fake-outlook'], 'toolkit' => ['slug' => 'outlook'],
    ]] : []]);
    $scopes = $fake('GET', 'auth_configs/fake-outlook', [
        'id' => 'fake-outlook', 'type' => 'custom', 'is_composio_managed' => false,
        'auth_scheme' => 'OAUTH2', 'status' => 'ENABLED', 'toolkit' => ['slug' => 'outlook'],
        'credentials' => ['scopes' => ['Mail.Read', 'Calendars.Read']],
    ]);
    $makeMail = static fn (string $kind, string $sender, string $body, bool $attachments = false) => [
        'id' => "fake-$kind-$run", 'internetMessageId' => "<fake-$kind-$run@example.invalid>",
        'from' => ['emailAddress' => ['address' => $sender]], 'subject' => 'FAKE Bill Bloom saved search',
        'body' => ['content' => $body], 'hasAttachments' => $attachments,
    ];
    $duplicateId = 'FAKE-101-' . $run;
    $first = 'FAKE first: 10 Synthetic Way, Edison NJ 08817. ID ' . $duplicateId .
        '. 25,000 SF. 4 docks. 28 ft clear. $14/SF/year NNN. Broker: FAKE Jamie.';
    $second = 'FAKE second: 20 Synthetic Way, Edison NJ 08817. ID FAKE-102. 32,000 SF. 0 docks.';
    $third = 'FAKE third: ID FAKE-103. Call for details.';
    $mail = $makeMail('costar', 'costar-search@example.invalid',
        "<p>$first</p><p>$second</p><p>$third</p><a href=\"https://tracking.example.invalid/key\">Details</a>", true);
    $ignored = $makeMail('zillow', 'zillow-search@example.invalid', 'FAKE Zillow listing');
    $inbox = $fake('POST', 'tools/execute/OUTLOOK_QUERY_EMAILS',
        ['successful' => true, 'data' => ['response_data' => ['value' => [$mail, $ignored]]]],
        static function (array $body) use ($check): void {
            $check(($body['arguments']['folder'] ?? '') === 'inbox' &&
                str_contains($body['arguments']['filter'] ?? '', 'costar-search@example.invalid'), 'Inbox/filter contract.');
        });
    $attachments = $fake('POST', 'tools/execute/OUTLOOK_LIST_OUTLOOK_ATTACHMENTS',
        ['successful' => true, 'data' => ['response_data' => ['value' => [['name' => 'FAKE.pdf', 'contentBytes' => 'omit']]]]],
        static function (array $body) use ($check): void {
            $check(($body['arguments']['response_detail'] ?? '') === 'minimal', 'Attachment request must be metadata-only.');
        });

    foreach ([null, 'INITIATED'] as $status) {
        $GLOBALS['intakeWire'] = [$accounts($status)];
        $check($fetch->poll($user, $now) === null && !$GLOBALS['intakeWire'], 'Disconnected and pending accounts must not read mail.');
    }
    $GLOBALS['intakeWire'] = [$accounts('ACTIVE'), $scopes, $inbox, $attachments];
    $check($fetch->poll($user, $now) === 1 && !$GLOBALS['intakeWire'], 'One allowlisted message copied.');
    $message = $store->find('outlook:' . $owner, $mail['internetMessageId']);
    $check($message && $message->get('body') === $mail['body']['content'], 'Raw body preserved.');
    $check($message->get('attachments')[0]->name === 'FAKE.pdf' &&
        !isset($message->get('attachments')[0]->contentBytes), 'Only attachment metadata stored.');
    $check(!$store->find('outlook:' . $owner, $ignored['internetMessageId']), 'Zillow ignored before storage.');
    $GLOBALS['intakeWire'] = [$accounts('ACTIVE'), $scopes, $inbox];
    $check($fetch->poll($user, $now) === 0 && !$GLOBALS['intakeWire'], 'Refetch makes no second copy or attachment call.');

    [$subject, $plain] = EmailIntakeExtraction::prepare($message->get('subject'), $message->get('body'));
    putenv('GEMINI_API_KEY=fake-intake-ai-key');
    $GLOBALS['intakeWire'] = [static function (stdClass $handle) use ($check, $first, $second, $third, $duplicateId): array {
        $request = json_decode($handle->options[CURLOPT_POSTFIELDS], true, flags: JSON_THROW_ON_ERROR);
        $check(str_ends_with($handle->url, 'gemini-4-hydrogen:generateContent') &&
            $handle->options[CURLOPT_TIMEOUT] === 45, 'Hydrogen with the existing hard timeout.');
        $check($request['generationConfig']['thinkingConfig']['thinkingLevel'] === 'MEDIUM' &&
            $request['tools'][0]['functionDeclarations'][0]['name'] === 'extract_listings', 'Native extraction tool and medium thinking.');
        $check(!str_contains($handle->options[CURLOPT_POSTFIELDS], 'tracking.example.invalid'), 'Tracking URLs never reach the parser.');
        return ['candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'extract_listings',
            'args' => ['listings' => [
                ['evidence' => $first, 'address' => '10 Synthetic Way', 'city' => 'Edison', 'state' => 'NJ',
                    'postalCode' => '08817', 'listingId' => $duplicateId, 'sf' => '25,000 SF', 'docks' => '4 docks',
                    'ceiling' => '28 ft clear', 'rent' => '$14/SF/year NNN', 'brokerContact' => 'FAKE Jamie'],
                ['evidence' => $second, 'address' => '20 Synthetic Way', 'listingId' => 'FAKE-102', 'sf' => '32,000 SF', 'docks' => '0'],
                ['evidence' => $third, 'listingId' => 'FAKE-103', 'address' => 'invented address', 'sf' => '50,000 SF'],
            ]]]]]]]], 'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 50, 'thoughtsTokenCount' => 80]];
    }];
    $result = (new GeminiProvider())->choose(AssistMode::HYDROGEN, EmailIntakeExtraction::PROMPT,
        json_encode(compact('subject') + ['body' => $plain], JSON_THROW_ON_ERROR), EmailIntakeExtraction::tools());
    $items = EmailIntakeExtraction::validate($result, $plain);
    $check(count($items) === 3 && $result['output'] === 130 && !$GLOBALS['intakeWire'], 'Three candidates and thinking counted.');
    $check($items[1]['fields']->docks === '0', 'Explicit zero is preserved.');
    $check($items[2]['fields']->address === null && $items[2]['fields']->sf === null &&
        in_array('sf unverified', $items[2]['ambiguities'], true), 'Unsupported fields remain null with ambiguity.');

    $propertyRepo = $entities->getRDBRepository('RealEstateProperty');
    $existing = $entities->createEntity('RealEstateProperty', [
        'name' => "FAKE dedupe fixture $run", 'type' => 'Warehouse', 'status' => 'Available', 'eliOffering' => 'Lease',
        'eliIntakeListingId' => $duplicateId, 'addressStreet' => '10 synthetic WAY.', 'addressCity' => 'edison',
        'addressState' => 'NJ', 'addressPostalCode' => '08817-0000',
    ]);
    $before = $propertyRepo->count();
    $check($store->stage($message, $items, $now) === 3, 'One saved search stages three items.');
    $tray = $entities->getRDBRepository('EliIntakeItem');
    $staged = $tray->where(['sourceId' => $message->getId(), 'status' => 'Pending'])->find();
    $check(count($staged) === 3 && $propertyRepo->count() === $before, 'Staging creates no Property records.');
    $match = $tray->where(['sourceId' => $message->getId(), 'dedupeState' => 'Match'])->findOne();
    $check($match && $match->get('matchedPropertyId') === $existing->getId(), 'Normalized address plus listing ID links existing property.');
    $check($tray->where(['sourceId' => $message->getId(), 'dedupeState' => 'Incomplete'])->count() === 2,
        'Incomplete candidates are staged without guessed links.');
    $sparse = $tray->where(['sourceId' => $message->getId(), 'confidence' => 'Low'])->findOne();
    $check($sparse && $sparse->get('fields')->address === null && $sparse->get('fields')->sf === null &&
        in_array('address unverified', $sparse->get('ambiguities'), true), 'Ambiguous evidence persists as null.');
    $check($store->stage($message, $items, $now) === 0 && $tray->where(['sourceId' => $message->getId()])->count() === 3,
        'A repeated parse does not add tray items.');
    $firstExpiry = '2027-01-01 13:00:00';
    $store->expire('2027-01-01 12:59:59');
    $check($tray->where(['sourceId' => $message->getId(), 'status' => 'Pending', 'expiresAt' => $firstExpiry])->count() === 3,
        'Pending items retain exactly fourteen days.');
    $store->expire($firstExpiry);
    $check($tray->where(['sourceId' => $message->getId(), 'status' => 'Expired'])->count() === 3,
        'The expiry sweep transitions stale pending items.');
    $check($store->expire($firstExpiry) === 0, 'Repeating the same expiry sweep is safe.');

    $sparse->set(['status' => 'Pending', 'expiresAt' => '2000-01-01 00:00:00']);
    $entities->saveEntity($sparse);
    $factory = $container->getByClass(InjectableFactory::class);
    $factory->create(EliEmailIntakeExpire::class)->run();
    $check($entities->getEntityById('EliIntakeItem', $sparse->getId())->get('status') === 'Expired',
        'Scheduled expiry uses the real UTC clock and store.');
    putenv('ELI_EMAIL_INTAKE_ENABLED=1');
    $GLOBALS['intakeWire'] = [];
    $factory->create(EliEmailIntake::class)->run();
    $check(!$GLOBALS['intakeWire'], 'Scheduled inbox polling is blocked on a synthetic installation.');
    putenv('ELI_AI_HYDROGEN_INPUT_PER_MILLION');
    putenv('ELI_AI_HYDROGEN_OUTPUT_PER_MILLION');
    $denial = null;
    $check((new AssistUsage($entities, $user))->reserve('gemini', AssistMode::HYDROGEN, $denial) === null &&
        str_contains($denial ?? '', 'pricing is not configured'), 'Unpriced Hydrogen calls are denied before dispatch.');
    $check((int) $entities->getPDO()->query('SELECT COUNT(*) FROM email')->fetchColumn() === 0 &&
        (int) $entities->getPDO()->query("SELECT COUNT(*) FROM eli_approval_draft WHERE status = 'Sent'")->fetchColumn() === 0,
        'No native Email rows or Sent drafts.');
    echo "PASS: $checks synthetic email intake checks.\n";
}
