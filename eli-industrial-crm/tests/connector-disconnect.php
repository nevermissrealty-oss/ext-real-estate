<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools {
    // Intercept every cURL call in ComposioClient. An unexpected request fails without network access.
    function curl_init(string $url): \stdClass
    {
        return (object) ['url' => $url, 'options' => [], 'status' => 0];
    }

    function curl_setopt_array(\stdClass $handle, array $options): bool
    {
        $handle->options = $options;
        return true;
    }

    function curl_setopt(\stdClass $handle, int $option, mixed $value): bool
    {
        $handle->options[$option] = $value;
        return true;
    }

    function curl_exec(\stdClass $handle): string
    {
        $request = array_shift($GLOBALS['fakeComposioRequests']);
        $method = $handle->options[CURLOPT_CUSTOMREQUEST];
        $path = parse_url($handle->url, PHP_URL_PATH);
        if (!$request || [$method, $path] !== array_slice($request, 0, 2)) {
            throw new \LogicException("Unexpected fake provider request: $method $path");
        }
        $handle->status = $request[2];
        return $request[3] === null ? '' : json_encode($request[3], JSON_THROW_ON_ERROR);
    }

    function curl_getinfo(\stdClass $handle, int $option): int
    {
        return $handle->status;
    }
}

namespace {
    use Espo\Core\Api\RequestNull;
    use Espo\Core\Application;
    use Espo\Core\InjectableFactory;
    use Espo\Core\Utils\Config;
    use Espo\Entities\User;
    use Espo\Modules\EliIndustrialCRM\Api\Connectors;

    if ($argc !== 2 || getenv('ELI_PRIVATE_FIXTURE') !== '1') {
        throw new RuntimeException('Use an explicitly designated disposable fixture.');
    }
    chdir($argv[1]);
    require 'bootstrap.php';
    $app = new Application();
    $container = $app->getContainer();
    $config = $container->getByClass(Config::class);
    if (!preg_match('/^eli_fixture(?:_[a-z0-9]+)?$/D', (string) $config->get('database.dbname'))) {
        throw new RuntimeException('Expected a synthetic fixture database.');
    }

    $app->setupSystemUser();
    $config->set('siteUrl', 'https://crm.example.invalid');
    $config->set('cryptKey', 'fake-connector-regression-key');
    putenv('COMPOSIO_API_KEY=fake-provider-key');
    putenv('COMPOSIO_OUTLOOK_AUTH_CONFIG=fake-config');
    $user = $container->get('entityManager')->getNewEntity(User::ENTITY_TYPE);
    $user->set(['id' => 'fake-owner', 'type' => 'regular']);
    $action = $container->getByClass(InjectableFactory::class)->createWith(Connectors::class, ['user' => $user]);
    $owner = hash_hmac('sha256', 'eli-composio:fake-owner', 'fake-connector-regression-key');
    $base = '/api/v3.1';
    $accounts = static fn (?string $status, string $toolkit = 'outlook') =>
        ['GET', "$base/connected_accounts", 200, ['items' => $status === null ? [] : [[
        'id' => 'fake-account', 'status' => $status, 'user_id' => $owner,
        'auth_config' => ['id' => 'fake-config'], 'toolkit' => ['slug' => $toolkit],
    ]]]];
    $authConfig = static fn (array|string|null $scopes, string $toolkit = 'outlook', bool $managed = true) =>
        ['GET', "$base/auth_configs/fake-config", 200, [
        'id' => 'fake-config', 'type' => $managed ? 'default' : 'custom', 'is_composio_managed' => $managed,
        'auth_scheme' => 'OAUTH2', 'status' => 'ENABLED', 'toolkit' => ['slug' => $toolkit],
        'credentials' => ['scopes' => $scopes],
    ]];
    $checks = 0;
    $check = static function (
        string $operation, array $requests, array $expected, string $toolkit = 'outlook',
    ) use ($action, &$checks): void {
        $GLOBALS['fakeComposioRequests'] = $requests;
        $response = $action->process(new class($operation, $toolkit) extends RequestNull {
            public function __construct(private string $operation, private string $toolkit) {}
            public function getMethod(): string { return 'POST'; }
            public function getParsedBody(): stdClass
            {
                return (object) ['connector' => $this->toolkit, 'operation' => $this->operation, 'kind' => 'linkedin-profile'];
            }
        });
        $actual = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        if ($actual !== $expected || $GLOBALS['fakeComposioRequests']) {
            throw new LogicException("$operation did not produce the expected provider requests and response: " . json_encode($actual));
        }
        $checks++;
    };

    $check('connect', [$accounts('INITIATED')], [
        'message' => 'A connection already exists or is awaiting authorization. Refresh or disconnect it first.',
    ]);
    $check('disconnect', [$accounts('INITIATED'), ['DELETE', "$base/connected_accounts/fake-account", 200, []]],
        ['message' => 'Disconnected.']);
    $check('disconnect', [$accounts('INITIALIZING'), ['DELETE', "$base/connected_accounts/fake-account", 204, null]],
        ['message' => 'Disconnected.']);
    $check('disconnect', [$accounts('ACTIVE'), ['POST', "$base/connected_accounts/fake-account/revoke", 200, []]],
        ['message' => 'Disconnected.']);
    $error = 'Connection fake-account cannot be deleted while the provider is busy.';
    $check('disconnect', [$accounts('INITIATED'), ['DELETE', "$base/connected_accounts/fake-account", 409,
        ['error' => ['message' => $error], 'credentials' => ['secret' => 'fixture-secret']]]], ['message' => $error]);
    $google = 'https://www.googleapis.com/auth/';
    $linked = ['authorizationUrl' => 'https://connect.composio.dev/fake'];
    $link = ['POST', "$base/connected_accounts/link", 200, ['redirect_url' => $linked['authorizationUrl']]];
    $denied = ['message' => 'A verified read-only authorization configuration is required.'];
    foreach ([
         'outlook' => ['OUTLOOK', ['Calendars.Read', 'Mail.Read', 'MailboxSettings.Read', 'offline_access', 'User.Read'],
             ['Mail.Send', 'Mail.ReadWrite', 'MailboxSettings.ReadWrite', 'Calendars.ReadWrite']],
        'googlesheets' => ['SHEETS', [$google . 'spreadsheets.readonly', 'openid'], [$google . 'spreadsheets']],
        'googlecalendar' => ['CALENDAR', [$google . 'calendar.readonly', 'email'], [$google . 'calendar.events']],
         'googledrive' => ['DRIVE', [$google . 'userinfo.email', $google . 'drive.readonly'],
             [$google . 'drive.file', $google . 'drive', $google . 'drive.metadata']],
        'linkedin' => ['LINKEDIN', ['openid', 'profile', 'email'], ['w_member_social', 'w_organization_social']],
    ] as $toolkit => [$env, $bundle, $writeScopes]) {
        $variable = "COMPOSIO_{$env}_AUTH_CONFIG";
        putenv("$variable=fake-config");
        putenv($variable . '_READ_SCOPES=' . implode(',', $bundle));
        $check('connect', [$accounts(null), $authConfig(implode(' ', array_reverse($bundle)), $toolkit), $link], $linked, $toolkit);
        $check('connect', [$accounts(null), $authConfig(array_slice($bundle, 0, -1), $toolkit)], $denied, $toolkit);
        $extra = in_array('openid', $bundle, true) ? 'email' : 'openid';
        $check('connect', [$accounts(null), $authConfig([...$bundle, $extra], $toolkit)], $denied, $toolkit);
        $check('connect', [$accounts(null), $authConfig(null, $toolkit)], $denied, $toolkit);
         $check('connect', [$accounts(null), $authConfig($bundle, $toolkit, false)], $denied, $toolkit);
         if (in_array($toolkit, ['outlook', 'googledrive'], true)) {
             $missingRequired = $toolkit === 'outlook' ? 'Mail.Read' : $google . 'drive.readonly';
             $missing = array_values(array_diff($bundle, [$missingRequired]));
             if ($toolkit === 'googledrive') $missing[] = $google . 'drive.metadata.readonly';
             putenv($variable . '_READ_SCOPES=' . implode(',', $missing));
             $check('connect', [$accounts(null), $authConfig($missing, $toolkit)], $denied, $toolkit);
             if ($toolkit === 'googledrive') {
                 $metadataBundle = [...$bundle, $google . 'drive.metadata.readonly'];
                 putenv($variable . '_READ_SCOPES=' . implode(',', $metadataBundle));
                 $check('connect', [$accounts(null), $authConfig($metadataBundle, $toolkit), $link], $linked, $toolkit);
             }
         }
        foreach ($writeScopes as $write) {
            $tampered = [...$bundle, $write];
            putenv($variable . '_READ_SCOPES=' . implode(',', $tampered));
            $check('connect', [$accounts(null), $authConfig($tampered, $toolkit)], $denied, $toolkit);
        }
    }
    putenv('COMPOSIO_GMAIL_AUTH_CONFIG=fake-config');
    $check('connect', [$accounts(null), $authConfig([$google . 'gmail.readonly'], 'gmail', false), $link], $linked, 'gmail');
    $check('connect', [$accounts(null), $authConfig([$google . 'gmail.readonly'], 'gmail')], $denied, 'gmail');
    foreach (['OUTLOOK', 'SHEETS', 'CALENDAR', 'DRIVE', 'LINKEDIN', 'QUICKBOOKS'] as $env) {
        putenv("COMPOSIO_{$env}_AUTH_CONFIG");
    }
    $GLOBALS['fakeComposioRequests'] = [$accounts('ACTIVE', 'gmail')];
    $status = $action->process(new class extends RequestNull {
        public function getMethod(): string { return 'GET'; }
    });
    $gmail = json_decode((string) $status->getBody(), true, flags: JSON_THROW_ON_ERROR)['gmail'];
    if (!$gmail['connected'] || $gmail['pending'] || $gmail['message'] !== null || $GLOBALS['fakeComposioRequests']) {
        throw new LogicException('The verified read-only Gmail fixture should be shown as Connected.');
    }
    $checks++;
    putenv('COMPOSIO_LINKEDIN_AUTH_CONFIG=fake-config');
    putenv('COMPOSIO_LINKEDIN_AUTH_CONFIG_READ_SCOPES=openid,profile,email');
    $linkedin = $authConfig(['openid', 'profile', 'email'], 'linkedin');
    $check('read', [$accounts('ACTIVE', 'linkedin'), $linkedin, ['POST', "$base/tools/execute/LINKEDIN_GET_MY_INFO", 200, [
        'successful' => true, 'data' => ['response_data' => [
            'name' => 'FAKE Profile', 'given_name' => 'FAKE', 'family_name' => 'Profile', 'email' => 'fake@example.invalid',
        ]],
    ]]], ['rows' => [['name' => 'FAKE Profile', 'given_name' => 'FAKE', 'family_name' => 'Profile']]], 'linkedin');
    $check('read', [$accounts('ACTIVE', 'linkedin'), $authConfig(['openid', 'profile', 'email', 'w_member_social'], 'linkedin')],
        $denied, 'linkedin');
    putenv('COMPOSIO_QUICKBOOKS_AUTH_CONFIG=fake-config');
    putenv('COMPOSIO_QUICKBOOKS_AUTH_CONFIG_READ_SCOPES=openid,com.intuit.quickbooks.accounting');
    $check('connect', [], ['message' => 'Live authorization is unavailable with read-only permissions.'], 'quickbooks');
    echo "PASS: $checks synthetic connector disconnect, reconnect, error and scope checks.\n";
}
