<?php

declare(strict_types=1);

use Espo\Core\Application;
use Espo\Core\Utils\Config;
use Espo\ORM\EntityManager;

if (PHP_SAPI !== 'cli' || getenv('ELI_PRIVATE_FIXTURE') !== '1' || $argc !== 4 ||
    !preg_match('/^[a-f0-9]{17}$/D', $argv[2]) || !str_starts_with($argv[3], 'FAKE ')) {
    throw new RuntimeException('Specify a disposable fixture, a requirement ID, and a synthetic title.');
}
chdir($argv[1]);
require 'bootstrap.php';
$app = new Application();
$app->setupSystemUser();
$container = $app->getContainer();
if (!preg_match('/^eli_fixture_[a-z0-9]+$/D', $container->getByClass(Config::class)->get('database.dbname') ?? '')) {
    throw new RuntimeException('Requires a disposable fixture database.');
}
$entities = $container->getByClass(EntityManager::class);
$requirement = $entities->getRDBRepository('RealEstateRequest')->getById($argv[2]);
if (!$requirement) throw new RuntimeException('Synthetic requirement was not created.');
// Espo generates a name on native create; model the imported title using the local ORM.
$requirement->set('name', $argv[3]);
$entities->saveEntity($requirement, ['silent' => true]);
