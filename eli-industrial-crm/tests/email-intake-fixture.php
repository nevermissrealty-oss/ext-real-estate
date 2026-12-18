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
    $store = new EmailIntakeStore($entities);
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
    $mail = $makeMail('costar', 'costar-search@example.invalid', 'FAKE CoStar listing results', true);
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
        $check($fetch->poll($user, $now) === 0 && !$GLOBALS['intakeWire'], 'Disconnected and pending accounts must not read mail.');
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
    echo "PASS: $checks synthetic email intake checks.\n";
}
