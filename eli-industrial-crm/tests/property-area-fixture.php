<?php

declare(strict_types=1);

use Espo\Core\Application;
use Espo\Core\Exceptions\BadRequest;
use Espo\Modules\EliIndustrialCRM\Tools\AssistTools;
use Espo\Modules\EliIndustrialCRM\Tools\Matching;
use Espo\Modules\EliIndustrialCRM\Tools\PropertyLocation;
use Espo\Modules\EliIndustrialCRM\Tools\PropertySheet;
use Espo\Modules\EliIndustrialCRM\Tools\QuickLog;
use Espo\Modules\EliIndustrialCRM\Tools\ReportPdf;
use Espo\Modules\EliIndustrialCRM\Tools\SpreadsheetImport;

if (PHP_SAPI !== 'cli' || $argc !== 2 || getenv('ELI_PRIVATE_FIXTURE') !== '1') {
    throw new RuntimeException('Use a disposable loopback fixture.');
}
chdir($argv[1]);
require 'bootstrap.php';
$app = new Application();
$container = $app->getContainer();
$config = $container->get('config');
if (!preg_match('/^eli_fixture_[a-z0-9]+$/D', (string) $config->get('database.dbname')) ||
    !in_array($config->get('database.host'), ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Use a synthetic database.');
}
$db = $container->get('entityManager');
$eli = $db->getRDBRepository('User')->where(['userName' => 'eli.fixture'])->findOne();
if (!$eli || !$eli->get('defaultTeamId')) throw new RuntimeException('Missing fixture approver.');
$container->set('user', $eli);
$config->set('eliApproverId', $eli->getId());
putenv('ELI_SPREADSHEET_IMPORT_ENABLED=1');
$factory = $app->getInjectableFactory();
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new LogicException($message);
};
$token = bin2hex(random_bytes(4));
$owned = ['assignedUserId' => $eli->getId(), 'teamsIds' => [$eli->get('defaultTeamId')]];
$options = ['silent' => true, PropertyLocation::SAVE_OPTION => true];
$new = fn (array $data) => $db->createEntity('RealEstateProperty', $data + [
    'name' => "FAKE Office Area $token", 'addressCity' => 'Edison', 'addressState' => 'NJ',
    'eliOffering' => 'Lease', 'status' => 'Available', 'eliAvailableSf' => 12000,
] + $owned, $options);
$reload = fn ($property) => $db->getEntityById('RealEstateProperty', $property->getId());
$tx = $db->getTransactionManager();
$tx->start();
try {
    $derived = $new(['addressStreet' => '91 Test Area Ave', 'officeSf' => 2000, 'warehouseSf' => 18000]);
    $check($reload($derived)->get('eliBuildingSf') === 20000, 'Both parts fill blank total on create.');
    $conflict = $new(['addressStreet' => '92 Test Area Ave', 'eliBuildingSf' => 24000, 'officeSf' => 0, 'warehouseSf' => 22000]);
    $conflict = $reload($conflict);
    $check($conflict->get('officeSf') === 0 && $conflict->get('warehouseSf') === 22000 &&
        $conflict->get('eliBuildingSf') === 24000, 'A conflicting total and both splits are saved, including zero.');
    $one = $new(['addressStreet' => '93 Test Area Ave', 'officeSf' => 1500]);
    $check($reload($one)->get('eliBuildingSf') === null, 'One split leaves a blank total.');
    $one->set('warehouseSf', 7500);
    $db->saveEntity($one, $options);
    $check($reload($one)->get('eliBuildingSf') === 9000, 'Second split fills blank total on edit.');
    $stale = $new(['addressStreet' => '95 Test Area Ave']);
    $otherEditor = $reload($stale);
    $otherEditor->set('eliBuildingSf', 25000);
    $db->saveEntity($otherEditor, $options);
    $stale->set(['officeSf' => 2000, 'warehouseSf' => 22000]);
    $db->saveEntity($stale, $options);
    $check($reload($stale)->get('eliBuildingSf') === 25000, 'An earlier snapshot cannot replace a total another save recorded.');
    $legacy = $new(['addressStreet' => '94 Test Area Ave', 'eliBuildingSf' => 30000]);
    $legacy->set('description', 'FAKE unchanged split test');
    $db->saveEntity($legacy, $options);
    $legacy = $reload($legacy);
    $check($legacy->get('officeSf') === null && $legacy->get('warehouseSf') === null &&
        $legacy->get('eliBuildingSf') === 30000, 'Records without splits stay blank after save and reload.');
    foreach (['officeSf' => 'Office SF', 'warehouseSf' => 'Warehouse SF'] as $field => $label) {
        try {
            $new([$field => -1]);
            $check(false, "$label must reject negatives.");
        } catch (BadRequest $error) {
            $check(str_contains($error->getMessage(), "$label must be a non-negative"), 'Plain validation message.');
        }
    }

    $sheet = $factory->create(PropertySheet::class)->data($derived->getId());
    $specs = array_column($sheet['specs'], 1, 0);
    $check(($specs['Office SF'] ?? '') === '2,000 SF' && ($specs['Warehouse SF'] ?? '') === '18,000 SF',
        'The property sheet exposes both sizes.');
    $check(str_starts_with($factory->create(ReportPdf::class)->sheets([$sheet]), '%PDF-'),
        'The property sheet renders as PDF.');
    $search = $factory->create(QuickLog::class)->search('property', '91 Test Area Ave');
    $check(str_contains($search[0]['buildingArea'] ?? '', 'Warehouse SF: 18,000'), 'Quick Log exposes the split.');
    $assist = $factory->create(AssistTools::class)->run('search', ['scope' => 'property', 'query' => '91 Test Area Ave'], [], false);
    $check(($assist['records'][0]['facts']['Office SF'] ?? null) === '2000', 'Assist exposes the split.');
    $requirement = $db->createEntity('RealEstateRequest', [
        'name' => "FAKE Area Requirement $token", 'eliTowns' => 'Edison', 'eliTransaction' => 'Lease', 'eliMinSf' => 13000,
    ] + $owned, ['silent' => true]);
    $results = $factory->create(Matching::class)->find($requirement->getId());
    $rejected = array_column($results['rejected'], null, 'id');
    $check(isset($rejected[$derived->getId()]['buildingArea']), 'Matcher shows splits without treating them as available SF.');

    $import = $factory->create(SpreadsheetImport::class);
    $data = ['kind' => 'properties', 'file' => 'areas.csv', 'decisions' => [2 => 'update'],
        'contents' => "Property Name,Address,City,State,Office SF,Warehouse SF,Available SF\n"
            . "$token,92 Test Area Ave,Edison,NJ,4000,20000,13000\n"];
    $preview = $import->preview($data);
    $fields = array_column($preview['rows'][0]['changes'], 'field');
    $check(!array_intersect($fields, ['officeSf', 'warehouseSf']) && in_array('eliAvailableSf', $fields, true),
        'Spreadsheet updates preserve established splits, including zero.');
    $data['contents'] = "Property Name,Address,City,State,Office SF,Warehouse SF\n"
        . $legacy->get('name') . ",94 Test Area Ave,Edison,NJ,1000,28000\n";
    $preview = $import->preview($data);
    $check(str_contains(implode(' ', $preview['rows'][0]['warnings']), '29,000 SF) does not equal Total Building SF (30,000 SF)'),
        'Spreadsheet preview shows the conflicting sum.');
    $import->apply($data + ['confirmed' => true] + array_intersect_key($preview,
        array_fill_keys(['token', 'reviewId', 'expires'], true)));
    $legacy = $reload($legacy);
    $check($legacy->get('officeSf') === 1000 && $legacy->get('warehouseSf') === 28000 &&
        $legacy->get('eliBuildingSf') === 30000, 'Spreadsheet fills blank splits and keeps the total.');
} finally {
    $tx->rollback();
}
echo "PASS: Property splits, validation, matcher, Quick Log, Assist, spec sheet, and blank-only import.\n";
