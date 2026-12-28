<?php

declare(strict_types=1);

use Espo\Core\Api\RequestNull;
use Espo\Core\Acl;
use Espo\Core\Application;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\ConflictSilent;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\Exceptions\DuplicateConflict;
use Espo\Core\Record\ServiceFactory;
use Espo\Modules\EliIndustrialCRM\Api\OpportunityPipelines;
use Espo\Modules\EliIndustrialCRM\Hooks\EliNote\RelatedStreams;
use Espo\Modules\EliIndustrialCRM\Tools\CreateContext;
use Espo\Modules\EliIndustrialCRM\Tools\Matching;
use Espo\Modules\EliIndustrialCRM\Tools\PropertyLocation;
use Espo\Modules\EliIndustrialCRM\Tools\QuickLog;
use Espo\Modules\EliIndustrialCRM\Tools\Records;
use Espo\Modules\EliIndustrialCRM\Tools\Showings;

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
$tables = ['account', 'contact', 'real_estate_request', 'real_estate_property', 'opportunity', 'eli_conversion', 'meeting', 'eli_note', 'note'];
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
        'addressStreet' => '10 FAKE Lease Way',
        'addressState' => 'NJ', 'status' => 'Available', 'eliOffering' => 'Lease', 'eliAvailableSf' => 65000,
        'accountId' => $account->getId()] + $owned,
        ['silent' => true, PropertyLocation::SAVE_OPTION => true]);
    $reverseIds = [];
    foreach ([null, 'Completed', 'Canceled', 'Lost'] as $status) {
        $record = $entities->createEntity('RealEstateRequest', ['name' => "FAKE Reverse $token " . ($status ?? 'blank'),
            'status' => $status, 'eliTransaction' => 'Lease', 'eliTowns' => '', 'eliMinSf' => 40000] + $owned);
        $reverseIds[$status ?? 'blank'] = $record->getId();
    }
    $reverse = $matching->findRequirements($property->getId());
    $check(in_array($reverseIds['blank'], array_column($reverse['matches'], 'id'), true),
        'Reverse matching includes a fitting requirement with blank status and blank town.');
    $check(!array_intersect(array_column([...$reverse['matches'], ...$reverse['rejected']], 'id'),
        array_intersect_key($reverseIds, array_flip(['Completed', 'Canceled', 'Lost']))),
        'Terminal requirements are absent from every reverse group.');
    $lookalike = $entities->createEntity('RealEstateProperty', ['name' => "FAKE Property $token", 'addressCity' => 'Dayton',
        'addressStreet' => '20 FAKE Sale Way', 'addressState' => 'NJ', 'status' => 'Available', 'eliOffering' => 'Sale',
        'eliAvailableSf' => 10000, 'eliSaleTotal' => 1950000, 'eliSaleBasis' => 'USD total'] + $owned,
        ['silent' => true, PropertyLocation::SAVE_OPTION => true]);
    $requestId = $request->getId();
    $propertyId = $property->getId();
    $results = $matching->find($requestId);
    $matches = array_column($results['matches'], null, 'id');
    $rejected = array_column($results['rejected'], null, 'id');
    $check(($matches[$propertyId]['street'] ?? '') === '10 FAKE Lease Way' &&
        ($rejected[$lookalike->getId()]['street'] ?? '') === '20 FAKE Sale Way',
        'Same-name lease and sale records are distinguished by ID, location and fit.');
    $defaults = $matching->conversionDefaults($requestId, $propertyId)['attributes'];
    $check($defaults['requestId'] === $requestId && $defaults['propertyId'] === $propertyId &&
        $defaults['contactsIds'] === [$contact->getId()] && $defaults['accountId'] === $account->getId() &&
        $defaults['assignedUserId'] === $eli->getId() && $defaults['eliStage'] === 'Property matching' &&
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
    foreach ([$fromContact, $fromRequest, $direct,
        $context->defaults('Opportunity', 'Account', $account->getId()),
        $context->defaults('Opportunity', 'RealEstateProperty', $propertyId)] as $attributes) {
        $check($attributes['eliStage'] === 'New leads', 'Non-matcher create forms still prefill New leads.');
        $manual = $entities->createEntity('Opportunity', ['name' => "FAKE Manual $token", 'eliStage' => 'Property matching'] +
            $attributes + $owned, ['silent' => true]);
        $check($manual->get('eliStage') === 'Property matching' && $manual->get('stage') === 'Property matching',
            'Non-matcher saves retain the selected starting stage.');
    }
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
    $check($deal->get('eliStage') === 'Property matching' && $deal->get('stage') === 'Property matching',
        'Matcher save starts in Property matching in both stage fields.');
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
    $onBoard = array_column($data['deals'], 'stage', 'id');
    $onRequirement = $entities->getRDBRepository('RealEstateRequest')->getRelation($request, 'opportunities')
        ->where(['id' => $dealId])->findOne();
    $check(($onBoard[$dealId] ?? null) === 'Property matching' && $onRequirement?->get('eliStage') === 'Property matching',
        'The linked opportunity appears in the Property matching board column and on the Requirement panel.');
    $unlinked = $entities->createEntity('RealEstateRequest', ['name' => "FAKE Wayne $token",
        'eliTransaction' => 'Lease', 'eliTowns' => 'Edison', 'eliMinSf' => 40000] + $owned);
    $check($matching->conversionDefaults($unlinked->getId(), $propertyId)['needsParty'] &&
        !$entities->getEntityById('RealEstateRequest', $unlinked->getId())->get('contactId'),
        'Opening and abandoning an unlinked matcher review does not change the requirement.');
    $unblocked = $matching->convert($unlinked->getId(), $propertyId, "FAKE Wayne deal $token",
        (object) ['type' => 'Contact', 'id' => $contact->getId()]);
    $check($entities->getEntityById('RealEstateRequest', $unlinked->getId())->get('contactId') === $contact->getId() &&
        $entities->getEntityById('Opportunity', $unblocked['id'])->get('eliStage') === 'Property matching',
        'Confirming the contact saves the link and matcher opportunity.');
    $hiddenAcl = new class($container->get('aclManager'), $admin) extends Acl {
        public string $hiddenId;
        public function checkEntityRead(\Espo\ORM\Entity $entity): bool
        {
            return $entity->getId() !== $this->hiddenId && parent::checkEntityRead($entity);
        }
    };
    $hidden = $entities->createEntity('Contact', ['lastName' => "FAKE Hidden $token"] + $owned);
    $hiddenAcl->hiddenId = $hidden->getId();
    $limitedContext = $factory->createWith(CreateContext::class, ['acl' => $hiddenAcl]);
    $limitedMatch = $factory->createWith(Matching::class, ['context' => $limitedContext]);
    foreach (['Contact' => $contact->getId(), 'Account' => $account->getId()] as $type => $id) {
        $blocked = $entities->createEntity('RealEstateRequest', ['name' => "FAKE Wayne $type $token",
            'contactId' => $hidden->getId(), 'eliTransaction' => 'Lease', 'eliTowns' => 'Edison', 'eliMinSf' => 40000] + $owned);
        $options = $limitedMatch->conversionDefaults($blocked->getId(), $propertyId)['partyOptions'];
        $check($options === [['type' => 'Contact', 'replace' => true], ['type' => 'Account', 'replace' => false]],
            'An unreadable contact offers replacement and a separate company link without exposing its identity.');
        $party = (object) ['type' => $type, 'id' => $id];
        if ($type === 'Contact') {
            try {
                $limitedMatch->convert($blocked->getId(), $propertyId, null, $party);
                $check(false, 'Replacement requires confirmation.');
            } catch (BadRequest) {
                $check(true, 'Unconfirmed replacement is blocked.');
            }
            $party->confirmReplace = true;
        }
        $limitedMatch->convert($blocked->getId(), $propertyId, null, $party);
        $after = $entities->getEntityById('RealEstateRequest', $blocked->getId());
        $check($after->get($type === 'Contact' ? 'contactId' : 'eliCompanyId') === $id &&
            ($type === 'Contact' || $after->get('contactId') === $hidden->getId()),
            'Confirmed replacement or linking the other record type unblocks conversion.');
    }
    $companyDefaults = $context->defaults('RealEstateRequest', 'Account', $account->getId());
    $check($companyDefaults['contactId'] === $contact->getId() && $companyDefaults['eliCompanyId'] === $account->getId(),
        'Company requirement prefills its sole contact and company.');
    $showings = $factory->create(Showings::class);
    $showingDefaults = $context->defaults('Meeting', 'Opportunity', $dealId);
    $check($showingDefaults['propertyId'] === $propertyId && $showingDefaults['opportunityId'] === $dealId &&
        $showingDefaults['contactId'] === $contact->getId() && $showingDefaults['assignedUserId'] === $admin->getId(),
        'Showing defaults carry the opportunity, property, contact, and current user.');
    $propertyDeal = $entities->createEntity('Opportunity', ['name' => "FAKE Property showing context $token",
        'propertyId' => $lookalike->getId(), 'contactsIds' => [$contact->getId()]] + $owned, ['silent' => true]);
    $propertyDefaults = $context->defaults('Meeting', 'RealEstateProperty', $lookalike->getId());
    $check($propertyDefaults['propertyId'] === $lookalike->getId() &&
        $propertyDefaults['opportunityId'] === $propertyDeal->getId() && $propertyDefaults['contactId'] === $contact->getId() &&
        $propertyDefaults['assignedUserId'] === $admin->getId(), 'Property showing carries its sole readable opportunity and contact.');
    $showing = $showings->create(['propertyId' => $propertyId, 'opportunityId' => $dealId,
        'name' => "FAKE Showing $token", 'start' => '2028-01-04T15:00:00Z', 'end' => '2028-01-04T15:30:00Z']);
    $meeting = $entities->getEntityById('Meeting', $showing['showingId']);
    $check($meeting->get('assignedUserId') === $admin->getId() && $meeting->get('name') === "FAKE Showing $token" &&
        $meeting->get('eliRequirementId') === $requestId && $meeting->get('eliOpportunityId') === $dealId &&
        $entities->getRDBRepository('Meeting')->getRelation($meeting, 'contacts')->where(['id' => $contact->getId()])->count() === 1,
        'Showing inherits its known requirement, contact, opportunity and assigned user.');
    $standalone = $showings->create(['propertyId' => $propertyId, 'requirementId' => $requestId,
        'start' => '2028-01-05T15:00:00Z', 'end' => '2028-01-05T15:30:00Z']);
    $requirementShowings = array_column($showings->forRecord('RealEstateRequest', $requestId), 'id');
    $check(in_array($standalone['showingId'], $requirementShowings, true) &&
        count(array_keys($requirementShowings, $meeting->getId(), true)) === 1,
        'Requirement Showings includes standalone links and deduplicates opportunity-linked showings.');
    $dealProperties = $showings->connectedProperties('Opportunity', $dealId);
    $companyProperties = $showings->connectedProperties('Account', $account->getId());
    $check($dealProperties === $companyProperties && $dealProperties[0]['id'] === $propertyId &&
        $dealProperties[0]['eliAvailableSf'] === 65000 && $dealProperties[0]['addressCity'] === 'Edison',
        'Company and Opportunity Properties expose the connected property and its readable specs.');
    $check(count(array_keys(array_column($showings->propertyPeople($propertyId), 'id'), $contact->getId(), true)) === 1,
        'Property People deduplicates a contact linked via Showings and Opportunity.');
    $meeting->set(['status' => 'Held', 'eliOutcome' => 'FAKE fit review']);
    $entities->saveEntity($meeting);
    foreach (['Contact' => $contact->getId(), 'RealEstateProperty' => $propertyId] as $scope => $recordId) {
        $row = array_column($showings->forRecord($scope, $recordId), null, 'id')[$meeting->getId()];
        $check($row['status'] === 'Held' && $row['outcome'] === 'FAKE fit review' &&
            $row['people'][0]['id'] === $contact->getId(), 'Held showing reloads on ' . $scope . '.');
    }
    $properties = array_column($showings->contactProperties($contact->getId()), null, 'id');
    $check(in_array('Showing', $properties[$propertyId]['links'], true) && in_array('Opportunity', $properties[$propertyId]['links'], true),
        'Contact property results combine related showings and opportunities without duplicating the property.');
    $note = $entities->createEntity('EliNote', ['name' => "FAKE Note $token", 'body' => 'FAKE talked about Division',
        'contactId' => $contact->getId(), 'propertyId' => $propertyId, 'opportunityId' => $dealId] + $owned);
    $check($entities->getRDBRepository('Opportunity')->getRelation($entities->getEntityById('Opportunity', $dealId), 'eliWorkingNotes')
        ->where(['id' => $note->getId()])->count() === 1, 'Opportunity working note is navigable from both sides.');
    $streams = $entities->getRDBRepository('Note')->where(['relatedType' => 'EliNote', 'relatedId' => $note->getId()])->find();
    $parents = [];
    foreach ($streams as $row) $parents[$row->get('parentType')] = $row->get('parentId');
    $check(($parents['Contact'] ?? null) === $contact->getId() && ($parents['RealEstateProperty'] ?? null) === $propertyId,
        'A single Working Note is visible in both record streams.');
    $check($entities->getRDBRepository('Contact')->getRelation($contact, 'eliWorkingNotes')->findOne()?->get('body') ===
        'FAKE talked about Division', 'The related note carries its readable body.');
    $note->set('propertyId', $lookalike->getId());
    $entities->saveEntity($note);
    $noteStreams = static fn () => $entities->getRDBRepository('Note')->where(['relatedType' => 'EliNote', 'relatedId' => $note->getId()]);
    $check($noteStreams()->where(['parentId' => $propertyId])->count() === 0 &&
        $noteStreams()->where(['parentId' => $lookalike->getId()])->count() === 1, 'Relink removes the old stream entry.');
    $properties = array_column($showings->contactProperties($contact->getId()), null, 'id');
    $check(in_array('Working note', $properties[$lookalike->getId()]['links'], true), 'Contact Properties includes note-linked properties.');
    $entities->removeEntity($note);
    $check($noteStreams()->count() === 0, 'Deleting the working note removes both projections.');
    $restrictedAcl = new class($container->get('aclManager'), $admin) extends Acl {
        public function checkEntityRead(\Espo\ORM\Entity $entity): bool
        {
            return $entity->getEntityType() !== 'RealEstateProperty' && parent::checkEntityRead($entity);
        }
    };
    $restrictedNote = $entities->getNewEntity('EliNote');
    $restrictedNote->set(['id' => $token, 'contactId' => $contact->getId(), 'propertyId' => $propertyId]);
    (new RelatedStreams($entities, $restrictedAcl, $admin))->afterSave($restrictedNote);
    $restrictedParents = $entities->getRDBRepository('Note')->where([
        'relatedType' => 'EliNote', 'relatedId' => $restrictedNote->getId(),
    ])->find();
    $check(array_column($restrictedParents->getValueMapList(), 'parentType') === ['Contact'],
        'An unreadable property gets no Stream projection for a linked note.');
    $serviceFactory = $factory->create(ServiceFactory::class);
    $propertyService = $serviceFactory->create('RealEstateProperty');
    $duplicate = (object) (['name' => "FAKE Duplicate $token", 'addressCity' => 'Edison',
        'addressStreet' => '10 FAKE Lease Way', 'addressState' => 'NJ', 'eliOffering' => 'Lease'] + $owned);
    foreach (['10 FAKE Lease Way', '10 fake, lease way.'] as $street) {
        $duplicate->addressStreet = $street;
        try {
            $propertyService->create(clone $duplicate);
            $check(false, 'Duplicate must require confirmation.');
        } catch (DuplicateConflict $conflict) {
            $check(array_column($conflict->getDuplicates()->getValueMapList(), 'id') === [$propertyId],
                'The warning links the existing property.');
        }
    }
    $confirmed = $propertyService->create(clone $duplicate, CreateParams::create()->withSkipDuplicateCheck())->getEntity();
    $check($confirmed->getId() !== $propertyId, 'Create anyway saves a separate property.');
    $duplicate->addressCity = 'Dayton';
    $check($propertyService->create(clone $duplicate)->getEntity()->get('addressCity') === 'Dayton',
        'The same street in a different town is allowed.');
    $contactService = $serviceFactory->create('Contact');
    $contactDuplicate = (object) (['lastName' => "FAKE Identical $token", 'emailAddress' => "dup-$token@example.invalid",
        'phoneNumber' => '+17325550132'] + $owned);
    $existing = $contactService->create(clone $contactDuplicate)->getEntity();
    try {
        $contactService->create(clone $contactDuplicate);
        $check(false, 'Matching contact must warn.');
    } catch (DuplicateConflict $conflict) {
        $check(in_array($existing->getId(), array_column($conflict->getDuplicates()->getValueMapList(), 'id'), true),
            'The contact warning links the existing name and contact details.');
    }
    $warns = static function (callable $action, string $scope, string $id) use ($check): void {
        try {
            $action();
            $check(false, "$scope bypassed the duplicate guard.");
        } catch (ConflictSilent $error) {
            $warning = json_decode($error->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $check($warning['scope'] === $scope && in_array($id, array_column($warning['list'], 'id'), true),
                "$scope warning links the existing record.");
        }
    };
    $requestForParty = $entities->createEntity('RealEstateRequest', ['name' => "FAKE matcher duplicate $token"] + $owned);
    $forContact = (object) ['type' => 'Contact', 'name' => strtolower($existing->get('lastName')) . '.'];
    $forCompany = (object) ['type' => 'Account', 'name' => $account->get('name')];
    $warns(fn () => $context->linkRequirementParty($requestForParty, $forContact), 'Contact', $existing->getId());
    $warns(fn () => $context->linkRequirementParty($requestForParty, $forCompany), 'Account', $account->getId());
    $warns(fn () => $context->linkRequirementParty($requestForParty, (object) ['type' => 'Contact',
        'name' => "FAKE Different Name $token", 'emailAddress' => strtoupper($contactDuplicate->emailAddress)]),
        'Contact', $existing->getId());
    $forContact->confirmDuplicate = true;
    $context->linkRequirementParty($requestForParty, $forContact);
    $check($requestForParty->get('contactId') && $requestForParty->get('contactId') !== $existing->getId(),
        'Matcher create-anyway links a new contact and preserves the original.');
    $quickLog = $factory->createWith(QuickLog::class, [
        'user' => $eli, 'records' => $factory->createWith(Records::class, ['user' => $eli]),
    ]);
    $quickContact = ['lastName' => $existing->get('lastName'), 'companyId' => $account->getId(), 'role' => 'Broker'];
    $quickProperty = ['name' => "FAKE Quick Log $token", 'street' => '10 fake, lease way.', 'city' => 'Edison', 'state' => 'nj'];
    $warns(fn () => $quickLog->createContact($quickContact), 'Contact', $existing->getId());
    $warns(fn () => $quickLog->createContact(['lastName' => "FAKE Different Phone Name $token",
        'phoneNumber' => $contactDuplicate->phoneNumber] + $quickContact), 'Contact', $existing->getId());
    $warns(fn () => $quickLog->createProperty($quickProperty), 'RealEstateProperty', $propertyId);
    $created = $quickLog->createProperty($quickProperty + ['confirmDuplicates' => ['RealEstateProperty' => true]]);
    $check($created['id'] !== $propertyId, 'Quick Log create-anyway saves a separate property.');
    $dealService = $serviceFactory->create('Opportunity');
    $duplicateDeal = (object) (['name' => "FAKE Same Pair $token", 'requestId' => $requestId,
        'propertyId' => $propertyId, 'accountId' => $account->getId(), 'closeDate' => '2028-01-01',
        'eliPipeline' => 'Tenant & Buyer Representation'] + $owned);
    try {
        $dealService->create(clone $duplicateDeal);
        $check(false, 'Panel duplicate Opportunity must require confirmation.');
    } catch (DuplicateConflict $conflict) {
        $check(in_array($dealId, array_column($conflict->getDuplicates()->getValueMapList(), 'id'), true),
            'Panel duplicate Opportunity warning links the existing pair.');
    }
    $separateDeal = $dealService->create($duplicateDeal, CreateParams::create()->withSkipDuplicateCheck())->getEntity();
    $check($separateDeal->getId() !== $dealId, 'Panel create-anyway saves a separate Opportunity.');
} catch (\Espo\Core\FieldValidation\Exceptions\ValidationError $error) {
    throw new RuntimeException('Unexpected fixture validation: ' . $error->getBody(), previous: $error);
} finally {
    $tx->rollback();
}
$check($before === $snapshot(), 'All synthetic records rolled back.');
$check((int) $pdo->query('SELECT COUNT(*) FROM email')->fetchColumn() === 0 &&
    (int) $pdo->query("SELECT COUNT(*) FROM eli_approval_draft WHERE status = 'Sent'")->fetchColumn() === 0, 'No Email or Sent draft.');
echo "PASS: $checks create-from-context fixture checks.\n";
