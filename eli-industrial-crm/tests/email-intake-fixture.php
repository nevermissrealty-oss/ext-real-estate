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
    use Espo\Core\Api\RequestNull;
    use Espo\Core\Exceptions\BadRequest;
    use Espo\Core\Exceptions\Conflict;
    use Espo\Core\Exceptions\Forbidden;
    use Espo\Core\InjectableFactory;
    use Espo\Modules\EliIndustrialCRM\Api\Workspace;
    use Espo\Modules\EliIndustrialCRM\Jobs\EliEmailIntake;
    use Espo\Modules\EliIndustrialCRM\Jobs\EliEmailIntakeExpire;
    use Espo\Modules\EliIndustrialCRM\Tools\AssistMode;
    use Espo\Modules\EliIndustrialCRM\Tools\AssistUsage;
    use Espo\Modules\EliIndustrialCRM\Tools\GeminiProvider;
    use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeExtraction;
    use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeAllowlist;
    use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeFetch;
    use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeParse;
    use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeStore;
    use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeTray;
    use Espo\Modules\EliIndustrialCRM\Tools\PropertyLocation;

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
    $app->getInjectableFactory()->create(EmailIntakeAllowlist::class)->migrate();
    $entities = $container->get('entityManager');
    $user = $entities->getNewEntity('User');
    $run = bin2hex(random_bytes(6));
    $user->set(['id' => 'fake' . $run, 'type' => 'regular']);
    $owner = hash_hmac('sha256', 'eli-composio:' . $user->getId(), 'fake-intake-key');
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
    ], ['silent' => true, PropertyLocation::SAVE_OPTION => true]);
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
    $GLOBALS['intakeWire'] = [];
    $factory->create(EliEmailIntake::class)->run();
    $check(!$GLOBALS['intakeWire'], 'Scheduled inbox polling stays off on the synthetic installation.');
    putenv('ELI_AI_HYDROGEN_INPUT_PER_MILLION');
    putenv('ELI_AI_HYDROGEN_OUTPUT_PER_MILLION');
    $denial = null;
    $check((new AssistUsage($entities, $user, $config))->reserve('gemini', AssistMode::HYDROGEN, $denial) === null &&
        str_contains($denial ?? '', 'pricing is not configured'), 'Unpriced Hydrogen calls are denied before dispatch.');

    $eli = $entities->getRDBRepository('User')->where(['userName' => 'eli.fixture'])->findOne();
    if (!$eli || !$eli->get('defaultTeamId')) throw new RuntimeException('The fixture needs the synthetic Eli approver and team.');
    $review = new Application();
    $review->getContainer()->set('user', $eli);
    $review->getContainer()->get('config')->set('eliApproverId', $eli->getId());
    $reviewFactory = $review->getInjectableFactory();
    $workspace = $reviewFactory->create(Workspace::class);
    $request = static function (Workspace $action, string $op, array $data = [], bool $post = false): array {
        $response = $action->process(new class($op, $data, $post) extends RequestNull {
            public function __construct(private string $op, private array $data, private bool $post) {}
            public function getRouteParam(string $name): ?string { return $name === 'operation' ? $this->op : null; }
            public function getQueryParam(string $name): ?string { return $this->post ? null : ($this->data[$name] ?? null); }
            public function getMethod(): string { return $this->post ? 'POST' : 'GET'; }
            public function getParsedBody(): stdClass { return (object) $this->data; }
        });
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    };
    $expectError = static function (string $type, callable $runAction, string $label) use ($check): void {
        try {
            $runAction();
            $check(false, $label);
        } catch (Throwable $error) {
            if (!$error instanceof $type) throw $error;
            $check(true, $label);
        }
    };
    $current = gmdate('Y-m-d H:i:s');
    $home = static fn (): int => $request($workspace, 'intake-count')['pending'];
    $startCount = $home();
    $bill = $store->capture('fake-golden', ['id' => "bill-$run", 'sender' => 'costar-search@example.invalid',
        'subject' => 'FAKE Bill Bloom saved search', 'body' => $plain, 'attachments' => []], $current);
    $check($store->stage($bill, $items, $current) === 3 && $home() === $startCount + 3, 'Bill Bloom stages three; Home counts all three.');
    $rows = $tray->where(['sourceId' => $bill->getId()])->find();
    $byListing = [];
    foreach ($rows as $row) $byListing[$row->get('fields')->listingId] = $row->getId();
    $stageA = $byListing[$duplicateId];
    $stageB = $byListing['FAKE-102'];
    $stageC = $byListing['FAKE-103'];
    $decide = static fn (string $id, string $action, int $revision, array $extra = []): array =>
        $request($workspace, 'intake-update', compact('id', 'action', 'revision') + $extra, true);
    $ai = $entities->getNewEntity('User')->set(['id' => 'fake-ai', 'userName' => 'ai.fixture', 'type' => 'regular']);
    $aiTray = $reviewFactory->createWith(EmailIntakeTray::class, ['user' => $ai]);
    $aiWorkspace = $reviewFactory->createWith(Workspace::class, ['user' => $ai, 'intake' => $aiTray]);
    $check($aiTray->count() === null, 'Ai cannot see the pending count.');
    foreach (['intake-count', 'intake-tray', 'intake-source', 'intake-update'] as $route) {
        $expectError(Forbidden::class, fn () => $request($aiWorkspace, $route, ['id' => $stageA, 'action' => 'approve',
            'revision' => 0], $route === 'intake-update'), "Ai denied on $route.");
    }
    putenv('ELI_IMPORT_ADMIN_USERNAME=joseph.fixture');
    $joseph = $entities->getNewEntity('User')->set(['userName' => 'joseph.fixture', 'type' => 'admin']);
    $josephTray = $reviewFactory->createWith(EmailIntakeTray::class, ['user' => $joseph]);
    $josephWorkspace = $reviewFactory->createWith(Workspace::class, ['user' => $joseph, 'intake' => $josephTray]);
    $check($request($josephWorkspace, 'intake-count')['pending'] === $startCount + 3,
        'The designated administrator can review intake.');

    $newFields = ['address' => "10 Synthetic $run Way", 'city' => 'Edison', 'state' => 'NJ',
        'postalCode' => '08817', 'listingId' => "FAKE-NEW-$run", 'sf' => '37,000 SF'];
    $baseline = [$propertyRepo->count(), $entities->getRDBRepository('Contact')->count(), $entities->getRDBRepository('Task')->count()];
    $decide($stageA, 'edit', 0, ['fields' => $newFields]);
    $expectError(Conflict::class, fn () => $decide($stageA, 'approve', 0, ['offering' => 'Lease']), 'Stale approval rejected.');
    $expectError(BadRequest::class, fn () => $decide($stageA, 'approve', 1, ['offering' => 'Lease', 'contactConfirmed' => true,
        'newContact' => ['lastName' => 'FAKE Bad', 'email' => 'bad']]), 'Invalid contact rolls back a new Property.');
    $check($propertyRepo->count() === $baseline[0] && $home() === $startCount + 3, 'Rollback preserves the pending item and Property count.');
    $result = $decide($stageA, 'approve', 1, ['offering' => 'Lease', 'rentConfirmed' => true, 'contactConfirmed' => true,
        'newContact' => ['firstName' => 'FAKE', 'lastName' => "Broker $run", 'email' => "$run@example.invalid", 'role' => 'Broker']]);
    $approved = $entities->getEntityById('RealEstateProperty', $result['approvedPropertyId']);
    $task = $entities->getEntityById('Task', $result['propertyTaskId']);
    $check($propertyRepo->count() === $baseline[0] + 1 && $approved->get('eliIntakeListingId') === $newFields['listingId'] &&
        (int) $approved->get('eliAvailableSf') === 37000 && (float) $approved->get('eliAskingRent') === 14.0,
        'Approval creates one Property using edited specs and verified rent.');
    $check($task->get('assignedUserId') === $eli->getId() && $task->get('parentId') === $approved->getId() &&
        str_starts_with($task->get('name'), 'Confirm rent/availability') && $result['shortlistTaskId'] === null,
        'Approval assigns the Property follow-up to Eli without a shortlist task.');
    $check($propertyRepo->getRelation($approved, 'contacts')->where(['id' => $result['approvedContactId']])->count() === 1,
        'Verified Contact is created and linked.');
    $check($decide($stageA, 'approve', 1) === $result && $home() === $startCount + 2, 'Double approval returns the same result.');
    $decide($stageB, 'edit', 0, ['fields' => $newFields]);
    $requirement = $entities->createEntity('RealEstateRequest', ['name' => "FAKE Requirement $run", 'eliTransaction' => 'Lease',
        'assignedUserId' => $eli->getId(), 'teamsIds' => [$eli->get('defaultTeamId')]]);
    $linked = $decide($stageB, 'approve', 1, ['requirementId' => $requirement->getId(),
        'contactId' => $result['approvedContactId'], 'contactConfirmed' => true]);
    $shortlist = $entities->getEntityById('Task', $linked['shortlistTaskId']);
    $check($linked['approvedPropertyId'] === $approved->getId() && $linked['propertyTaskId'] === $task->getId() &&
        $linked['approvedContactId'] === $result['approvedContactId'], 'Duplicate links to existing Property, Contact and task.');
    $check($shortlist->get('parentId') === $requirement->getId() && $shortlist->get('assignedUserId') === $eli->getId() &&
        str_starts_with($shortlist->get('name'), 'Send shortlist'), 'Explicit requirement link creates Eli’s shortlist task.');
    $check($decide($stageC, 'reject', 0)['status'] === 'Rejected' && $home() === $startCount, 'Rejection returns Home to its original count.');
    $expectError(Conflict::class, fn () => $decide($stageC, 'approve', 1), 'Rejected items cannot be approved.');
    $expectError(Conflict::class, fn () => $decide($sparse->getId(), 'approve', 0), 'Expired items cannot be approved.');
    $check([$propertyRepo->count(), $entities->getRDBRepository('Contact')->count(), $entities->getRDBRepository('Task')->count()] ===
        [$baseline[0] + 1, $baseline[1] + 1, $baseline[2] + 2], 'Rejection, expiration and replays create no extra CRM records.');

    $manualAddress = "40 Synthetic $run Avenue";
    $oldProperty = $entities->createEntity('RealEstateProperty', ['name' => "FAKE Property $run", 'type' => 'Warehouse',
        'status' => 'Available', 'eliOffering' => 'Lease', 'addressStreet' => $manualAddress, 'addressCity' => 'Edison',
        'addressState' => 'NJ', 'assignedUserId' => $eli->getId(), 'teamsIds' => [$eli->get('defaultTeamId')]],
        ['silent' => true, PropertyLocation::SAVE_OPTION => true]);
    $manualMessage = $store->capture('fake-golden', ['id' => "manual-$run", 'sender' => 'costar-search@example.invalid',
        'subject' => 'FAKE Existing Property', 'body' => $manualAddress, 'attachments' => []], $current);
    $manualFields = (object) (['address' => strtolower($manualAddress) . '.', 'state' => 'nj',
        'listingId' => "FAKE-MANUAL-$run"] + $newFields);
    $store->stage($manualMessage, [['fields' => $manualFields, 'confidence' => 'Review', 'ambiguities' => []]], $current);
    $manualItem = $tray->where(['sourceId' => $manualMessage->getId()])->findOne();
    $check($manualItem->get('dedupeState') === 'AddressReview', 'Address-only duplicate is flagged at staging.');
    $expectError(Conflict::class, fn () => $decide($manualItem->getId(), 'approve', 0, ['offering' => 'Lease']),
        'Address-only duplicate cannot create a twin.');
    $manual = $decide($manualItem->getId(), 'approve', 0, ['propertyId' => $oldProperty->getId()]);
    $check($manual['approvedPropertyId'] === $oldProperty->getId() &&
        $entities->getEntityById('RealEstateProperty', $oldProperty->getId())->get('eliIntakeListingId') === $manualFields->listingId,
        'Explicit linking writes the listing ID on an existing Property.');
    $copyMessage = $store->capture('fake-golden', ['id' => "copy-$run", 'sender' => 'costar-search@example.invalid',
        'subject' => 'FAKE Duplicate Property', 'body' => $manualAddress, 'attachments' => []], $current);
    $copyFields = clone $manualFields;
    $copyFields->listingId = "FAKE-COPY-$run";
    $store->stage($copyMessage, [['fields' => $copyFields, 'confidence' => 'Review', 'ambiguities' => []]], $current);
    $copyItem = $tray->where(['sourceId' => $copyMessage->getId()])->findOne();
    $copy = $decide($copyItem->getId(), 'approve', 0,
        ['offering' => 'Lease', 'confirmDuplicates' => ['RealEstateProperty' => true]]);
    $check($copy['approvedPropertyId'] !== $oldProperty->getId() &&
        $entities->getEntityById('RealEstateProperty', $oldProperty->getId())->get('eliIntakeListingId') === $manualFields->listingId,
        'Create anyway adds another property without changing the original.');

    $plainListing = 'FAKE overflow evidence: 75 Synthetic Way, Edison NJ; listing FAKE-75.';
    $large = $makeMail('oversized', 'costar-search@example.invalid', str_repeat('X', 20001));
    $malformed = $makeMail('malformed', 'costar-search@example.invalid', '');
    $malformed['body']['content'] = ['invalid body'];
    $pageReply = static function (array $rows, ?string $next, ?string $expectedToken) use ($fake, $check): Closure {
        return $fake('POST', 'tools/execute/OUTLOOK_QUERY_EMAILS',
            ['successful' => true, 'data' => ['response_data' => ['value' => $rows, 'next_page_token' => $next]]],
            static fn (array $body) => $check(($body['arguments']['page_token'] ?? null) === $expectedToken,
                'The inbox scan uses the expected continuation.'));
    };
    $GLOBALS['intakeWire'] = [$accounts('ACTIVE'), $scopes];
    for ($page = 0; $page < 10; $page++) {
        $pageRows = $page === 0 ? [$malformed, $large] : [];
        for ($index = count($pageRows); $index < 25; $index++) {
            $pageRows[] = $makeMail("overflow-$page-$index", 'costar-search@example.invalid', $plainListing);
        }
        $GLOBALS['intakeWire'][] = $pageReply($pageRows, "cursor-" . ($page + 1), $page ? "cursor-$page" : null);
    }
    $check($fetch->poll($user, $current) === 249 && !$GLOBALS['intakeWire'],
        'The first 250 provider rows return partial progress instead of aborting the poll.');
    $inboxKey = 'outlook:' . $owner;
    $largeCopy = $store->find($inboxKey, $large['internetMessageId']);
    $check($largeCopy->get('parseSkipReason') === 'Clean body exceeds 20,000 bytes' && $largeCopy->get('parsedAt') === $current &&
        !$store->find($inboxKey, $malformed['internetMessageId']), 'Malformed message is skipped and oversized body has a terminal reason.');

    // Only this parser instance gets synthetic paid-mode config; the already-open ORM stays on the disposable database.
    // The fixture overrides the provider's entire cURL interface above.
    $parseConfig = clone $config;
    $parseConfig->set('database', ['dbname' => 'synthetic_mode_only']);
    $parseConfig->set('siteUrl', 'https://fixture.example.invalid');
    putenv('ELI_PRIVATE_FIXTURE');
    putenv('ELI_AI_STUB=0');
    putenv('ELI_AI_ENABLED=1');
    putenv('ELI_AI_PROVIDER=gemini');
    putenv('ELI_AI_DATA_TIER=paid');
    putenv('ELI_AI_HYDROGEN_INPUT_PER_MILLION=0.01');
    putenv('ELI_AI_HYDROGEN_OUTPUT_PER_MILLION=0.01');
    $parse = $factory->createWith(EmailIntakeParse::class, ['config' => $parseConfig, 'provider' => new GeminiProvider()]);
    $parseReply = static function (stdClass $handle) use ($plainListing, $check): array {
        $check(str_ends_with($handle->url, ':generateContent') && str_contains($handle->options[CURLOPT_POSTFIELDS], $plainListing) &&
            !str_contains($handle->options[CURLOPT_POSTFIELDS], str_repeat('X', 100)), 'Only valid, bounded evidence reaches the fake parser.');
        return ['candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'extract_listings',
            'args' => ['listings' => [['evidence' => $plainListing, 'address' => '75 Synthetic Way', 'city' => 'Edison',
                'state' => 'NJ', 'listingId' => 'FAKE-75']]]]]]]]], 'usageMetadata' => ['promptTokenCount' => 100]];
    };
    $GLOBALS['intakeWire'] = array_fill(0, 3, $parseReply);
    $parse->run($user, $current);
    $check(!$GLOBALS['intakeWire'] && $tray->where(['sourceMessageId*' => "%overflow-%-$run%"])->count() === 3,
        'Partial fetch still allows the bounded parser to stage valid mail.');
    $last = $makeMail('overflow-last', 'costar-search@example.invalid', $plainListing);
    $GLOBALS['intakeWire'] = [$accounts('ACTIVE'), $scopes, $pageReply([$last, $large], null, 'cursor-10')];
    $later = gmdate('Y-m-d H:i:s', strtotime($current . ' UTC') + 7200);
    $check($fetch->poll($user, $later) === 1 && !$GLOBALS['intakeWire'] && $store->find($inboxKey, $last['internetMessageId']),
        'The next run resumes beyond 250 rows and does not recopy the oversized message.');
    $GLOBALS['intakeWire'] = array_fill(0, 3, $parseReply);
    $parse->run($user, $later);
    $check(!$GLOBALS['intakeWire'] && $store->find($inboxKey, $large['internetMessageId'])->get('parsedAt') === $current &&
        $tray->where(['sourceId' => $largeCopy->getId()])->count() === 0, 'Oversized mail never retries or produces a candidate.');
    putenv('ELI_PRIVATE_FIXTURE=1');

    $check((int) $entities->getPDO()->query('SELECT COUNT(*) FROM email')->fetchColumn() === 0 &&
        (int) $entities->getPDO()->query("SELECT COUNT(*) FROM eli_approval_draft WHERE status = 'Sent'")->fetchColumn() === 0,
        'No native Email rows or Sent drafts.');
    echo "PASS: $checks synthetic email intake checks.\n";
}
