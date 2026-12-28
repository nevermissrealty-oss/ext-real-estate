<?php

declare(strict_types=1);

use Espo\Core\Api\RequestNull;
use Espo\Core\Application;
use Espo\Core\Exceptions\BadRequest;
use Espo\Modules\EliIndustrialCRM\Api\OpportunityPipelines;
use Espo\Modules\EliIndustrialCRM\Tools\AssistTools;
use Espo\Modules\EliIndustrialCRM\Tools\DealStage;
use Espo\Modules\EliIndustrialCRM\Tools\NaturalQuickLog;

if (PHP_SAPI !== 'cli' || $argc !== 2 || getenv('ELI_PRIVATE_FIXTURE') !== '1') {
    throw new RuntimeException('Use an explicitly designated disposable fixture.');
}
chdir($argv[1]);
require 'bootstrap.php';
$app = new Application();
$container = $app->getContainer();
$config = $container->get('config');
if (!preg_match('/^eli_fixture(?:_[a-z0-9]+)?$/D', (string) $config->get('database.dbname')) ||
    !in_array($config->get('database.host'), ['localhost', '127.0.0.1', '::1'], true)) {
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
$leadSnapshot = static fn (): array => $pdo->query(
    'SELECT id, eli_stage FROM lead WHERE deleted = 0 ORDER BY id'
)->fetchAll(PDO::FETCH_ASSOC);
$before = $snapshot();
$leadsBefore = $leadSnapshot();
$expected = ['Unqualified Leads', 'New leads', 'Qualified Leads', 'Property matching', 'Properties submitted',
    'Property tour completed', 'Listing agreement', 'Closed/Won', 'Lost'];
$txn = $entities->getTransactionManager();
$txn->start();
try {
    $token = bin2hex(random_bytes(4));
    $ownership = ['assignedUserId' => $eli->getId(), 'teamsIds' => [$eli->get('defaultTeamId')]];
    $contact = $entities->createEntity('Contact', ['lastName' => "FAKE Pipeline Contact $token"] + $ownership, ['silent' => true]);
    $lead = $entities->createEntity('Lead', ['lastName' => "FAKE Pipeline Lead $token", 'eliStage' => DealStage::WON] +
        $ownership, ['silent' => true]);
    foreach ([DealStage::TENANT => DealStage::SUBMITTED, DealStage::LANDLORD => 'Marketing'] as $pipeline => $directStage) {
        $submitted = $entities->createEntity('Opportunity', ['name' => "FAKE Direct Stage $pipeline $token",
            'eliPipeline' => $pipeline, 'eliStage' => $directStage] + $ownership, ['silent' => true]);
        $reloaded = $entities->getEntityById('Opportunity', $submitted->getId());
        $check($reloaded->get('eliStage') === $directStage && $reloaded->get('stage') === $directStage,
            "$pipeline can create directly at $directStage.");
    }
    $name = "FAKE Pipeline Opportunity $token";
    $deal = $entities->createEntity('Opportunity', ['name' => $name, 'eliPipeline' => DealStage::TENANT,
        'eliStage' => DealStage::NEW, 'stage' => 'Closed Won'] + $ownership, ['silent' => true]);
    $entities->getRDBRepository('Opportunity')->getRelation($deal, 'contacts')->relate($contact);
    $check($lead->get('eliStage') === DealStage::NEW, 'New Lead starts at New leads despite a supplied stage.');
    $check($deal->get('eliStage') === DealStage::NEW && $deal->get('stage') === DealStage::NEW,
        'Opportunity starts at New leads when New was selected.');
    $factory = $app->getInjectableFactory();
    $assist = $factory->create(AssistTools::class);
    $quickLog = $factory->create(NaturalQuickLog::class);
    $checkBoard = static function (string $target) use ($request, $deal, $check): void {
        $state = $request();
        $rows = array_column($state['deals'], null, 'id');
        $check(($rows[$deal->getId()]['stage'] ?? null) === $target &&
            !in_array($deal->getId(), array_column($state['review'], 'id'), true), "$target appears on the board outside review.");
    };
    $checkBoard(DealStage::NEW);
    $changeDeal = static fn (string $from, string $stage): array =>
        $request(['id' => $deal->getId(), 'pipeline' => DealStage::TENANT] + compact('from', 'stage'));
    $changeLead = static function (string $stage) use ($entities, $lead): void {
        $record = $entities->getEntityById('Lead', $lead->getId());
        $record->set('eliStage', $stage);
        $entities->saveEntity($record, ['silent' => true]);
    };
    $changeDeal(DealStage::NEW, DealStage::SUBMITTED);
    $checkBoard(DealStage::SUBMITTED);
    $changeDeal(DealStage::SUBMITTED, DealStage::NEW);
    $reject(fn () => $changeLead(DealStage::LOST), 'Native Lead save cannot skip the New leads gate.');
    foreach ([
        [DealStage::NEW, DealStage::UNQUALIFIED], [DealStage::UNQUALIFIED, DealStage::NEW],
        ...array_map(null, array_slice($expected, 1, 6), array_slice($expected, 2, 6)),
    ] as [$from, $target]) {
        $check($changeDeal($from, $target)['stage'] === $target &&
            $entities->getEntityById('Opportunity', $deal->getId())->get('eliStage') === $target, "Board move $from to $target.");
        $changeLead($target);
        $check($entities->getEntityById('Lead', $lead->getId())->get('eliStage') === $target, "Lead move $from to $target.");
        $checkBoard($target);
    }
    $reject(fn () => $changeDeal(DealStage::WON, DealStage::LOST), 'A won deal cannot move to Lost.');
    $reject(fn () => $changeLead(DealStage::UNQUALIFIED), 'A closed Lead cannot move back to Unqualified Leads.');
    $other = $entities->createEntity('Opportunity', ['name' => "FAKE Lost Opportunity $token",
        'eliPipeline' => DealStage::LANDLORD] + $ownership, ['silent' => true]);
    $entities->getRDBRepository('Opportunity')->getRelation($other, 'contacts')->relate($contact);
    $existingNote = $entities->createEntity('Note', ['type' => 'Post', 'parentType' => 'Opportunity',
        'parentId' => $other->getId(), 'post' => 'FAKE prior opportunity note'], ['silent' => true]);
    foreach ([[DealStage::LANDLORD_NEW, DealStage::LANDLORD_QUALIFIED], [DealStage::LANDLORD_QUALIFIED, DealStage::LOST]] as [$from, $stage]) {
        $request(['id' => $other->getId(), 'pipeline' => DealStage::LANDLORD] + compact('from', 'stage'));
    }
    $boardRows = array_column($request()['deals'], null, 'id');
    $check(($boardRows[$other->getId()]['stage'] ?? null) === DealStage::LOST &&
        $boardRows[$other->getId()]['canMove'] && !$boardRows[$deal->getId()]['canMove'], 'Lost can move while Closed/Won stays terminal.');
    $check(DealStage::opportunityTransitions()[DealStage::TENANT][DealStage::LOST] === array_slice($expected, 0, -1) &&
        DealStage::TRANSITIONS[DealStage::LOST] === [], 'Lost Opportunities can move to all other columns; Lead rules are unchanged.');
    $move = $request(['id' => $other->getId(), 'pipeline' => DealStage::LANDLORD,
        'from' => DealStage::LOST, 'stage' => 'Marketing']);
    $reopened = $entities->getEntityById('Opportunity', $other->getId());
    $check($move['stage'] === 'Marketing' && $reopened->get('eliStage') === 'Marketing' &&
        $reopened->get('stage') === 'Marketing', 'Board move out of Lost survives reload in both stage fields.');
    $check($entities->getRDBRepository('Opportunity')->getRelation($reopened, 'contacts')->where(['id' => $contact->getId()])->count() === 1 &&
        $entities->getEntityById('Note', $existingNote->getId())->get('post') === 'FAKE prior opportunity note',
        'Reopening preserves the existing contact link and note.');
    $verifyHistory = static function ($opportunity, string $target) use ($entities, $check): void {
        $history = $entities->getRDBRepository('Note')->where(['parentType' => 'Opportunity',
            'parentId' => $opportunity->getId(), 'type' => 'Update'])->find();
        $found = false;
        foreach ($history as $entry) {
            $attributes = $entry->get('data')->attributes ?? null;
            if (($attributes->was->stage ?? null) === 'Closed Lost' && ($attributes->became->stage ?? null) === $target) {
                $found = true;
            }
        }
        $check($found, 'Stream records reopening from Lost to ' . $target . '.');
    };
    $verifyHistory($other, 'Marketing');
    $selectorDeal = $entities->createEntity('Opportunity', ['name' => "FAKE Detail Lost $token",
        'eliPipeline' => DealStage::TENANT] + $ownership, ['silent' => true]);
    foreach ([DealStage::QUALIFIED, DealStage::LOST, DealStage::UNQUALIFIED] as $stage) {
        $selectorDeal = $entities->getEntityById('Opportunity', $selectorDeal->getId());
        $selectorDeal->set('eliStage', $stage);
        $entities->saveEntity($selectorDeal);
        $check($entities->getEntityById('Opportunity', $selectorDeal->getId())->get('eliStage') === $stage,
            "Native stage update to $stage persists.");
    }
    $check($entities->getEntityById('Opportunity', $selectorDeal->getId())->get('eliStage') === DealStage::UNQUALIFIED,
        'Native detail stage saves can reopen Lost.');
    $verifyHistory($selectorDeal, DealStage::UNQUALIFIED);
    $context = $quickLog->context(['contactId' => $contact->getId()]);
    $check((array_column($context['opportunities'], 'stage', 'id')[$deal->getId()] ?? null) === DealStage::WON,
        'Quick Log shows the exact current stage.');
    $result = $assist->run('search', ['scope' => 'opportunity', 'query' => $token, 'status' => DealStage::WON], [], false);
    $check(array_column($result['records'], 'id') === [$deal->getId()], 'Assist can filter exact restored stages.');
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
    foreach (['Opportunity', 'Lead'] as $scope) {
        $field = $metadata->get(['entityDefs', $scope, 'fields', 'eliStage']);
        $check($field['options'] === ($scope === 'Lead' ? $expected : DealStage::opportunityStages()) && $field['default'] === 'New leads', "$scope filter options are ordered and the default is explicit.");
    }
    $pipelines = $metadata->get(['clientDefs', 'Opportunity', 'eliPipelines']);
    $check($pipelines === DealStage::PIPELINES, 'Both boards use the exact ordered columns.');
    $check($metadata->get(['clientDefs', 'Opportunity', 'eliStageTransitions']) === DealStage::opportunityTransitions() &&
        $metadata->get(['clientDefs', 'Lead', 'eliStageTransitions']) === DealStage::TRANSITIONS,
        'Generated move rules are registered without changing Lead.');
    $language = $container->get('language');
    $check($language->translateOption('Closed Lost', 'stage', 'Opportunity') === 'Lost' &&
        $language->translateOption('Lost', 'eliStage', 'Opportunity') === 'Lost', 'Stock and CRM stage labels both display Lost.');
    $check($metadata->get(['entityDefs', 'Opportunity', 'fields', 'stage', 'options']) === array_map([DealStage::class, 'stock'], DealStage::opportunityStages()),
        'Native Opportunity options use current stage keys and Espo closed keys.');
} finally {
    $txn->rollback();
}
$check($snapshot() === $before, 'All pre-existing opportunity stages are unchanged, and synthetic records were rolled back.');
$check($leadSnapshot() === $leadsBefore && !$entities->getEntityById('Contact', $contact->getId()), 'Synthetic Lead and Contact records were rolled back.');
$check((int) $pdo->query('SELECT COUNT(*) FROM email')->fetchColumn() === 0 &&
    (int) $pdo->query("SELECT COUNT(*) FROM eli_approval_draft WHERE status = 'Sent'")->fetchColumn() === 0,
    'No Email rows and no Sent drafts.');
echo "PASS: $checks pipeline stage and cleanup checks.\n";
