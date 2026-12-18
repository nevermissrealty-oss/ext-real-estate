<?php

declare(strict_types=1);

use Espo\Core\Application;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\PasswordHash;
use Espo\ORM\EntityManager;

if (PHP_SAPI !== 'cli' || getenv('ELI_PRIVATE_FIXTURE') !== '1' || $argc !== 2) {
    throw new RuntimeException('Run this only for an explicitly designated private fixture.');
}

chdir($argv[1]);
require 'bootstrap.php';
$app = new Application();
$app->setupSystemUser();
$container = $app->getContainer();
$em = $container->getByClass(EntityManager::class);
$settings = $container->getByClass(\Espo\Core\Utils\Config::class);
if (!preg_match('/^eli_fixture(?:_[a-z0-9]+)?$/D', $settings->get('database.dbname') ?? '') ||
    !class_exists(\Espo\Modules\EliIndustrialCRM\Binding::class)) {
    throw new RuntimeException('The Eli extension and dedicated fixture database are required.');
}

$users = [
    'eli.fixture' => getenv('ELI_APPROVER_PASSWORD'),
    'broker.fixture' => getenv('ELI_BROKER_PASSWORD'),
    'reviewer.fixture' => getenv('ELI_BROKER_PASSWORD'),
];
foreach ($users as $password) {
    if (!$password || strlen($password) < 16) {
        throw new RuntimeException('Set random ELI_APPROVER_PASSWORD and ELI_BROKER_PASSWORD values (at least 16 characters).');
    }
}

$level = static fn (string $visibility): object => (object) [
    'create' => 'yes', 'read' => $visibility, 'edit' => $visibility,
    'delete' => 'no', 'stream' => $visibility,
];
$scopes = ['Calendar' => true, 'Activities' => true];
foreach (['RealEstateProperty', 'RealEstateRequest', 'EliListing', 'EliLease', 'EliQuickActivity', 'Contact', 'Account', 'Opportunity', 'Meeting', 'Document'] as $scope) {
    $scopes[$scope] = $level('team');
}
foreach (['Task', 'EliNote'] as $scope) {
    $scopes[$scope] = $level('own');
}
foreach (['Email', 'EmailAccount', 'InboundEmail', 'Campaign', 'ScheduledJob', 'Webhook', 'Portal'] as $scope) {
    $scopes[$scope] = false;
}

$team = $em->getRDBRepository('Team')->where(['name' => 'FAKE Industrial CRE'])->findOne() ?? $em->getNewEntity('Team');
$team->set('name', 'FAKE Industrial CRE');
$em->saveEntity($team);
$factory = $container->get('injectableFactory');
$writer = $factory->create(ConfigWriter::class);
$writer->set('eliFixtureTeamId', $team->getId());
$writer->set('timeZone', 'America/New_York');
$setTimeZone = static function (string $id) use ($em): void {
    $preferences = $em->getEntityById('Preferences', $id);
    $preferences->set('timeZone', 'America/New_York');
    $em->saveEntity($preferences);
};
$hasher = $factory->create(PasswordHash::class);
foreach ($users as $username => $password) {
    $isEli = $username === 'eli.fixture';
    $isReviewer = $username === 'reviewer.fixture';
    $roleName = $isEli ? 'FAKE CRE Approver' : ($isReviewer ? 'FAKE CRE Reviewer' : 'FAKE CRE Broker');
    $role = $em->getRDBRepository('Role')->where(['name' => $roleName])->findOne() ?? $em->getNewEntity('Role');
    $fieldData = [];
    if (!$isEli) {
        foreach (['Amount', 'Rate', 'Basis', 'Term', 'Side'] as $field) {
            $fieldData["eliCommission$field"] = (object) ['read' => 'no', 'edit' => 'no'];
        }
    }
    $role->set([
        'name' => $roleName, 'assignmentPermission' => 'team', 'userPermission' => 'team',
        'data' => (object) $scopes, 'fieldData' => (object) ['Opportunity' => (object) $fieldData],
    ]);
    $em->saveEntity($role);
    $user = $em->getRDBRepository('User')->where(['userName' => $username])->findOne() ?? $em->getNewEntity('User');
    $user->set([
        'userName' => $username, 'firstName' => 'FAKE', 'lastName' => $isEli ? 'Eli Approver' : 'CRE Broker',
        'type' => 'regular', 'isActive' => true, 'defaultTeamId' => $team->getId(),
        'password' => $hasher->hash($password),
    ]);
    $em->saveEntity($user);
    $setTimeZone($user->getId());
    $repo = $em->getRDBRepository('User');
    $repo->getRelation($user, 'teams')->relateById($team->getId());
    $repo->getRelation($user, 'roles')->relateById($role->getId());
    if ($isReviewer) {
        $writer->set('eliOperationsReviewerRoleId', $role->getId());
    }
    if ($isEli) {
        $writer->set('eliApproverId', $user->getId());
    }
}
$admin = $em->getRDBRepository('User')->where(['userName' => 'admin'])->findOne();
if ($admin) {
    $admin->set('defaultTeamId', $team->getId());
    $em->saveEntity($admin);
    $setTimeZone($admin->getId());
    $em->getRDBRepository('User')->getRelation($admin, 'teams')->relateById($team->getId());
}
$writer->save();
echo "Private fixture roles created.\n";
