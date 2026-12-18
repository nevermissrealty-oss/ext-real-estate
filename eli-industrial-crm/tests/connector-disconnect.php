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
    $accounts = static fn (?string $status) => ['GET', "$base/connected_accounts", 200, ['items' => $status === null ? [] : [[
        'id' => 'fake-account', 'status' => $status, 'user_id' => $owner,
        'auth_config' => ['id' => 'fake-config'], 'toolkit' => ['slug' => 'outlook'],
    ]]]];
    $authConfig = static fn (array $scopes) => ['GET', "$base/auth_configs/fake-config", 200, [
        'id' => 'fake-config', 'type' => 'custom', 'is_composio_managed' => false,
        'auth_scheme' => 'OAUTH2', 'status' => 'ENABLED', 'toolkit' => ['slug' => 'outlook'],
        'credentials' => ['scopes' => $scopes],
    ]];
    $checks = 0;
    $check = static function (string $operation, array $requests, array $expected) use ($action, &$checks): void {
        $GLOBALS['fakeComposioRequests'] = $requests;
        $response = $action->process(new class($operation) extends RequestNull {
            public function __construct(private string $operation) {}
            public function getMethod(): string { return 'POST'; }
            public function getParsedBody(): stdClass
            {
                return (object) ['connector' => 'outlook', 'operation' => $this->operation];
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
    $check('connect', [$accounts(null), $authConfig(['Mail.Read', 'Calendars.Read']),
        ['POST', "$base/connected_accounts/link", 200, ['redirect_url' => 'https://connect.composio.dev/fake']]],
        ['authorizationUrl' => 'https://connect.composio.dev/fake']);
    $check('disconnect', [$accounts('INITIALIZING'), ['DELETE', "$base/connected_accounts/fake-account", 204, null]],
        ['message' => 'Disconnected.']);
    $check('disconnect', [$accounts('ACTIVE'), ['POST', "$base/connected_accounts/fake-account/revoke", 200, []]],
        ['message' => 'Disconnected.']);
    $error = 'Connection fake-account cannot be deleted while the provider is busy.';
    $check('disconnect', [$accounts('INITIATED'), ['DELETE', "$base/connected_accounts/fake-account", 409,
        ['error' => ['message' => $error], 'credentials' => ['secret' => 'fixture-secret']]]], ['message' => $error]);
    foreach (['Mail.Send', 'Calendars.ReadWrite'] as $scope) {
        $check('connect', [$accounts(null), $authConfig(['Mail.Read', 'Calendars.Read', $scope])],
            ['message' => 'A verified read-only authorization configuration is required.']);
    }
    echo "PASS: $checks synthetic connector disconnect, reconnect, error and scope checks.\n";
}
