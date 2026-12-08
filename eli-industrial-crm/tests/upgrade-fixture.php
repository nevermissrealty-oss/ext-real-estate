<?php

declare(strict_types=1);

use Espo\Core\Application;
use Espo\Core\Utils\Config;

if (getenv('ELI_PRIVATE_FIXTURE') !== '1' || $argc !== 3 || !in_array($argv[2], ['prepare', 'verify'], true)) {
    throw new RuntimeException('Use prepare or verify with a disposable legacy fixture.');
}

chdir($argv[1]);
require 'bootstrap.php';
$app = new Application();
$app->setupSystemUser();
$container = $app->getContainer();
$config = $container->getByClass(Config::class);
if (!preg_match('/^eli_fixture(?:_[a-z0-9]+)?$/D', $config->get('database.dbname') ?? '')) {
    throw new RuntimeException('Expected a dedicated fixture database.');
}

$em = $container->get('entityManager');
$propertyRepo = $em->getRDBRepository('RealEstateProperty');
$queue = $em->getRDBRepository('RealEstateSendMatchesQueueItem');
$properties = $propertyRepo->where(['addressStreet' => 'FAKE Legacy Industrial Way']);
if ($argv[2] === 'prepare') {
    if ($properties->findOne() || class_exists(\Espo\Modules\EliIndustrialCRM\Binding::class)) {
        throw new RuntimeException('Use a fresh stock extension fixture.');
    }
    $property = $propertyRepo->getNew();
    $property->set(['type' => 'Warehouse', 'addressStreet' => 'FAKE Legacy Industrial Way', 'addressCity' => 'FAKE town']);
    $em->saveEntity($property, ['silent' => true]);
    $item = $queue->getNew();
    $item->set(['propertyId' => $property->getId(), 'isProcessed' => false]);
    $em->saveEntity($item);
    echo "Legacy fixture prepared before companion install.\n";
    exit;
}

$property = $properties->findOne();
if (!$property || $property->get('eliAvailableSf') !== null || $property->get('eliOffering') !== null) {
    throw new RuntimeException('The upgrade lost a property or guessed industrial values.');
}
$item = $queue->where(['propertyId' => $property->getId()])->findOne();
$active = $em->getRDBRepository('ScheduledJob')->where([
    'job' => ['SendPropertyMatches', 'PropertyMatchingUpdate'], 'status' => 'Active',
])->count();
if (!$item || !$item->get('isProcessed') || $active) {
    throw new RuntimeException('Legacy outbound work was left runnable.');
}
echo "Existing property preserved and legacy queue deactivated on upgrade.\n";
