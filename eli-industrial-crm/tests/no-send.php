<?php

declare(strict_types=1);

use Espo\Core\Application;
use Espo\Core\Job\Job\Data;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\SmtpParams;
use Espo\Modules\RealEstate\Jobs\SendPropertyMatches;
use Espo\Modules\RealEstate\Tools\Matches\Jobs\SendPropertyMatches as PropertyProducer;
use Espo\Modules\RealEstate\Tools\Matches\Jobs\SendRequestMatches as RequestProducer;

if (getenv('ELI_PRIVATE_FIXTURE') !== '1' || $argc !== 2) {
    throw new RuntimeException('Use the outbound-blocked disposable fixture only.');
}

chdir($argv[1]);
require 'bootstrap.php';
$app = new Application();
$app->setupSystemUser();
$factory = $app->getContainer()->get('injectableFactory');
$sender = $factory->create(EmailSender::class);
try {
    // The factory must reject even a caller supplying its own SMTP settings.
    // Do not call send even if the binding is unexpectedly missing.
    $sender->withSmtpParams(SmtpParams::fromArray(['server' => '127.0.0.1', 'port' => 1]));
    throw new RuntimeException('An outbound transport was constructed.');
} catch (SendingError $error) {
    if (!str_contains($error->getMessage(), 'Phase 1')) {
        throw $error;
    }
}
echo "Core SMTP transport creation denied.\n";

$em = $app->getContainer()->get('entityManager');
$repo = $em->getRDBRepository('RealEstateSendMatchesQueueItem');
$candidate = $repo->getNew();
$candidate->set(['isProcessed' => false]);
$em->saveEntity($candidate);
try {
    $factory->create(SendPropertyMatches::class)->run();
    $factory->create(PropertyProducer::class)->run(Data::create());
    $factory->create(RequestProducer::class)->run(Data::create());
    if ($repo->getById($candidate->getId())->get('isProcessed')) {
        throw new RuntimeException('The legacy worker processed a queued item.');
    }
} finally {
    $repo->deleteFromDb($candidate->getId());
}
echo "Legacy matching worker and queued producers disabled.\n";
