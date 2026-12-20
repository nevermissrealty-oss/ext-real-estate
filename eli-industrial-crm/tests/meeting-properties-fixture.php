<?php

declare(strict_types=1);

use Espo\Core\Application;
use Espo\Core\Exceptions\Forbidden;
use Espo\Modules\EliIndustrialCRM\Tools\CalendarMeetings;
use Espo\Modules\EliIndustrialCRM\Tools\MeetingAccess;
use Espo\Modules\EliIndustrialCRM\Tools\MeetingProperties;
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
if (!preg_match('/^eli_fixture(?:_[a-z0-9]+)?$/D', (string) $config->get('database.dbname'))) {
    throw new RuntimeException('Expected a disposable database.');
}
$entities = $container->get('entityManager');
$eli = $entities->getRDBRepository('User')->where(['userName' => 'eli.fixture'])->findOne();
if (!$eli) throw new RuntimeException('Expected the synthetic approver.');
$container->set('user', $eli);
$config->set('eliApproverId', $eli->getId());
$factory = $app->getInjectableFactory();
$properties = $factory->create(MeetingProperties::class);
$records = $factory->create(Records::class);
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new LogicException($message);
    $checks++;
};
$prefix = 'FAKE Meetings ' . bin2hex(random_bytes(4));
$transaction = $entities->getTransactionManager();
$transaction->start();
try {
    $sites = [];
    for ($i = 1; $i <= 3; $i++) {
        $sites[] = $records->save('RealEstateProperty', ['name' => "$prefix Property $i", 'status' => 'Off Market',
            'addressStreet' => "$i $prefix Lane", 'addressCity' => 'Edison', 'addressState' => 'NJ'],
            options: ['silent' => true, PropertyLocation::SAVE_OPTION => true])->getId();
    }
    $meeting = $records->save('Meeting', ['name' => "$prefix Site Tour", 'eliMeetingType' => 'Site Tour',
        'dateStart' => '2026-12-21 14:00:00', 'dateEnd' => '2026-12-21 15:00:00', 'status' => 'Planned'],
        options: ['silent' => true]);
    $meetingId = $meeting->getId();
    $change = static fn (string $action, string $propertyId): array =>
        $properties->change(['meetingId' => $meetingId, 'action' => $action, 'propertyId' => $propertyId]);
    foreach ($sites as $site) $change('add', $site);
    $getIds = static fn (): array => array_column($properties->overview($meetingId)['properties'], 'id');
    $check(count($getIds()) === 3 && !array_diff($sites, $getIds()), 'One meeting is linked to three properties.');
    $check(count($change('add', $sites[0])['properties']) === 3, 'Adding an existing property is idempotent.');
    $link = $properties->propertyMeetings($sites[2])['meetings'][0] ?? null;
    $check($link && $link['id'] === $meetingId && $link['status'] === 'Planned', 'A secondary property sees the meeting in Activities.');
    $change('remove', $sites[1]);
    $check(count($getIds()) === 2 && !in_array($sites[1], $getIds(), true) &&
        !$properties->propertyMeetings($sites[1])['meetings'], 'Removing a property preserves the other links.');

    $legacy = $records->save('Meeting', ['name' => "$prefix Legacy", 'description' => 'FAKE historical description',
        'dateStart' => '2026-12-21 16:00:00', 'dateEnd' => '2026-12-21 17:00:00', 'status' => 'Held'], options: ['silent' => true]);
    // Reproduce a legacy row without using the current after-save hook.
    $entities->getQueryExecutor()->execute($entities->getQueryBuilder()->update()->in('Meeting')->where(['id' => $legacy->getId()])
        ->set(['parentType' => 'RealEstateProperty', 'parentId' => $sites[1], 'eliMeetingType' => null])->build());
    $legacy = $entities->getEntityById('Meeting', $legacy->getId());
    $before = (array) $legacy->getValueMap();
    MeetingProperties::syncLegacy($entities, $legacy);
    MeetingProperties::syncLegacy($entities, $legacy);
    $check((array) $entities->getEntityById('Meeting', $legacy->getId())->getValueMap() === $before,
        'Backfill does not rewrite any Meeting attributes.');
    $check(array_column($properties->overview($legacy->getId())['properties'], 'id') === [$sites[1]] &&
        $properties->propertyMeetings($sites[1])['meetings'][0]['primary'] === true, 'Legacy parent is also a property link.');
    $calendar = $factory->create(CalendarMeetings::class)->list('2026-12-21 00:00:00', '2026-12-22 00:00:00', true);
    $types = array_column($calendar, 'type', 'id');
    $check($types[$meetingId] === 'Site Tour' && $types[$legacy->getId()] === 'General',
        'The calendar type index distinguishes a Site Tour from a legacy General meeting.');
    $ai = $entities->getNewEntity('User')->set(['id' => 'fake-ai', 'userName' => 'ai.fixture', 'type' => 'regular']);
    $access = $factory->createWith(MeetingAccess::class, ['user' => $ai]);
    $denied = $factory->createWith(MeetingProperties::class, ['access' => $access]);
    try {
        $denied->change(['action' => 'add', 'propertyId' => $sites[1], 'meetingId' => $meetingId]);
        throw new LogicException('Ai must not relate meeting properties.');
    } catch (Forbidden) {
        $checks++;
    }
} finally {
    $transaction->rollback();
}
$check(!$entities->getRDBRepository('Meeting')->where(['name*' => "$prefix%"])->count(), 'Synthetic meetings were rolled back.');
echo "PASS: $checks meeting property, calendar and cleanup checks.\n";
