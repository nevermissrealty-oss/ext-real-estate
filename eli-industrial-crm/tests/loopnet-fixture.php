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
    putenv('ELI_ENRICH_EXTENSION_ID');
    $connection = $call($joseph, 'access');
    $check($connection['allowed'] && preg_match('/^[a-p]{32}$/D', $connection['extensionId']) &&
        $connection['installUrl'] === null, 'Designated Joseph can pair the bundled extension without configuration.');
    $storeId = str_repeat('a', 32);
    putenv("ELI_ENRICH_EXTENSION_ID=$storeId");
    $check($call($joseph, 'access')['installUrl'] === "https://chromewebstore.google.com/detail/$storeId",
        'An operator-configured store ID supplies the direct install link.');
    putenv('ELI_ENRICH_EXTENSION_ID');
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
    putenv('ELI_ENRICH_APPROVER_USERNAME=eli.fixture');
    $check($call($eli, 'access')['allowed'] === true, 'Explicit username allows Eli subject to ACL.');
    $reject(Forbidden::class, fn () => $call($ai, 'access'));
    $reject(Forbidden::class, fn () => $call($eli, 'lookup-report'));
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
        !in_array('Exterior docks', $rows[$property->getId()]['missing'], true), 'Zero docks is explicit, not missing.');
    $candidate = ['source' => 'https://www.loopnet.com/Listing/42-fake-test-ct/000001', 'kind' => 'listing',
        'date' => gmdate('Y-m-d'), 'address' => ['street' => '42 FAKE Test Ct.', 'town' => 'Edison', 'state' => 'NJ', 'zip' => '08817'],
        'specs' => ['eliAvailableSf' => 32000, 'eliClearHeight' => 40, 'eliDocks' => 10, 'eliAskingRent' => 15, 'eliRentBasis' => 'USD/SF/year'],
        'photos' => [['url' => 'https://images1.loopnet.com/FAKE.png',
            'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aL1sAAAAASUVORK5CYII=']]];
    $id = $property->getId();
    $stage = fn (array $proposal, ?string $target = null) => $call($joseph, 'stage', ['id' => $target ?? $id, 'candidate' => $proposal], true);
    $propertyCount = $entities->getRDBRepository('RealEstateProperty')->count();
    $reject(\Espo\Core\Exceptions\NotFound::class, fn () => $stage($candidate, 'missing-fixture-property'));
    $reject(BadRequest::class, fn () => $stage(array_replace($candidate, ['address' => ['street' => '420 FAKE Test Ct.'] + $candidate['address']])));
    $reject(BadRequest::class, fn () => $stage(array_replace($candidate, ['kind' => 'ambiguous'])));
    $reject(BadRequest::class, fn () => $stage(array_replace($candidate, ['kind' => 'blocked'])));
    $proposal = $stage($candidate);
    $check($stage($candidate) === ['id' => $proposal['id'], 'existing' => true], 'Concurrent retries reuse one pending proposal.');
    $check($entities->getEntityById('RealEstateProperty', $id)->get('eliAvailableSf') === null &&
        $counts()['photos'] === $baseline['photos'] &&
        $entities->getRDBRepository('RealEstateProperty')->count() === $propertyCount,
        'Staging does not create a property, alter specs, or add images.');
    $review = $call($joseph, 'review', ['id' => $proposal['id']]);
    $table = array_column($review['fields'], null, 'label');
    $check(!isset($table['Exterior docks']) && str_contains(implode(' ', $review['notes']), 'CRM has 0') && $review['willAddPhotos'],
        'Side-by-side review distinguishes blank and populated values.');
    $property->set('eliAvailableSf', 21000);
    $entities->saveEntity($property, ['silent' => true]);
    $result = $call($joseph, 'approve', ['id' => $proposal['id'], 'fields' => ['eliAskingRent', 'images']], true);
    $fresh = $entities->getEntityById('RealEstateProperty', $id);
    $files = $entities->getRDBRepository('Attachment')->where(['parentId' => $id])->find();
    $check($result['status'] === 'Approved' && $fresh->get('eliAvailableSf') === 21000 &&
        $fresh->get('eliDocks') === 0 && $fresh->get('eliClearHeight') === 26.0 &&
        $fresh->get('eliAskingRent') === 15.0 && $fresh->get('eliRentBasis') === 'USD/SF/year' && count($files) === 1,
        'Approval rechecks blanks and adds a native property photo.');
    $check($call($joseph, 'approve', ['id' => $proposal['id'], 'fields' => ['eliAskingRent', 'images']], true) === $result, 'Duplicate approval creates no second photo.');
    $check($stage($candidate)['existing'] === false, 'Existing values can create a comparison note without proposing an overwrite.');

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
    $call($joseph, 'approve', ['id' => $offMarket['id'], 'fields' => ['eliBuildingSf']], true);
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
    $reject(BadRequest::class, fn () => $stage(array_replace($broker, ['source' => 'https://cbre.com.example.invalid/listing']), $watch->getId()));
    $brokerRow = $stage($broker, $watch->getId())['id'];
    $call($joseph, 'approve', ['id' => $brokerRow, 'fields' => ['eliAvailableSf']], true);
    $check(!str_contains($entities->getEntityById('RealEstateProperty', $watch->getId())->get('eliLoopNetEvidence'), '*'),
        'Active broker records are not marked off-market.');
    putenv('ELI_ENRICH_RUN_LIMIT');
    $ids = [$watch->getId()];
    for ($i = 60; $i < 80; $i++) $ids[] = $make((string) $i)->getId();
    $start = fn (array $batch) => $call($joseph, 'lookup-start', ['ids' => $batch], true);
    $reject(BadRequest::class, fn () => $start(array_slice($ids, 0, 6)));
    $job = $start(array_slice($ids, 0, 5))['jobs'][$watch->getId()];
    $outcomes = [
        ['url' => $broker['source'], 'status' => 'found', 'reason' => 'Exact address'],
        ['url' => 'https://www.jll.com/search/?q=fake', 'status' => 'blocked', 'reason' => 'Access denied'],
    ];
    $call($joseph, 'lookup-log', ['job' => $job, 'outcomes' => [...$outcomes,
        ['url' => 'https://example.invalid/', 'status' => 'found', 'reason' => 'Unsupported']]], true);
    $record = $entities->getEntityById('EliListingLookup', $job);
    $check(json_decode($record->get('outcomes'), true) === $outcomes, 'URL outcomes persist; unsupported domains are excluded.');
    $check(count($call($joseph, 'lookup-report')['rows']) >= 5, 'Admin can read the report.');
    putenv('ELI_ENRICH_RUN_LIMIT=100');
    $reject(BadRequest::class, fn () => $start(array_slice($ids, 5, 6)));
    $check(count($start(array_slice($ids, 5, 5))['jobs']) === 5, 'Admin override clamps at five.');
    $start(array_slice($ids, 10, 5));
    $start(array_slice($ids, 15, 5));
    $reject(BadRequest::class, fn () => $start([$ids[20]]));
    $pdo->exec("UPDATE eli_listing_lookup SET checked_at = '2001-01-01 05:00:00'");
    $check(count($start([$ids[20]])['jobs']) === 1, 'Lookup rows before local midnight no longer count.');
    $reject(\Espo\Core\Exceptions\NotFound::class, fn () => $call($joseph, 'refresh-pair', [], true));
    $reject(\Espo\Core\Exceptions\NotFound::class, fn () => $call($joseph, 'refresh-approve', [], true));
    $final = $counts();
    $check((int) $final['email'] === 0 && (int) $final['sent'] === 0 && $final['jobs'] === $baseline['jobs'], 'Zero Email/Sent and no job changes.');
} finally {
    $storage = $factory->create(FileStorage::class);
    foreach ($files as $file) if ($storage->exists($file)) $storage->unlink($file);
    $tx->rollback();
}
$check($counts() === $baseline, 'Synthetic proposals, CRM changes, and photo rows rolled back.');
echo "PASS: $checks LoopNet CRM checks.\n";
