<?php

declare(strict_types=1);

use Espo\Core\Application;
use Espo\Core\Utils\Config;
use Espo\ORM\Query\UpdateBuilder;

// Install-stage migration can only be exercised in an explicitly disposable database.
if (PHP_SAPI !== 'cli' || getenv('ELI_PRIVATE_FIXTURE') !== '1' || $argc !== 2) {
    throw new RuntimeException('Use a disposable private fixture and pass its site directory.');
}
chdir($argv[1]);
require 'bootstrap.php';
$app = new Application();
$app->setupSystemUser();
$container = $app->getContainer();
$config = $container->getByClass(Config::class);
if (!preg_match('/^eli_fixture(?:_[a-z0-9]+)?$/D', (string) $config->get('database.dbname'))) {
    throw new RuntimeException('Expected a dedicated fixture database.');
}
if (!in_array($config->get('database.host'), ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('Expected a loopback fixture database.');
}
$em = $container->get('entityManager');
$rows = [
    ['FAKE Warehouse 7 - FAKE Requirement 1', 'Landlord & Seller', 'Negotiation/Review'],
    ['FAKE Warehouse 8 - FAKE Requirement 1', 'Tenant & Buyer', 'Qualified'],
    ['FAKE Warehouse 9 - FAKE Requirement 1', 'Tenant & Buyer', 'Showing'],
];
foreach ($rows as [$name, $pipeline, $stage]) {
    $deal = $em->getRDBRepository('Opportunity')->where(['name' => $name])->findOne();
    if (!$deal || !$em->getRDBRepository('EliFixture')->where(['fixtureKey' => 'Opportunity:' . $deal->getId()])->findOne()) {
        throw new RuntimeException('Seed the registered synthetic opportunity first: ' . $name);
    }
    $query = UpdateBuilder::create()->in('Opportunity')->where(['id' => $deal->getId()])
        ->set(['eliPipeline' => $pipeline, 'eliStage' => $stage])->build();
    $em->getQueryExecutor()->execute($query);
}
// Run the real installer migration, not a substitute mapping in the test.
require __DIR__ . '/../src/scripts/AfterInstall.php';
(new AfterInstall())->run($container);
echo "Prepared and migrated three registered synthetic legacy opportunities.\n";
