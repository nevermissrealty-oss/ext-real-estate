<?php

declare(strict_types=1);

use Espo\Core\Api\RequestNull;
use Espo\Core\Application;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FileStorage\Manager as FileStorage;
use Espo\Entities\User;
use Espo\Modules\EliIndustrialCRM\Api\LoopNet;
use Espo\Modules\EliIndustrialCRM\Api\ListingRefreshDevice;
use Espo\Modules\EliIndustrialCRM\Tools\ListingRefresh;
use Espo\Modules\EliIndustrialCRM\Tools\LoopNetEnrichment;

if (PHP_SAPI !== 'cli' || $argc !== 2 || getenv('ELI_PRIVATE_FIXTURE') !== '1') {
    throw new RuntimeException('Use a disposable loopback fixture.');
}
chdir($argv[1]);
require 'bootstrap.php';
$app = new Application();
$container = $app->getContainer();
$config = $container->get('config');
if ($config->get('database.dbname') !== 'eli_fixture_loopnet21' || $config->get('database.host') !== '127.0.0.1') {
    throw new RuntimeException('Wrong disposable fixture.');
}
$app->setupSystemUser();
$factory = $app->getInjectableFactory();
$entities = $container->get('entityManager');
$pdo = $entities->getPDO();
$users = $entities->getRDBRepository('User');
$api = function (string $name) use ($users, $factory): LoopNet {
    $user = $users->where(['userName' => $name])->findOne();
    if (!$user instanceof User) throw new RuntimeException('Missing synthetic user.');
    return $factory->createWith(LoopNet::class, [
        'enrichment' => $factory->createWith(LoopNetEnrichment::class, ['user' => $user]),
        'refresh' => $factory->createWith(ListingRefresh::class, ['user' => $user]),
    ]);
};
putenv('ELI_GOOGLE_JOSEPH_USERNAME=admin');
putenv('ELI_IMPORT_ADMIN_USERNAME=another.fixture');
putenv('ELI_LOOPNET_ALLOW_REGULAR');
putenv('ELI_EMAIL_INTAKE_ENABLED=0');
$joseph = $api('admin');
$eli = $api('eli.fixture');
$ai = $api('broker.fixture');
$call = static function (LoopNet $api, string $operation, array $data = [], bool $post = false): array {
    $request = new class($operation, $data, $post) extends RequestNull {
        public function __construct(private string $operation, private array $data, private bool $post) {}
        public function getRouteParam(string $name): ?string { return $name === 'operation' ? $this->operation : null; }
        public function getMethod(): string { return $this->post ? 'POST' : 'GET'; }
        public function getQueryParam(string $name): ?string { return $this->data[$name] ?? null; }
        public function getParsedBody(): stdClass { return (object) $this->data; }
    };
    return json_decode((string) $api->process($request)->getBody(), true, flags: JSON_THROW_ON_ERROR);
};
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new LogicException($message);
    $checks++;
};
$reject = static function (string $class, callable $operation) use ($check): void {
    try {
        $operation();
    } catch (Throwable $error) {
        if (!$error instanceof $class) throw $error;
        $check(true, $class);
        return;
    }
    throw new LogicException("Expected $class.");
};
$counts = static fn () => $pdo->query("SELECT (SELECT COUNT(*) FROM email) AS email,
    (SELECT COUNT(*) FROM eli_approval_draft WHERE status='Sent') AS sent,
    (SELECT COUNT(*) FROM job) AS jobs,
    (SELECT COUNT(*) FROM eli_loop_net_proposal) AS proposals,
    (SELECT COUNT(*) FROM attachment) AS photos,
    (SELECT COUNT(*) FROM eli_listing_lookup) AS lookups,
    (SELECT COUNT(*) FROM eli_listing_refresh_device) AS devices")->fetch(PDO::FETCH_ASSOC);
$baseline = $counts();
$tx = $entities->getTransactionManager();
$files = [];
$tx->start();
try {
    $check($call($joseph, 'access')['allowed'] === true, 'Designated Joseph is allowed.');
    putenv('ELI_GOOGLE_JOSEPH_USERNAME');
    putenv('ELI_IMPORT_ADMIN_USERNAME=admin');
    $reject(Forbidden::class, fn () => $call($joseph, 'access'));
    putenv('ELI_GOOGLE_JOSEPH_USERNAME=admin');
    foreach ([$eli, $ai] as $denied) {
        foreach (['access', 'list', 'review', 'stage', 'approve', 'reject'] as $operation) {
            $reject(Forbidden::class, fn () => $call($denied, $operation, [], in_array($operation, ['stage', 'approve', 'reject'], true)));
        }
    }
    putenv('ELI_LOOPNET_ALLOW_REGULAR=1');
    $check($call($eli, 'access')['allowed'] === true, 'Explicit flag allows regular users subject to ACL.');
    putenv('ELI_LOOPNET_ALLOW_REGULAR');
    $make = static fn (string $number, array $fields = []) => $entities->createEntity('RealEstateProperty', $fields + [
        'name' => "FAKE LoopNet $number", 'addressStreet' => "$number FAKE Test Court", 'addressCity' => 'Edison',
        'addressState' => 'NJ', 'addressPostalCode' => '08817', 'eliDocks' => 0,
    ], ['silent' => true]);
    $property = $make('42', ['eliClearHeight' => 26]);
    $incomplete = $make('50', ['addressCity' => '']);
    $rows = array_column($call($joseph, 'list')['eligible'], null, 'id');
    $check(isset($rows[$property->getId()]) && !isset($rows[$incomplete->getId()]), 'Only complete eligible addresses appear.');
    $check(in_array('Photos', $rows[$property->getId()]['missing'], true) &&
        !in_array('Loading docks', $rows[$property->getId()]['missing'], true), 'Zero docks is explicit, not missing.');
    $candidate = ['source' => 'https://www.loopnet.com/Listing/42-fake-test-ct/000001', 'kind' => 'listing',
        'date' => gmdate('Y-m-d'), 'address' => ['street' => '42 FAKE Test Ct.', 'town' => 'Edison', 'state' => 'NJ', 'zip' => '08817'],
        'specs' => ['eliAvailableSf' => 32000, 'eliClearHeight' => 40, 'eliDocks' => 10, 'eliAskingRent' => 15, 'eliRentBasis' => 'USD/SF/year'],
        'photos' => [['url' => 'https://images1.loopnet.com/FAKE.png',
            'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aL1sAAAAASUVORK5CYII=']]];
    $id = $property->getId();
    $stage = fn (array $proposal, ?string $target = null) => $call($joseph, 'stage', ['id' => $target ?? $id, 'candidate' => $proposal], true);
    $reject(BadRequest::class, fn () => $stage(array_replace($candidate, ['address' => ['street' => '420 FAKE Test Ct.'] + $candidate['address']])));
    $reject(BadRequest::class, fn () => $stage(array_replace($candidate, ['kind' => 'ambiguous'])));
    $reject(BadRequest::class, fn () => $stage(array_replace($candidate, ['kind' => 'blocked'])));
    $proposal = $stage($candidate);
    $check($stage($candidate) === ['id' => $proposal['id'], 'existing' => true], 'Concurrent retries reuse one pending proposal.');
    $check($entities->getEntityById('RealEstateProperty', $id)->get('eliAvailableSf') === null &&
        $counts()['photos'] === $baseline['photos'], 'Staging does not alter property specs or add images.');
    $review = $call($joseph, 'review', ['id' => $proposal['id']]);
    $table = array_column($review['fields'], null, 'label');
    $check($table['Loading docks']['current'] === 0 && !$table['Loading docks']['willFill'] && $review['willAddPhotos'],
        'Side-by-side review distinguishes blank and populated values.');
    $property->set('eliAvailableSf', 21000);
    $entities->saveEntity($property, ['silent' => true]);
    $result = $call($joseph, 'approve', ['id' => $proposal['id']], true);
    $fresh = $entities->getEntityById('RealEstateProperty', $id);
    $files = $entities->getRDBRepository('Attachment')->where(['parentId' => $id])->find();
    $check($result['status'] === 'Approved' && $fresh->get('eliAvailableSf') === 21000 &&
        $fresh->get('eliDocks') === 0 && $fresh->get('eliClearHeight') === 26.0 &&
        $fresh->get('eliAskingRent') === 15.0 && $fresh->get('eliRentBasis') === 'USD/SF/year' && count($files) === 1,
        'Approval rechecks blanks and adds a native property photo.');
    $check($call($joseph, 'approve', ['id' => $proposal['id']], true) === $result, 'Duplicate approval creates no second photo.');
    $reject(Conflict::class, fn () => $stage($candidate));

    $historicalProperty = $make('43');
    $historical = array_replace($candidate, [
        'source' => 'https://www.loopnet.com/property/43-fake-test-ct/000002', 'kind' => 'off-market',
        'date' => gmdate('Y-m-d', strtotime('-4 years')), 'address' => ['street' => '43 FAKE Test Ct.'] + $candidate['address'],
        'photos' => [], 'specs' => ['eliBuildingSf' => 44000, 'eliAvailableSf' => 32000, 'eliAskingRent' => 12, 'eliRentBasis' => 'USD/SF/year'],
    ]);
    $reject(BadRequest::class, fn () => $stage($historical, $historicalProperty->getId()));
    $historical['date'] = gmdate('Y-m-d', strtotime('-1 year'));
    $offMarket = $stage($historical, $historicalProperty->getId());
    $check($call($joseph, 'review', ['id' => $offMarket['id']])['kind'] === 'off-market', 'Review shows historical source state.');
    $call($joseph, 'approve', ['id' => $offMarket['id']], true);
    $fresh = $entities->getEntityById('RealEstateProperty', $historicalProperty->getId());
    $check($fresh->get('eliBuildingSf') === 44000 && $fresh->get('eliAvailableSf') === null && $fresh->get('eliAskingRent') === null &&
        str_contains($fresh->get('eliLoopNetEvidence'), '* Off-market'), 'Historical facts are marked and never become current availability or rent.');
    $rejected = $stage(array_replace($historical, ['specs' => ['eliClearHeight' => 31]]), $historicalProperty->getId());
    $check($call($joseph, 'reject', ['id' => $rejected['id']], true)['status'] === 'Rejected' &&
        $entities->getEntityById('RealEstateProperty', $historicalProperty->getId())->get('eliClearHeight') === null, 'Reject does not write facts.');
    foreach (['refresh-list', 'refresh-review', 'refresh-pair', 'refresh-approve', 'refresh-reject', 'lookup-log'] as $operation) {
        $reject(Forbidden::class, fn () => $call($eli, $operation, [], !in_array($operation, ['refresh-list', 'refresh-review'], true)));
        $reject(Forbidden::class, fn () => $call($ai, $operation, [], !in_array($operation, ['refresh-list', 'refresh-review'], true)));
    }
    $watch = $make('45', ['status' => 'Available', 'eliSaleTotal' => 100000, 'eliSaleBasis' => 'USD total']);
    $broker = array_replace($candidate, [
        'source' => 'https://www.cbre.com/properties/45-fake-test-ct', 'photos' => [],
        'address' => ['street' => '45 FAKE Test Court'] + $candidate['address'],
        'specs' => ['eliAvailableSf' => 14000, 'eliSaleTotal' => 100000, 'eliAskingRent' => 12, 'eliRentBasis' => 'USD/SF/year'],
    ]);
    $reject(BadRequest::class, fn () => $stage(array_replace($broker, ['date' => null]), $watch->getId()));
    $reject(BadRequest::class, fn () => $stage(array_replace($broker, ['source' => 'https://cbre.com.example.invalid/listing']), $watch->getId()));
    $brokerRow = $stage($broker, $watch->getId())['id'];
    $call($joseph, 'approve', ['id' => $brokerRow], true);
    $check(!str_contains($entities->getEntityById('RealEstateProperty', $watch->getId())->get('eliLoopNetEvidence'), '*'),
        'Active broker records are not marked off-market.');
    $log = $call($joseph, 'lookup-log', ['id' => $watch->getId(), 'outcomes' => [
        ['domain' => 'cbre.com', 'status' => 'match'], ['domain' => 'jll.com', 'status' => 'blocked'],
        ['domain' => 'example.invalid', 'status' => 'match'],
    ]], true);
    $record = $entities->getRDBRepository('EliListingLookup')->where(['propertyId' => $watch->getId()])->findOne();
    $check($log['recorded'] && json_decode($record->get('outcomes'), true) === ['cbre.com' => 'match', 'jll.com' => 'blocked'],
        'Blocked sources are recorded and unsupported domains are excluded.');
    $device = $factory->create(ListingRefreshDevice::class);
    $deviceCall = static function (?string $token, ?array $data = null) use ($device): array {
        $request = new class($token, $data) extends RequestNull {
            public function __construct(private ?string $token, private ?array $data) {}
            public function getMethod(): string { return $this->data === null ? 'GET' : 'POST'; }
            public function getHeader(string $name): ?string { return $name === 'X-Eli-Listing-Token' ? $this->token : null; }
            public function getParsedBody(): stdClass { return (object) ($this->data ?? []); }
        };
        return json_decode((string) $device->process($request)->getBody(), true, flags: JSON_THROW_ON_ERROR);
    };
    $reject(Forbidden::class, fn () => $deviceCall(null));
    $token = $call($joseph, 'refresh-pair', [], true)['token'];
    $known = array_column($deviceCall($token)['items'], 'source', 'id');
    $check(($known[$brokerRow] ?? null) === $broker['source'], 'Scoped token gets approved matched URLs.');
    $deviceState = $entities->getRDBRepository('EliListingRefreshDevice')->where(['deviceKey' => 'listing-refresh'])->findOne();
    $check($deviceState->get('tokenDigest') === hash('sha256', $token), 'CRM stores the token digest only.');
    $observation = ['address' => $broker['address'], 'source' => $broker['source'], 'market' => 'active',
        'specs' => ['eliAvailableSf' => 12000, 'eliSaleTotal' => 110000, 'eliAskingRent' => 13, 'eliRentBasis' => 'USD/SF/year']];
    $send = static fn (array $value) => $deviceCall($token, ['id' => $brokerRow, 'status' => 'match', 'observation' => $value]);
    $reject(BadRequest::class, fn () => $send(array_replace($observation, ['source' => 'https://www.jll.com/properties/45-fake-test-ct'])));
    $check($send($observation)['pending'], 'Price, rent and SF changes stage a refresh.');
    $fresh = $entities->getEntityById('RealEstateProperty', $watch->getId());
    $check($fresh->get('eliSaleTotal') === 100000.0 && $fresh->get('eliAvailableSf') === 14000 &&
        $fresh->get('eliAskingRent') === 12.0, 'Refresh does not auto-change fields.');
    $review = $call($joseph, 'refresh-review', ['id' => $brokerRow]);
    $table = array_column($review['fields'], null, 'label');
    $check($table['Sale price (USD)']['new'] === 110000 && $table['Available SF']['new'] === 12000 &&
        $table['Asking rent']['new'] === 13 && count($call($joseph, 'refresh-list')['pending']) === 1, 'Old/new review and pending count work.');
    $call($joseph, 'refresh-approve', ['id' => $brokerRow], true);
    $fresh = $entities->getEntityById('RealEstateProperty', $watch->getId());
    $check($fresh->get('eliSaleTotal') === 110000.0 && $fresh->get('eliAvailableSf') === 12000 &&
        $fresh->get('eliAskingRent') === 13.0, 'Explicit approval applies all changes.');
    $dueNow = static function (string $id) use ($pdo) {
        $pdo->prepare('UPDATE eli_loop_net_proposal SET refresh_due_at = NULL WHERE id = ?')->execute([$id]);
    };
    $dueNow($brokerRow);
    $check($send(array_replace($observation, ['market' => 'sold']))['pending'] &&
        $entities->getEntityById('RealEstateProperty', $watch->getId())->get('status') === 'Available', 'Sold only stages.');
    $rejectResult = $call($joseph, 'refresh-reject', ['id' => $brokerRow], true);
    $check($rejectResult['status'] === 'Rejected' && substr($rejectResult['nextCheck'], 0, 10) === gmdate('Y-m-d', strtotime('+30 days')) &&
        !$send(array_replace($observation, ['market' => 'sold']))['pending'], 'Rejection snoozes the watch and prevents early restaging.');
    $dueNow($brokerRow);
    $check($send(array_replace($observation, ['market' => 'leased']))['pending'], 'Leased only stages.');
    $call($joseph, 'refresh-approve', ['id' => $brokerRow], true);
    $check($entities->getEntityById('RealEstateProperty', $watch->getId())->get('status') === 'Leased', 'Leased applies after approval.');
    $dueNow($brokerRow);
    $check($send(array_replace($observation, ['market' => 'off-market']))['pending'], 'Off-market only stages.');
    $call($joseph, 'refresh-approve', ['id' => $brokerRow], true);
    $check($entities->getEntityById('RealEstateProperty', $watch->getId())->get('status') === 'Off Market', 'Off-market applies after approval.');
    $call($joseph, 'refresh-unpair', [], true);
    $reject(Forbidden::class, fn () => $deviceCall($token));
    $final = $counts();
    $check((int) $final['email'] === 0 && (int) $final['sent'] === 0 && $final['jobs'] === $baseline['jobs'], 'Zero Email/Sent and no job changes.');
} finally {
    $storage = $factory->create(FileStorage::class);
    foreach ($files as $file) if ($storage->exists($file)) $storage->unlink($file);
    $tx->rollback();
}
$check($counts() === $baseline, 'Synthetic proposals, CRM changes, and photo rows rolled back.');
echo "PASS: $checks LoopNet CRM checks.\n";
