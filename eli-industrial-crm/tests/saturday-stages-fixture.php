<?php

declare(strict_types=1);

use Espo\Core\Api\RequestNull;
use Espo\Core\Application;
use Espo\Core\Exceptions\BadRequest;
use Espo\Modules\EliIndustrialCRM\Api\OpportunityPipelines;
use Espo\Modules\EliIndustrialCRM\Tools\DealStage;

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
if (!$eli) throw new RuntimeException('The synthetic Eli fixture is required.');
$container->set('user', $eli);
$board = $app->getInjectableFactory()->create(OpportunityPipelines::class);
$request = static function (?array $input = null) use ($board): array {
    $response = $board->process(new class($input) extends RequestNull {
        public function __construct(private ?array $input) {}
        public function getMethod(): string { return $this->input === null ? 'GET' : 'POST'; }
        public function getParsedBody(): stdClass { return (object) $this->input; }
    });
    return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
};
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new LogicException($message);
    $checks++;
};
$reject = static function (callable $action, string $message) use ($check): void {
    try {
        $action();
    } catch (BadRequest) {
        $check(true, $message);
        return;
    }
    $check(false, $message);
};
$pdo = $entities->getPDO();
$snapshot = static fn (): array => $pdo->query(
    'SELECT id, eli_pipeline, eli_stage, stage FROM opportunity WHERE deleted = 0 ORDER BY id'
)->fetchAll(PDO::FETCH_ASSOC);
$before = $snapshot();
$txn = $entities->getTransactionManager();
$txn->start();
try {
    $token = bin2hex(random_bytes(4));
    $ownership = ['assignedUserId' => $eli->getId(), 'teamsIds' => [$eli->get('defaultTeamId')]];
    $lead = $entities->createEntity('Lead', ['lastName' => "FAKE Saturday Lead $token"] + $ownership, ['silent' => true]);
    $deal = $entities->createEntity('Opportunity', ['name' => "FAKE Saturday Opportunity $token",
        'eliPipeline' => DealStage::TENANT, 'eliStage' => DealStage::QUALIFIED] + $ownership, ['silent' => true]);
    $check($lead->get('eliStage') === DealStage::NEW, 'New Lead defaults to New leads.');
    $check($deal->get('eliStage') === DealStage::NEW && $deal->get('stage') === 'Prospecting',
        'Opportunity starts at New leads even if an advanced stage was requested.');
    $changeDeal = static fn (string $from, string $stage): array =>
        $request(['id' => $deal->getId(), 'pipeline' => DealStage::TENANT] + compact('from', 'stage'));
    $changeLead = static function (string $stage) use ($entities, $lead): void {
        $record = $entities->getEntityById('Lead', $lead->getId());
        $record->set('eliStage', $stage);
        $entities->saveEntity($record, ['silent' => true]);
    };
    foreach ([
        [DealStage::NEW, DealStage::QUALIFIED], [DealStage::QUALIFIED, DealStage::NEW],
        [DealStage::NEW, DealStage::UNQUALIFIED], [DealStage::UNQUALIFIED, DealStage::NEW],
    ] as [$from, $target]) {
        $check($changeDeal($from, $target)['stage'] === $target &&
            $entities->getEntityById('Opportunity', $deal->getId())->get('eliStage') === $target, "Board move $from to $target.");
        $changeLead($target);
        $check($entities->getEntityById('Lead', $lead->getId())->get('eliStage') === $target, "Lead move $from to $target.");
    }
    $changeDeal(DealStage::NEW, DealStage::QUALIFIED);
    $changeLead(DealStage::QUALIFIED);
    $reject(fn () => $changeDeal(DealStage::QUALIFIED, DealStage::UNQUALIFIED), 'Board rejects direct sideways moves.');
    $reject(fn () => $changeLead(DealStage::UNQUALIFIED), 'Native Lead save rejects direct sideways moves.');
    $direct = $entities->getEntityById('Opportunity', $deal->getId());
    $reject(function () use ($direct, $entities): void {
        $direct->set('eliStage', DealStage::UNQUALIFIED);
        $entities->saveEntity($direct);
    }, 'Native Opportunity save cannot bypass the board transitions.');

    $query = $entities->getQueryBuilder()->update()->in('Opportunity')->where(['id' => $deal->getId()])
        ->set(['eliStage' => 'New Leads'])->build();
    $entities->getQueryExecutor()->execute($query);
    $state = $request();
    $check(in_array($deal->getId(), array_column($state['review'], 'id'), true) &&
        !in_array($deal->getId(), array_column($state['deals'], 'id'), true), 'Legacy capitalization stays in review, not New leads.');
    $legacy = $entities->getEntityById('Opportunity', $deal->getId());
    $reject(function () use ($legacy, $entities): void {
        $legacy->set('eliStage', DealStage::NEW);
        $entities->saveEntity($legacy);
    }, 'Legacy changes need an approved mapping.');
    $metadata = $container->get('metadata');
    $check($metadata->get(['clientDefs', 'Opportunity', 'eliStageTransitions']) === DealStage::TRANSITIONS &&
        $metadata->get(['entityDefs', 'Lead', 'fields', 'eliStage', 'options']) === DealStage::STAGES, 'Generated stages and move rules are registered.');
} finally {
    $txn->rollback();
}
$check($snapshot() === $before, 'All pre-existing opportunity stages are unchanged, and synthetic records were rolled back.');
$check((int) $pdo->query('SELECT COUNT(*) FROM email')->fetchColumn() === 0 &&
    (int) $pdo->query("SELECT COUNT(*) FROM eli_approval_draft WHERE status = 'Sent'")->fetchColumn() === 0,
    'No Email rows and no Sent drafts.');
echo "PASS: $checks Saturday stage and cleanup checks.\n";
