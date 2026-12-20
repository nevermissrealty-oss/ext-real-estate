<?php

declare(strict_types=1);

use Espo\Core\Api\RequestNull;
use Espo\Core\Application;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Modules\EliIndustrialCRM\Api\Workspace;
use Espo\Modules\EliIndustrialCRM\Tools\MeetingAccess;
use Espo\Modules\EliIndustrialCRM\Tools\MeetingFieldNotes;
use Espo\Modules\EliIndustrialCRM\Tools\PropertyLocation;
use Espo\Modules\EliIndustrialCRM\Tools\Records;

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
$records = $factory->create(Records::class);
$files = $container->get('fileStorageManager');
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new LogicException($message);
    $checks++;
};
$error = static function (string $class, callable $call, string $message) use ($check): void {
    try {
        $call();
    } catch (Throwable $exception) {
        if (!$exception instanceof $class) throw $exception;
        $check(true, $message);
        return;
    }
    $check(false, $message);
};
$request = static function (Workspace $workspace, ?array $data = null, ?string $id = null, string $op = 'meeting-field'): array {
    $response = $workspace->process(new class($data, $id, $op) extends RequestNull {
        public function __construct(private ?array $data, private ?string $id, private string $op) {}
        public function getMethod(): string { return $this->data === null ? 'GET' : 'POST'; }
        public function getRouteParam(string $name): ?string { return $name === 'operation' ? $this->op : null; }
        public function getQueryParam(string $name): ?string { return $name === 'id' ? $this->id : null; }
        public function getParsedBody(): stdClass { return (object) $this->data; }
    });
    return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
};
$testImage = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAACklEQVR4nGNgAAAAAgABSK+kcQAAAABJRU5ErkJggg==';
$area = 'FAKE Meeting Notes ' . bin2hex(random_bytes(4));
$transaction = $entities->getTransactionManager();
$images = [];
$transaction->start();
try {
    $ai = $entities->getNewEntity('User')->set(['id' => 'fake-ai', 'userName' => 'ai.fixture', 'type' => 'regular']);
    $access = $factory->createWith(MeetingAccess::class, ['user' => $ai]);
    $denied = $factory->createWith(Workspace::class, ['user' => $ai, 'meetingAccess' => $access,
        'meetingFieldNotes' => $factory->createWith(MeetingFieldNotes::class, ['access' => $access])]);
    $check($request($denied, op: 'meeting-field-access') === ['allowed' => false], 'Ai does not see start controls.');
    $error(Forbidden::class, fn () => $request($denied, ['action' => 'start']), 'Ai cannot start a meeting workflow.');
    $error(BadRequest::class, fn () => $request($workspace, op: 'canvass'), 'No standalone canvass GET exists.');
    $error(BadRequest::class, fn () => $request($workspace, ['action' => 'start'], op: 'canvass'), 'No standalone canvass POST exists.');
    $client = 'client/custom/modules/eli-industrial-crm';
    $check(!str_contains(file_get_contents("$client/src/controllers/workspace.js"), 'actionCanvass') &&
        !str_contains(file_get_contents("$client/src/views/today.js"), '#EliWorkspace/canvass'), 'No standalone controller or Home link.');

    $ids = [];
    foreach ([1, 2, 3] as $i) {
        $ids[] = $records->save('RealEstateProperty', ['name' => "$area Site $i", 'status' => 'Off Market',
            'addressCity' => $area, 'addressStreet' => "$i FAKE Way", 'addressState' => 'NJ'],
            options: ['silent' => true, PropertyLocation::SAVE_OPTION => true])->getId();
    }
    $meetingInput = ['action' => 'start', 'name' => "$area Canvass", 'type' => 'Canvass', 'area' => $area,
        'start' => '2026-12-21 14:00:00', 'partner' => 'FAKE Partner', 'propertyIds' => $ids];
    $meetingId = $request($workspace, $meetingInput)['meetingId'];
    $meeting = $entities->getEntityById('Meeting', $meetingId);
    $check($meeting->get('eliMeetingType') === 'Canvass' && $meeting->get('eliFieldPartner') === 'FAKE Partner' &&
        $meeting->get('dateStart') === $meetingInput['start'], 'Start canvass makes a dated Meeting.');
    $overview = static fn (): array => $request($workspace, id: $meetingId);
    $check(count($overview()['properties']) === 3 && count($overview()['outcomes']) === 7, 'Meeting has three explicit properties and canvass outcomes.');
    $error(Forbidden::class, fn () => $request($denied, id: $meetingId), 'Ai cannot read meeting notes.');
    $note = static fn (string $propertyId, string $outcome, array $extra = []): array => $request($workspace, $extra + [
        'action' => 'add-note', 'meetingId' => $meetingId, 'submissionKey' => bin2hex(random_bytes(16)),
        'propertyId' => $propertyId, 'outcome' => $outcome,
    ]);
    $first = $note($ids[0], 'Spoke to owner', ['photos' => [$testImage, $testImage], 'body' => 'FAKE owner note',
        'condition' => 'Good', 'occupancy' => 'Occupied', 'signPhone' => '732-555-0100']);
    foreach ($first['photoIds'] as $id) $images[] = $entities->getEntityById('Attachment', $id);
    $check(count($images) === 2 && $images[0]->get('parentId') === $first['activityId'] &&
        $files->getContents($images[0]) === base64_decode($testImage), 'Two photos are attached to the first note history record.');
    $second = $note($ids[0], 'Visited', ['body' => 'FAKE second note']);
    $third = $note($ids[1], 'For lease sign', ['body' => 'FAKE different property note']);
    $groups = array_column($overview()['groups'], 'notes', 'id');
    $check(count($groups[$ids[0]]) === 2 && count($groups[$ids[1]]) === 1 && $first['notedAt'] !== null,
        'Two timestamped notes remain on one property, one note on another.');
    $task = $entities->getEntityById('Task', $first['taskId']);
    $check($first['taskId'] === $second['taskId'] && $third['taskId'] !== $first['taskId'] &&
        $task->get('parentId') === $ids[0] && $task->get('assignedUserId') === $eli->getId(), 'One Eli follow-up per meeting-property.');
    $activity = $entities->getEntityById('EliQuickActivity', $first['activityId']);
    $check($activity->get('eliMeetingId') === $meetingId && $activity->get('propertyId') === $ids[0] &&
        str_contains($activity->get('notes'), '732-555-0100'), 'Property history carries the right note and meeting.');

    $linkInput = ['action' => 'remove', 'meetingId' => $meetingId, 'propertyId' => $ids[0]];
    $request($workspace, $linkInput, op: 'meeting-properties');
    $after = $overview();
    $check(count($after['properties']) === 2 && !in_array($ids[0], array_column($after['properties'], 'id'), true) &&
        count(array_column($after['groups'], 'notes', 'id')[$ids[0]]) === 2, 'Removing one link preserves other properties and all notes.');
    $edit = ['action' => 'edit-note', 'meetingId' => $meetingId, 'noteId' => $first['id'], 'revision' => 0,
        'outcome' => 'Spoke to owner', 'body' => 'FAKE edited details', 'removePhotoIds' => [$first['photoIds'][1]]];
    $updated = $request($workspace, $edit);
    $check($updated['photoIds'] === [$first['photoIds'][0]] && $updated['revision'] === 1 &&
        str_contains($entities->getEntityById('EliQuickActivity', $first['activityId'])->get('notes'), 'FAKE edited details'),
        'Editing updates only this note, its photos and property history.');
    $error(Conflict::class, fn () => $request($workspace, $edit), 'Stale note revisions cannot overwrite edits.');
    $delete = ['action' => 'delete-note', 'meetingId' => $meetingId, 'noteId' => $second['id'], 'revision' => 0];
    $error(Forbidden::class, fn () => $request($denied, $delete), 'Ai cannot delete notes.');
    $check($request($workspace, $delete)['deleted'] && !$entities->getEntityById('EliQuickActivity', $second['activityId']) &&
        !!$entities->getEntityById('Task', $second['taskId']), 'Approver deletion removes only the note/history, leaving its follow-up.');

    $address = ['street' => '99 FAKE Research Road', 'state' => 'NJ', 'city' => $area, 'zip' => '08817',
        'latitude' => 40.52, 'longitude' => -74.40];
    $error(BadRequest::class, fn () => $note('', 'Visited', ['newProperty' => $address]), 'GPS intake requires confirmed address.');
    $new = $note('', 'Visited', ['newProperty' => $address + ['confirmed' => true]]);
    $property = $entities->getEntityById('RealEstateProperty', $new['propertyId']);
    $check((float) $property->get('eliLatitude') === 40.52 && $property->get('status') === 'Off Market' &&
        $overview()['summary'] === ['visited' => 3, 'conversations' => 1, 'newLeads' => 1], 'Canvass summarizes notes and confirmed new sites.');
    $error(Conflict::class, fn () => $note('', 'Visited', ['newProperty' => $address + ['confirmed' => true]]),
        'Duplicate confirmed address never creates a second property.');

    $tour = $request($workspace, array_replace($meetingInput, ['name' => "$area Tour", 'type' => 'Site Tour', 'propertyIds' => [$ids[2]]]));
    $tourNote = ['action' => 'add-note', 'meetingId' => $tour['meetingId'], 'propertyId' => $ids[2],
        'submissionKey' => bin2hex(random_bytes(16)), 'outcome' => 'Toured', 'body' => 'FAKE tour feedback'];
    $toured = $request($workspace, $tourNote);
    $check($request($workspace, id: $tour['meetingId'])['outcomes'][0] === 'Toured' &&
        $entities->getEntityById('EliQuickActivity', $toured['activityId'])->get('communicationType') === 'Site Tour' &&
        $request($workspace, $tourNote) === $toured, 'Site Tour uses its own wording, history and retry protection.');
} finally {
    foreach ($images as $photo) if ($photo && $files->exists($photo)) $files->unlink($photo);
    $transaction->rollback();
}
$pdo = $entities->getPDO();
$check(!$entities->getRDBRepository('Meeting')->where(['name*' => "$area%"])->count() &&
    !$entities->getRDBRepository('RealEstateProperty')->where(['addressCity' => $area])->count() &&
    !array_filter($images, fn ($photo) => $photo && $files->exists($photo)), 'Fixture records and photos were cleaned up.');
$check((int) $pdo->query('SELECT COUNT(*) FROM email')->fetchColumn() === 0 &&
    (int) $pdo->query("SELECT COUNT(*) FROM eli_approval_draft WHERE status = 'Sent'")->fetchColumn() === 0,
    'No Email rows and no Sent drafts.');
echo "PASS: $checks Meeting note, Canvass and Site Tour checks.\n";
