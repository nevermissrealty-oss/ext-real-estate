<?php

declare(strict_types=1);

use Espo\Core\Application;
use Espo\Core\Utils\Config;
use Espo\ORM\EntityManager;

if (PHP_SAPI !== 'cli' || getenv('ELI_PRIVATE_FIXTURE') !== '1' || $argc !== 3 ||
    !preg_match('/^SyntheticSearch[0-9]+$/D', $argv[2])) {
    throw new RuntimeException('Specify an isolated fixture installation and a synthetic search token.');
}
chdir($argv[1]);
require 'bootstrap.php';
$app = new Application();
$app->setupSystemUser();
$container = $app->getContainer();
$config = $container->getByClass(Config::class);
if (!preg_match('/^eli_fixture_[a-z0-9]+$/D', $config->get('database.dbname') ?? '')) {
    throw new RuntimeException('This command requires a dedicated fixture database.');
}
$entities = $container->getByClass(EntityManager::class);
$user = $entities->getRDBRepository('User')->where(['userName' => 'eli.fixture'])->findOne();
$values = ['assignedUserId' => $user->getId(), 'teamsIds' => [$user->get('defaultTeamId')]];
$contact = $entities->getNewEntity('Contact');
$contact->set($values + ['lastName' => $argv[2] . ' Registered']);
$entities->saveEntity($contact, ['silent' => true]);
$registry = $entities->getNewEntity('EliFixture');
$registry->set(['name' => 'Synthetic fixture marker', 'recordType' => 'Contact',
    'recordId' => $contact->getId(), 'fixtureKey' => 'Contact:' . $contact->getId()]);
$entities->saveEntity($registry, ['silent' => true]);
for ($number = 1; $number <= 20; $number++) {
    $requirement = $entities->getNewEntity('RealEstateRequest');
    $requirement->set($values + ['name' => sprintf('Synthetic viewport requirement %02d', $number),
        'eliTransaction' => 'Lease', 'eliMinSf' => 12000, 'eliTowns' => 'Edison', 'status' => 'New']);
    $entities->saveEntity($requirement, ['silent' => true]);
}
