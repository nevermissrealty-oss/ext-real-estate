<?php

declare(strict_types=1);

use Espo\Core\Application;
use Espo\Modules\EliIndustrialCRM\Tools\AssistMode;
use Espo\Modules\EliIndustrialCRM\Tools\AssistUsage;

if (PHP_SAPI !== 'cli' || $argc !== 2 || getenv('ELI_PRIVATE_FIXTURE') !== '1') {
    throw new RuntimeException('Use a disposable fixture.');
}
chdir($argv[1]);
require 'bootstrap.php';
$app = new Application();
$container = $app->getContainer();
$config = $container->get('config');
if (!preg_match('/^eli_fixture_[a-z0-9]+$/D', $config->get('database.dbname') ?? '') ||
    !in_array($config->get('database.host'), ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Use a synthetic loopback database.');
}
$entities = $container->get('entityManager');
$pdo = $entities->getPDO();
$users = $entities->getRDBRepository('User');
$eli = $users->where(['userName' => 'eli.fixture'])->findOne();
$broker = $users->where(['userName' => 'broker.fixture'])->findOne();
if (!$eli || !$broker) throw new LogicException('Missing fixture users.');
$config->set('eliApproverId', $eli->getId());
$container->set('user', $eli);
$factory = $app->getInjectableFactory();
$approver = $factory->create(AssistUsage::class);
$other = $factory->createWith(AssistUsage::class, ['user' => $broker]);
foreach (['DAILY_REQUEST_CAP=200', 'USER_DAILY_REQUEST_CAP=25', 'APPROVER_DAILY_REQUEST_CAP=150',
    'DAILY_SPEND_CAP=2', 'MONTHLY_SPEND_CAP=2', 'MONTHLY_REQUEST_CAP=500',
    'INPUT_PER_MILLION=4', 'OUTPUT_PER_MILLION=1.5'] as $setting) putenv('ELI_AI_' . $setting);
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new LogicException($message);
};
$before = $pdo->query('SELECT COUNT(*) FROM eli_assist_usage')->fetchColumn();
$tx = $entities->getTransactionManager();
$tx->start();
try {
    $pdo->exec('DELETE FROM eli_assist_usage');
    $a = $approver->summary(true);
    $b = $other->summary(true);
    $check($a['perUserDailyCap'] === 150 && $a['daily']['requestCap'] === 200, 'Injected approver caps.');
    $check($b['perUserDailyCap'] === 25 && $b['daily']['requestCap'] === 50, 'Non-approver caps.');
    $check($approver->remaining('gemini-stub') === 150, 'Initial display uses estimated billed cost.');
    for ($i = 1; $i <= 150; $i++) {
        $row = $approver->reserve('gemini-stub', AssistMode::LITE, $denial, 4000);
        $check($row !== null, 'Approver log ' . $i . ': ' . ($denial ?? ''));
        $approver->finish($row, ['input' => 1000, 'output' => 120], 1, true);
        $check($approver->remaining('gemini-stub') === 150 - $i, 'Actual quota after log ' . $i);
    }
    $summary = $approver->summary(true);
    $check($summary['daily']['estimatedCost'] > 0.50 && $summary['monthly']['estimatedCost'] < 2,
        'All 150 fit under the shared monthly cap, even above the former daily ceiling.');
    $check($approver->reserve('gemini-stub', AssistMode::LITE, $denial, 4000) === null, 'Log 151 reaches the user ceiling.');
    $pdo->exec("UPDATE eli_assist_usage SET estimated_cost = 0.014,
        started_at = CONCAT(DATE_FORMAT(UTC_DATE(), '%Y-%m-01'), ' 00:00:00')");
    $check($approver->remaining('gemini-stub') === 0 && $other->remaining('gemini-stub') === 0, 'Spend is shared.');
    $check($other->reserve('gemini-stub', AssistMode::LITE, $denial, 4000) === null, 'A spent ledger cannot authorize another request.');
} finally {
    $tx->rollback();
}
$check($pdo->query('SELECT COUNT(*) FROM eli_assist_usage')->fetchColumn() === $before, 'Fixture count restored.');
echo "PASS: 150 consecutive approver Quick Logs, 150/200 vs 25/50, remaining and spend gate.\n";
