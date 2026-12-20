<?php

declare(strict_types=1);

use Espo\Core\Api\RequestNull;
use Espo\Core\Application;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Modules\EliIndustrialCRM\Api\Workspace;
use Espo\Modules\EliIndustrialCRM\Tools\FieldCanvass;

if (PHP_SAPI !== 'cli' || $argc !== 2 || getenv('ELI_PRIVATE_FIXTURE') !== '1') {
    throw new RuntimeException('Use an explicitly designated disposable fixture.');
}
chdir($argv[1]);
require 'bootstrap.php';
$app = new Application();
$container = $app->getContainer();
$config = $container->get('config');
if (!preg_match('/^eli_fixture(?:_[a-z0-9]+)?$/D', (string) $config->get('database.dbname'))) {
    throw new RuntimeException('Expected a disposable database.');
}
$entities = $container->get('entityManager');
$eli = $entities->getRDBRepository('User')->where(['userName' => 'eli.fixture'])->findOne();
if (!$eli) throw new RuntimeException('Expected the fixture approver.');
$container->set('user', $eli);
$config->set('eliApproverId', $eli->getId());
$factory = $app->getInjectableFactory();
$workspace = $factory->create(Workspace::class);
$files = $container->get('fileStorageManager');
$checkCount = 0;
$check = static function (bool $condition, string $message) use (&$checkCount): void {
    if (!$condition) throw new LogicException($message);
    $checkCount++;
};
$error = static function (string $class, callable $call, string $message) use ($check): void {
    try {
        $call();
    } catch (Throwable $e) {
        if (!$e instanceof $class) throw $e;
        $check(true, $message);
        return;
    }
    $check(false, $message);
};
$request = static function (Workspace $workspace, ?array $data = null, ?string $id = null): array {
    $response = $workspace->process(new class($data, $id) extends RequestNull {
        public function __construct(private ?array $data, private ?string $id) {}
        public function getMethod(): string { return $this->data === null ? 'GET' : 'POST'; }
        public function getRouteParam(string $name): ?string { return $name === 'operation' ? 'canvass' : null; }
        public function getQueryParam(string $name): ?string { return $name === 'id' ? $this->id : null; }
        public function getParsedBody(): stdClass { return (object) $this->data; }
    });
    return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
};
$testImage = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAACklEQVR4nGNgAAAAAgABSK+kcQAAAABJRU5ErkJggg==';
$area = 'FAKE Saturday ' . bin2hex(random_bytes(4));
$transaction = $entities->getTransactionManager();
$image = null;
$transaction->start();
try {
    $ai = $entities->getNewEntity('User')->set(['id' => 'fake-ai', 'userName' => 'ai.fixture', 'type' => 'regular']);
    $access = $factory->createWith(FieldCanvass::class, ['user' => $ai]);
    $deniedWorkspace = $factory->createWith(Workspace::class, ['user' => $ai, 'canvass' => $access]);
    $error(Forbidden::class, fn () => $request($deniedWorkspace), 'Ai cannot review sessions.');
    $error(Forbidden::class, fn () => $request($deniedWorkspace, ['action' => 'start', 'area' => $area]), 'Ai cannot start a session.');

    $session = $request($workspace, ['action' => 'start', 'area' => $area, 'partner' => 'FAKE Partner']);
    $check($session['partner'] === 'FAKE Partner' && $session['visited'] === 0, 'Partner session starts with no visits.');
    $sessionId = $session['id'];
    $stats = fn () => $request($workspace, null, $sessionId);
    $check($stats()['properties'] === [] && count($stats()['outcomes']) === 7, 'Unlisted area and all seven outcomes are available.');
    $address = ['street' => '99 FAKE Research Road', 'state' => 'NJ', 'zip' => '08817',
        'latitude' => 40.52, 'longitude' => -74.40];
    $visit = ['action' => 'visit', 'sessionId' => $sessionId, 'submissionKey' => bin2hex(random_bytes(16)),
        'outcome' => 'Spoke to owner', 'notes' => 'FAKE dictated note, reviewed', 'occupancy' => 'Partly occupied',
        'condition' => 'Good', 'signPhone' => '732-555-0100', 'photo' => $testImage];
    $error(BadRequest::class, fn () => $request($workspace, $visit + ['newProperty' => $address]),
        'A GPS property needs explicit address confirmation.');
    $input = $visit + ['newProperty' => $address + ['confirmed' => true]];
    $created = $request($workspace, $input);
    $image = $entities->getEntityById('Attachment', $created['photoId']);
    $check($image && $image->get('parentId') === $created['propertyId'] && $image->get('field') === 'images' &&
        $files->getContents($image) === base64_decode($testImage), 'Photo is stored in the property’s native images.');
    $property = $entities->getEntityById('RealEstateProperty', $created['propertyId']);
    $propertyId = $property->getId();
    $check($property->get('status') === 'Off Market' && !$property->get('eliOffering') &&
        (float) $property->get('eliLatitude') === 40.52, 'New confirmed site preserves GPS and does not guess its availability.');
    $task = $entities->getEntityById('Task', $created['taskId']);
    $check($task->get('assignedUserId') === $eli->getId() && $task->get('parentId') === $propertyId &&
        $task->get('status') === 'Not Started' && $task->get('dateEndDate') !== null, 'Eli receives a due follow-up task.');
    $activity = $entities->getEntityById('EliQuickActivity', $created['activityId']);
    $check($activity->get('propertyId') === $propertyId && $activity->get('communicationType') === 'Field Canvass' &&
        str_contains($activity->get('notes'), '732-555-0100') && str_contains($activity->get('notes'), 'FAKE dictated note'),
        'Property Quick Log history includes the outcome, notes, and sign phone.');
    $check($request($workspace, $input) === $created, 'A retried visit returns the same task, photo and history.');
    $error(Conflict::class, fn () => $request($workspace, array_replace($input, ['submissionKey' => bin2hex(random_bytes(16))])),
        'A duplicate address cannot create a twin property.');
    $request($workspace, ['action' => 'visit', 'sessionId' => $sessionId, 'submissionKey' => bin2hex(random_bytes(16)),
        'propertyId' => $propertyId, 'outcome' => 'For lease sign']);
    $summary = $stats();
    $check($summary['session']['visited'] === 1 && $summary['session']['conversations'] === 1 &&
        $summary['session']['newLeads'] === 1 && $summary['properties'][0]['id'] === $propertyId,
        'Area list and summary count distinct sites, conversations and new leads.');
    $check($request($workspace, ['action' => 'finish', 'sessionId' => $sessionId])['finishedAt'] !== null,
        'A session can be finished.');
    $error(Conflict::class, fn () => $request($workspace, array_replace($input, ['submissionKey' => bin2hex(random_bytes(16))])),
        'A finished session rejects new visits.');
} finally {
    if ($image && $files->exists($image)) $files->unlink($image);
    $transaction->rollback();
}
$pdo = $entities->getPDO();
$check(!$entities->getRDBRepository('EliCanvassSession')->where(['area' => $area])->count() &&
    !$entities->getRDBRepository('RealEstateProperty')->where(['addressCity' => $area])->count() &&
    (!$image || !$files->exists($image)), 'Fixture records and photo were cleaned up.');
$check((int) $pdo->query('SELECT COUNT(*) FROM email')->fetchColumn() === 0 &&
    (int) $pdo->query("SELECT COUNT(*) FROM eli_approval_draft WHERE status = 'Sent'")->fetchColumn() === 0,
    'No Email rows and no Sent drafts.');
echo "PASS: $checkCount Field Canvass checks.\n";
