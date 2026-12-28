<?php

declare(strict_types=1);

use Espo\Core\Application;
use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeFetch;

if ($argc !== 4 || getenv('ELI_PRIVATE_FIXTURE') !== '1' || !in_array($argv[3], ['pending', 'approved'], true)) {
    throw new RuntimeException('Use only the dedicated disposable mail fixture.');
}
chdir($argv[1]);
require 'bootstrap.php';
$app = new Application();
$app->setupSystemUser();
$container = $app->getContainer();
$config = $container->get('config');
if ($config->get('database.dbname') !== 'eli_fixture_emaildec26' || $config->get('database.host') !== '127.0.0.1') {
    throw new RuntimeException('Wrong mail fixture.');
}
$entities = $container->get('entityManager');
$property = $entities->getEntityById('RealEstateProperty', $argv[2]);
if (!$property || !str_starts_with($property->get('name'), 'FAKE Mail ')) throw new RuntimeException('Expected synthetic property.');
$eli = $entities->getEntityById('User', $config->get('eliApproverId'));
$key = 'record-mail-intake-' . $property->getId();
$sender = 'fixture-listing@example.invalid';
$now = gmdate('Y-m-d H:i:s');
$allowlist = $entities->getRDBRepository('EliIntakeAllowlist')->where(['stateKey' => 'sender-allowlist-v1'])->findOne();
if (!$allowlist) {
    $entities->createEntity('EliIntakeAllowlist', ['stateKey' => 'sender-allowlist-v1', 'senders' => [$sender]], ['silent' => true]);
} else {
    $allowlist->set('senders', array_values(array_unique([...($allowlist->get('senders') ?? []), $sender])));
    $entities->saveEntity($allowlist, ['silent' => true]);
}
$message = $entities->getRDBRepository('EliIntakeMessage')->where(['sourceKey' => $key])->findOne() ??
    $entities->createEntity('EliIntakeMessage', ['sourceKey' => $key, 'messageId' => $key,
        'name' => 'FAKE Received mail', 'inboxKey' => 'outlook:' . EmailIntakeFetch::owner($eli, $config->get('cryptKey')),
        'sender' => $sender, 'subject' => 'FAKE Allowlisted intake', 'body' => '<p>FAKE approved intake body</p>',
        'fetchedAt' => $now], ['silent' => true]);
$item = $entities->getRDBRepository('EliIntakeItem')->where(['itemKey' => $key])->findOne() ??
    $entities->getNewEntity('EliIntakeItem');
$item->set(['name' => 'FAKE Pending intake', 'itemKey' => $key, 'sourceId' => $message->getId(),
    'sourceMessageId' => $key, 'sender' => $sender, 'status' => $argv[3] === 'approved' ? 'Approved' : 'Pending',
    'approvedPropertyId' => $property->getId(), 'decidedAt' => $now, 'revision' => 1,
    'expiresAt' => gmdate('Y-m-d H:i:s', time() + 86400)]);
$entities->saveEntity($item, ['silent' => true]);
