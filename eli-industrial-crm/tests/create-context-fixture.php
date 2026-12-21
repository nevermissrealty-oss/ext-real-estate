<?php

declare(strict_types=1);

use Espo\Core\Api\RequestNull;
use Espo\Core\Application;
use Espo\Core\Exceptions\BadRequest;
use Espo\Modules\EliIndustrialCRM\Api\OpportunityPipelines;
use Espo\Modules\EliIndustrialCRM\Tools\CreateContext;
use Espo\Modules\EliIndustrialCRM\Tools\Matching;
use Espo\Modules\EliIndustrialCRM\Tools\PropertyLocation;

if (PHP_SAPI !== 'cli' || $argc !== 2 || getenv('ELI_PRIVATE_FIXTURE') !== '1') {
    throw new RuntimeException('Use a disposable fixture.');
}
chdir($argv[1]);
require 'bootstrap.php';
$app = new Application();
$container = $app->getContainer();
$config = $container->get('config');
if (!preg_match('/^eli_fixture_[a-z0-9]+$/D', (string) $config->get('database.dbname')) ||
    !in_array($config->get('database.host'), ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('Use a loopback synthetic database.');
}
$entities = $container->get('entityManager');
$users = $entities->getRDBRepository('User');
$eli = $users->where(['userName' => 'eli.fixture'])->findOne();
$admin = $users->where(['userName' => 'admin'])->findOne();
if (!$eli?->get('defaultTeamId') || !$admin?->isAdmin()) throw new RuntimeException('Missing synthetic role fixtures.');
$container->set('user', $admin);
$config->set('eliApproverId', $eli->getId());
$checks = 0;
$check = static function (bool $condition, string $description) use (&$checks): void {
    if (!$condition) throw new LogicException($description);
    $checks++;
};
$factory = $app->getInjectableFactory();
$matching = $factory->create(Matching::class);
$context = $factory->create(CreateContext::class);
$pdo = $entities->getPDO();
$tables = ['account', 'contact', 'real_estate_request', 'real_estate_property', 'opportunity', 'eli_conversion'];
$snapshot = static fn () => array_map(
    static fn ($table) => $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(), $tables
);
$before = $snapshot();
$tx = $entities->getTransactionManager();
$tx->start();
try {
    $token = bin2hex(random_bytes(5));
    $owned = ['assignedUserId' => $eli->getId(), 'teamsIds' => [$eli->get('defaultTeamId')]];
    $account = $entities->createEntity('Account', ['name' => "FAKE Company $token"] + $owned, ['silent' => true]);
    $contact = $entities->createEntity('Contact', ['lastName' => "FAKE Contact $token", 'accountId' => $account->getId()] + $owned,
        ['silent' => true]);
    $entities->getRDBRepository('Contact')->getRelation($contact, 'accounts')->relate($account);
    $request = $entities->createEntity('RealEstateRequest', ['name' => "FAKE Requirement $token", 'contactId' => $contact->getId(),
        'eliTransaction' => 'Lease', 'eliTowns' => 'Edison', 'eliMinSf' => 40000] + $owned, ['silent' => true]);
    $property = $entities->createEntity('RealEstateProperty', ['name' => "FAKE Property $token", 'addressCity' => 'Edison',
        'addressState' => 'NJ', 'status' => 'Available', 'eliOffering' => 'Lease', 'eliAvailableSf' => 65000] + $owned,
        ['silent' => true, PropertyLocation::SAVE_OPTION => true]);
    $requestId = $request->getId();
    $propertyId = $property->getId();
    $check(in_array($propertyId, array_column($matching->find($requestId)['matches'], 'id'), true), 'Synthetic property matches.');
    $defaults = $matching->conversionDefaults($requestId, $propertyId)['attributes'];
    $check($defaults['requestId'] === $requestId && $defaults['propertyId'] === $propertyId &&
        $defaults['contactsIds'] === [$contact->getId()] && $defaults['accountId'] === $account->getId() &&
        $defaults['assignedUserId'] === $eli->getId() && $defaults['eliStage'] === 'New leads' &&
        $defaults['eliPipeline'] === 'Tenant & Buyer Representation' && str_contains($defaults['name'], 'FAKE Property'), 'All matcher defaults are resolved.');
    $check($context->opportunity($account)['contactsIds'] === [$contact->getId()], 'A sole company contact is included.');
    $fromContact = $context->defaults('Opportunity', 'Contact', $contact->getId());
    $check($fromContact['contactsIds'] === [$contact->getId()] && $fromContact['accountId'] === $account->getId() &&
        $fromContact['assignedUserId'] === $eli->getId(), 'Contact opportunities preserve the contact, company and assignment.');
    $fromRequest = $context->defaults('Opportunity', 'RealEstateRequest', $requestId);
    $check($fromRequest['requestId'] === $requestId && $fromRequest['contactsIds'] === [$contact->getId()],
        'Requirement opportunities retain the linked contact.');
    $newRequest = $context->defaults('RealEstateRequest', 'Contact', $contact->getId());
    $check($newRequest['contactId'] === $contact->getId() && $newRequest['eliCompanyId'] === $account->getId() &&
        $newRequest['assignedUserId'] === $eli->getId() && str_ends_with($newRequest['name'], 'Requirement'),
        'Creating a requirement from Contact carries contact, company, name and assignment.');
    $direct = $context->defaults('Opportunity', '', '');
    $check($direct['name'] === 'New opportunity' && $direct['eliStage'] === 'New leads' &&
        $direct['assignedUserId'] === $eli->getId(), 'Board create is prefilled even without a source.');
    try {
        $matching->convert($requestId, $propertyId, ' ');
        $check(false, 'Blank name must fail.');
    } catch (BadRequest) {
        $check(true, 'Blank name is rejected.');
    }
    $dealId = $matching->convert($requestId, $propertyId, "FAKE Reviewed $token")['id'];
    $deal = $entities->getEntityById('Opportunity', $dealId);
    $check($deal->get('name') === "FAKE Reviewed $token" && $deal->get('assignedUserId') === $eli->getId() &&
        $deal->get('requestId') === $requestId && $deal->get('propertyId') === $propertyId &&
        $deal->get('accountId') === $account->getId(), 'Save persists the reviewed name and links.');
    $check($entities->getRDBRepository('Opportunity')->getRelation($deal, 'contacts')->where(['id' => $contact->getId()])->count() === 1,
        'The contact relation is persisted.');
    $check($matching->convert($requestId, $propertyId) === ['id' => $dealId, 'replayed' => true] &&
        $matching->conversionDefaults($requestId, $propertyId)['id'] === $dealId &&
        $entities->getRDBRepository('Opportunity')->where(['requestId' => $requestId, 'propertyId' => $propertyId])->count() === 1,
        'Repeating save or opening review cannot create duplicates.');
    $board = $factory->create(OpportunityPipelines::class)->process(new class extends RequestNull {
        public function getMethod(): string { return 'GET'; }
    });
    $data = json_decode((string) $board->getBody(), true, flags: JSON_THROW_ON_ERROR);
    $check(in_array($dealId, array_column($data['deals'], 'id'), true) &&
        $entities->getRDBRepository('RealEstateRequest')->getRelation($request, 'opportunities')->where(['id' => $dealId])->count() === 1,
        'The linked opportunity appears on the board and the requirement relation.');
} finally {
    $tx->rollback();
}
$check($before === $snapshot(), 'All synthetic records rolled back.');
$check((int) $pdo->query('SELECT COUNT(*) FROM email')->fetchColumn() === 0 &&
    (int) $pdo->query("SELECT COUNT(*) FROM eli_approval_draft WHERE status = 'Sent'")->fetchColumn() === 0, 'No Email or Sent draft.');
echo "PASS: $checks create-from-context fixture checks.\n";
