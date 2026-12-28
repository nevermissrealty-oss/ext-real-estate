<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\Entities\Note;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class NaturalQuickLog
{
    private const ACTIVITY = 'EliQuickActivity';
    private const PROPERTY = 'RealEstateProperty';
    private const TYPES = ['Call', 'Email', 'Showing', 'Text', 'Note'];
    private const INTEREST = ['', 'Interested', 'Not Interested', 'Under Consideration'];
    private const SCOPES = ['contact' => 'Contact', 'client' => 'Contact', 'property' => self::PROPERTY, 'company' => 'Account'];

    public function __construct(private EntityManager $entities, private Records $records, private User $user,
        private Acl $acl, private Config $config, private Fixtures $fixtures, private QuickLog $manual,
        private QuickLogLanguage $language) {}

    public function available(): array
    {
        return $this->acl->checkScope(self::ACTIVITY, 'create') ? $this->language->availability() :
            ['available' => false, 'message' => 'Your role cannot create Quick Log activity.'];
    }

    public function preview(array $input): array
    {
        if (!$this->acl->checkScope(self::ACTIVITY, 'create')) throw new Forbidden();
        $sentence = $this->text($input, 'original', 1500);
        if (trim($sentence) === '') throw new BadRequest('Enter a short activity sentence.');
        $today = $this->date($input, 'today', true);
        $local = QuickLogEvidence::brokerCall($sentence, $today);
        $result = $local ? ['facts' => $local, 'model' => 'local', 'ambiguous' => false] : $this->language->parse($sentence, $today);
        if (!isset($result['facts'])) return $result;
        $facts = $result['facts'];
        $facts['availableSf'] = QuickLogEvidence::availableSf($sentence);
        $links = $this->reviewLinks($facts);
        $key = bin2hex(random_bytes(16));
        $unresolved = array_keys(array_filter($links, static fn ($link) => in_array($link['state'], ['none', 'ambiguous'], true)));
        return ['available' => true, 'remaining' => $this->language->availability()['remaining'] ?? null,
            'facts' => $facts, 'links' => $links, 'key' => $key, 'model' => $result['model'],
            'unresolved' => $unresolved, 'proof' => $this->proof($key, $sentence, $unresolved)];
    }

    private function reviewLinks(array $facts): array
    {
        $links = [];
        foreach (self::SCOPES as $kind => $scope) {
            $query = $facts[$kind] ?? '';
            if ($kind === 'company' && $query === '') $query = $facts['clientCompany'] ?? '';
            if ($kind === 'property') $query = ($facts['street'] ?? '') ?: $query;
            if (in_array($kind, ['contact', 'client'], true)) $query = QuickLogEvidence::person($query);
            $canRead = $this->acl->checkScope($scope, 'read') && $this->acl->checkField($scope, 'name') &&
                ($kind !== 'property' || $this->acl->checkField($scope, 'address'));
            $choices = $query !== '' && $canRead ? $this->manual->search($kind, $query, wholeTokens: true) : [];
            $exact = array_values(array_filter($choices, fn (array $row) => $this->exact($kind, $query, $row)));
            if ($kind === 'property' && count($exact) > 1 && count($choices) < 20 && !empty($facts['town'])) {
                $street = QuickLogEvidence::normalize($query, true);
                $full = array_values(array_filter($exact, static function (array $row) use ($facts, $street): bool {
                    if (QuickLogEvidence::normalize($row['street'], true) !== $street) return false;
                    foreach (['town', 'state', 'zip'] as $field) {
                        if (!empty($facts[$field]) && QuickLogEvidence::normalize($facts[$field]) !==
                            QuickLogEvidence::normalize($row[$field])) return false;
                    }
                    return true;
                }));
                if (count($full) === 1) $exact = $full;
            }
            $certain = count($exact) === 1 &&
                (!in_array($kind, ['contact', 'client'], true) || str_contains($query, ' ') || count($choices) === 1);
            $links[$kind] = ['query' => $query, 'choices' => $choices,
                'selected' => $certain ? $exact[0]['id'] : '',
                'state' => $certain ? 'certain' : ($choices ? 'ambiguous' : ($query !== '' ? 'none' : 'blank'))];
        }

        return $links;
    }

    public function context(array $input): array
    {
        $contact = $this->linked($input, 'client', 'Contact') ?? $this->linked($input, 'contact', 'Contact');
        $property = $this->linked($input, 'property', self::PROPERTY);
        $company = null;
        if ($contact && $this->acl->checkField('Contact', 'account') && $this->acl->checkScope('Account', 'read') &&
            $this->acl->checkField('Account', 'name')) {
            $id = $contact->get('accountId');
            $candidate = $id ? $this->entities->getEntityById('Account', $id) : null;
            if ($candidate && $this->acl->checkEntityRead($candidate)) $company = $this->choice($candidate);
        }
        $deal = ($input['opportunityId'] ?? '') === '__none' ? null : $this->linked($input, 'opportunity', 'Opportunity');
        $opportunities = $this->opportunities($contact, $property);
        $suggestedOpportunityId = count($opportunities) === 1 && $opportunities[0]['certain'] ?
            $opportunities[0]['id'] : '';
        if (!$deal && $suggestedOpportunityId && ($input['opportunityId'] ?? '') !== '__none') {
            $deal = $this->records->read('Opportunity', $opportunities[0]['id']);
        }
        return ['requirements' => $this->requirements($contact, $deal), 'suggestedOpportunityId' => $suggestedOpportunityId,
            'company' => $company, 'availableSf' => $property && $this->acl->checkField(self::PROPERTY, 'eliAvailableSf') &&
                $this->acl->checkField(self::PROPERTY, 'eliAvailableSf', 'edit') && $this->acl->checkEntityEdit($property) ?
                ['current' => $property->get('eliAvailableSf')] : null, 'status' => $property && $this->acl->checkField(self::PROPERTY, 'status') ?
            $property->get('status') : null, 'opportunities' => $opportunities];
    }

    public function save(array $input): array
    {
        foreach (['newContact', 'newClient', 'newCompany', 'newProperty', 'requirement', 'availableSfChange'] as $field) {
            if (($input[$field] ?? null) instanceof \stdClass) $input[$field] = (array) $input[$field];
            if (isset($input[$field]) && !is_array($input[$field])) throw new BadRequest('Review the proposed changes.');
        }
        $original = $this->text($input, 'original', 1500);
        $key = $this->text($input, 'key', 32);
        $unresolved = $input['unresolved'] ?? [];
        if (!is_array($unresolved) || !array_is_list($unresolved) ||
            !hash_equals($this->proof($key, $original, $unresolved), $this->text($input, 'proof', 64)) ||
            !preg_match('/^[a-f0-9]{32}$/D', $key)) {
            throw new BadRequest('Open a new Quick Log preview.');
        }
        $noLink = is_array($input['noLink'] ?? null) ? $input['noLink'] : [];
        foreach ($unresolved as $kind) {
            $create = 'new' . ucfirst($kind);
            if (empty($input[$kind . 'Id']) && !is_array($input[$create] ?? null) && !in_array($kind, $noLink, true)) {
                throw new BadRequest('Choose a matching record or explicitly select None.');
            }
        }
        return $this->saveActivity($input, $this->user->getId() . ':nl:' . $key, $original);
    }

    public function saveManual(array $input): array
    {
        $key = $this->text($input, 'submissionKey', 36);
        if (empty($input['contactId']) && empty($input['propertyId'])) {
            throw new BadRequest('Add who or what this was about before saving.');
        }
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $key)) throw new BadRequest('Open a new manual Quick Log form.');
        $fields = array_intersect_key($input, array_flip(['date', 'interestStatus', 'notes', 'contactId',
            'propertyId', 'opportunityId', 'requirementId', 'followUp']));
        $fields['type'] = $input['communicationType'] ?? 'Showing';
        $fields['interest'] = $input['interestStatus'] ?? '';
        $fields['task'] = ($fields['followUp'] ?? '') !== '';
        $result = $this->saveActivity($fields, $this->user->getId() . ':' . $key, null);
        return $result + ['customer' => $result['links']['contact']['name'] ?? 'Contact',
            'property' => $result['links']['property']['name'] ?? 'Property'];
    }

    public function recent(): ?array
    {
        $id = $this->user->getId();
        $repo = $this->entities->getRDBRepository(self::ACTIVITY);
        foreach ($repo->where(['assignedUserId' => $id, 'eliLoggedAt>' => time() - 86400])
            ->order('eliLoggedAt', 'DESC')->limit(0, 20)->find() as $row) {
            if (str_starts_with((string) $row->get('submissionKey'), $id . ':') && $this->acl->checkEntityEdit($row)) {
                return $this->result($row);
            }
        }
        return null;
    }

    private function saveActivity(array $input, string $submission, ?string $original): array
    {
        return $this->transaction(function () use ($input, $original, $submission): array {
            $activity = $this->findActivity(['submissionKey' => $submission], true);
            if ($activity) {
                if ($original === null && !$activity->get('deleted')) {
                    $fields = ['date' => 'loggedOn', 'type' => 'communicationType', 'interest' => 'interestStatus',
                        'notes' => 'notes', 'contactId' => 'contactId', 'propertyId' => 'propertyId',
                        'opportunityId' => 'opportunityId', 'requirementId' => 'requirementId', 'followUp' => 'followUpOn'];
                    foreach ($fields as $inputKey => $attribute) {
                        if (($input[$inputKey] ?? '') !== (string) $activity->get($attribute)) {
                            throw new Conflict('This save already completed. Open the saved activity to review it.');
                        }
                    }
                }
                return $this->result($activity);
            }
            $effects = [];
            $values = $this->values($input, $effects, true);
            $this->writeAccess(self::ACTIVITY, 'create', array_keys($values));
            $activity = $this->create(self::ACTIVITY, $values + ['originalWording' => $original,
                'submissionKey' => $submission, 'eliLoggedAt' => time(),
                'quickLogEffects' => json_encode($effects, JSON_THROW_ON_ERROR)]);
            $this->writeStream($activity);
            return $this->result($activity);
        });
    }

    public function edit(array $input): array
    {
        return $this->transaction(function () use ($input): array {
            $activity = $this->ownedActivity($input);
            $this->version($activity, $input);
            $effects = [];
            $values = $this->values($input, $effects, false);
            $this->writeAccess(self::ACTIVITY, 'edit', array_keys($values), $activity);
            $this->removeStream($activity);
            $activity->set($values);
            $this->entities->saveEntity($activity, ['silent' => true]);
            $this->writeStream($activity);
            return $this->result($activity);
        });
    }

    public function undo(array $input): array
    {
        return $this->transaction(function () use ($input): array {
            $activity = $this->ownedActivity($input, true);
            if ($activity->get('deleted')) return ['undone' => true];
            $this->version($activity, $input);
            if (!$this->acl->checkEntityEdit($activity)) throw new Forbidden();
            $effects = json_decode($activity->get('quickLogEffects') ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $remove = [$activity->getId() => $activity];
            foreach (array_reverse($effects) as $effect) {
                $record = $this->entities->getRDBRepository($effect['scope'])->forUpdate()
                    ->where(['id' => $effect['id']])->findOne();
                if (!$record || !$this->acl->checkEntityEdit($record) ||
                    $this->snapshot($record, array_keys($effect['after'])) !== $effect['after']) {
                    throw new Conflict('A related record changed after this save. Review it before undoing.');
                }
                if (array_key_exists('before', $effect)) {
                    $this->writeAccess($effect['scope'], 'edit', array_keys($effect['before']), $record);
                    $record->set($effect['before']);
                    $this->entities->saveEntity($record, ['silent' => true]);
                } else {
                    $remove[$record->getId()] = $record;
                }
            }
            $this->removeStream($activity);
            $this->fixtures->assertNoRetainedReferences($remove);
            foreach ($remove as $record) $this->entities->removeEntity($record, ['silent' => true]);
            return ['undone' => true];
        });
    }

    private function values(array $input, array &$effects, bool $create): array
    {
        $confirmed = (array) ($input['confirmDuplicates'] ?? []);
        $date = $this->date($input, 'date', true);
        $type = $this->option($input, 'type', self::TYPES);
        $interest = $this->option($input, 'interest', self::INTEREST);
        $follow = $this->date($input, 'followUp', false);
        $contact = $this->linked($input, 'contact', 'Contact');
        $client = $this->linked($input, 'client', 'Contact');
        $company = $this->linked($input, 'company', 'Account');
        $property = $this->linked($input, 'property', self::PROPERTY);
        $opportunity = $this->linked($input, 'opportunity', 'Opportunity');
        if ($opportunity && !in_array($opportunity->getId(),
            array_column($this->opportunities($client ?? $contact, $property), 'id'), true)) {
            throw new BadRequest('Choose an opportunity linked to this contact or property.');
        }
        if ($create && is_array($input['newCompany'] ?? null)) {
            $name = trim($this->text($input['newCompany'], 'name', 150));
            if ($company || $name === '') throw new BadRequest('Enter a name for the new company or select an existing company.');
            $company = $this->createdEffect('Account', ['name' => $name], $effects, $confirmed['Account'] ?? false);
        }
        if ($create) {
            $contactCompany = ($input['companyForClientOnly'] ?? false) === true ? null : $company;
            $contact = $this->createPerson($contact, $input['newContact'] ?? null, $contactCompany, $effects, $confirmed);
            $newClient = $input['newClient'] ?? null;
            $clientCompany = null;
            if (is_array($newClient) && ($name = trim($this->text($newClient, 'company', 150))) !== '') {
                $normalized = QuickLogEvidence::normalize($name);
                if ($company && QuickLogEvidence::normalize($company->get('name')) === $normalized) {
                    $clientCompany = $company;
                } else {
                    $matches = array_values(array_filter($this->manual->search('company', $name, wholeTokens: true),
                        static fn (array $row) => QuickLogEvidence::normalize($row['name']) === $normalized));
                    if (count($matches) !== 1) {
                        throw new BadRequest('Choose or add the client company in Box 2, or clear Client company.');
                    }
                    $clientCompany = $this->records->read('Account', $matches[0]['id']);
                }
            }
            $client = $this->createPerson($client, $newClient, $clientCompany, $effects, $confirmed);
        }
        if ($contact && $client && $contact->getId() === $client->getId()) {
            throw new BadRequest('Choose separate records for the person contacted and the client, or leave one unlinked.');
        }
        if ($create && !$property && is_array($input['newProperty'] ?? null)) {
            $new = $input['newProperty'];
            $street = trim($this->text($new, 'street', 250));
            $town = trim($this->text($new, 'town', 100));
            if ($street === '' || $town === '') throw new BadRequest('Enter a street and town for the new property.');
            $deal = $this->option($new, 'dealType', ['', 'Sale', 'Lease', 'Both']);
            $basis = $this->option($new, 'priceBasis', ['', 'USD total', 'USD/SF', 'USD/SF/year', 'USD/month', 'USD/year']);
            $price = $this->number($new, 'price');
            if ($price !== null && $basis === '') throw new BadRequest('Choose a price basis or leave price Missing.');
            $values = ['name' => $street, 'addressStreet' => $street, 'addressCity' => $town,
                'addressState' => $this->text($new, 'state', 50) ?: null,
                'addressPostalCode' => $this->text($new, 'zip', 12) ?: null,
                'status' => $this->option($new, 'status', ['', 'Available', 'Leased', 'Sold', 'Off Market']) ?: null,
                'eliOffering' => $deal ?: null, 'type' => match ($deal) {'Sale' => 'Sale', 'Lease' => 'Rent', default => null},
                'eliAvailableSf' => $this->number($new, 'size', true), 'eliDocks' => $this->number($new, 'docks', true),
                'eliClearHeight' => $this->number($new, 'ceiling'), 'eliDriveIns' => $this->number($new, 'driveIns', true)];
            if ($price !== null) {
                $priceFields = match ($basis) {
                    'USD total' => ['eliSaleTotal' => $price, 'eliSaleBasis' => $basis],
                    'USD/SF' => ['eliSalePerSf' => $price, 'eliSaleBasis' => $basis],
                    default => ['eliAskingRent' => $price, 'eliRentBasis' => $basis],
                };
                $values += $priceFields;
            }
            if ($values['addressState'] === null) throw new BadRequest('Enter the state for the new property.');
            $property = $this->createdEffect(self::PROPERTY, $values, $effects,
                $confirmed[self::PROPERTY] ?? false);
        }
        if ($create && !empty($input['status'])) {
            if (!$property || !in_array($input['status'], ['Leased', 'Off Market'], true)) {
                throw new BadRequest('Select a property and choose Leased or Off Market.');
            }
            $property = $this->entities->getRDBRepository(self::PROPERTY)->forUpdate()
                ->where(['id' => $property->getId()])->findOne();
            if (!$property || $property->get('status') !== 'Available') {
                throw new Conflict('The Property is no longer Available. Review its status before saving.');
            }
            $this->writeAccess(self::PROPERTY, 'edit', ['status'], $property);
            $property->set('status', $input['status']);
            $this->entities->saveEntity($property, ['silent' => true]);
            $effects[] = ['scope' => self::PROPERTY, 'id' => $property->getId(),
                'before' => ['status' => 'Available'], 'after' => ['status' => $input['status']]];
        }
        if ($create && is_array($input['availableSfChange'] ?? null)) {
            $change = $input['availableSfChange'];
            $area = $this->number($change, 'value', true);
            if (!$property || !$area || $area > 20000000 || !array_key_exists('current', $change)) {
                throw new BadRequest('Select a Property and enter a valid available SF.');
            }
            $property = $this->entities->getRDBRepository(self::PROPERTY)->forUpdate()->where(['id' => $property->getId()])->findOne();
            if (!$property || (string) $property->get('eliAvailableSf') !== (string) $change['current']) {
                throw new Conflict('Available SF changed. Review the current value before saving.');
            }
            $this->writeAccess(self::PROPERTY, 'edit', ['eliAvailableSf'], $property);
            $before = $this->snapshot($property, ['eliAvailableSf']);
            $property->set('eliAvailableSf', $area);
            $this->entities->saveEntity($property, ['silent' => true]);
            $effects[] = ['scope' => self::PROPERTY, 'id' => $property->getId(), 'before' => $before,
                'after' => $this->snapshot($property, ['eliAvailableSf'])];
        }
        $requirement = $this->linked($input, 'requirement', 'RealEstateRequest');
        if ($create && is_array($input['requirement'] ?? null)) {
            if ($requirement) throw new BadRequest('Choose an existing requirement or create one.');
            $new = $input['requirement'];
            $requirement = $this->createdEffect('RealEstateRequest', [
                'name' => trim($this->text($new, 'name', 150)) ?: 'Requirement — ' . ($contact?->get('name') ?: $date),
                'contactId' => ($client ?? $contact)?->getId(), 'eliCompanyId' => $company?->getId(),
                'eliMinSf' => $this->number($new, 'size', true), 'eliTowns' => $this->text($new, 'town', 100) ?: null,
                'eliDocks' => $this->number($new, 'docks', true), 'eliClearHeight' => $this->number($new, 'ceiling'),
                'eliDriveIns' => $this->number($new, 'driveIns', true),
                'eliTransaction' => $this->option($new, 'dealType', ['', 'Buy', 'Lease']) ?: null,
                'type' => null, 'propertyType' => null,
            ], $effects);
        }
        $notes = $this->text($input, 'notes', 10000);
        if ((!$contact && !$client && !$company && !$property && !$opportunity && !$requirement &&
            ($input['confirmUnlinked'] ?? false) !== true) || (trim($notes) === '' && trim($this->text($input, 'pros', 1500)) === '' && trim($this->text($input, 'cons', 1500)) === '')) {
            throw new BadRequest('Add who or what this was about before saving.');
        }
        foreach (['pros' => 'Pros', 'cons' => 'Cons'] as $key => $label) {
            $piece = trim($this->text($input, $key, 1500));
            if ($piece !== '') $notes = trim($notes . "\n\n$date · $label: $piece");
        }
        if ($create && ($input['task'] ?? false) === true) {
            if ($follow === '') throw new BadRequest('Choose a follow-up date.');
            $parent = $opportunity ?? $requirement ?? $property ?? $client ?? $contact;
            $this->createdEffect('Task', ['name' => trim($this->text($input, 'followUpTitle', 150)) ?:
                'Follow up — ' . ($parent?->get('name') ?: $date),
                'status' => 'Not Started', 'dateEndDate' => $follow, 'parentId' => $parent?->getId(),
                'parentType' => $parent?->getEntityType()], $effects);
        }
        return ['name' => "$type — $date", 'loggedOn' => $date, 'communicationType' => $type,
            'interestStatus' => $interest ?: null, 'followUpOn' => $follow ?: null,
            'notes' => $notes, 'contactId' => $contact?->getId(),
            'propertyId' => $property?->getId(), 'requirementId' => $requirement?->getId(), 'opportunityId' => $opportunity?->getId(), 'companyId' => $company?->getId()] +
            (array_key_exists('clientId', $input) || $client ? ['clientId' => $client?->getId()] : []);
    }


    private function createPerson(?Entity $person, ?array $new, ?Entity $company, array &$effects, array $confirmed): ?Entity
    {
        if ($new === null) return $person;
        $last = trim($this->text($new, 'lastName', 100));
        if ($person || $last === '') throw new BadRequest('Choose an existing contact or enter a name for the new one.');
        $person = $this->createdEffect('Contact', ['firstName' => $this->text($new, 'firstName', 100),
            'lastName' => $last, 'accountId' => $company?->getId(),
            'eliRole' => $this->option($new, 'role', ['Prospect', 'Tenant', 'Landlord', 'Broker'])] +
            $this->records->contactDetails($new), $effects, $confirmed['Contact'] ?? false);
        if ($company) $this->entities->getRDBRepository('Contact')->getRelation($person, 'accounts')->relateById($company->getId());
        return $person;
    }

    private function opportunities(?Entity $contact, ?Entity $property): array
    {
        if ((!$contact && !$property) || !$this->acl->checkScope('Opportunity', 'read')) return [];
        if (!$this->acl->checkField('Opportunity', 'name')) return [];
        $rows = [];
        foreach ($this->records->visible('Opportunity') as $deal) {
            $sameProperty = $property && $this->acl->checkField('Opportunity', 'property') &&
                $deal->get('propertyId') === $property->getId();
            $sameContact = $contact && $this->acl->checkField('Opportunity', 'contacts') &&
                $this->entities->getRDBRepository('Opportunity')->getRelation($deal, 'contacts')
                    ->where(['id' => $contact->getId()])->findOne();
            if ($sameProperty || $sameContact) {
                $stage = $this->acl->checkField('Opportunity', 'eliStage') ? $deal->get('eliStage') : null;
                $rows[] = $this->choice($deal) + ['certain' => (!$contact || $sameContact) && (!$property || $sameProperty),
                    'stage' => DealStage::valid($deal->get('eliPipeline'), $stage) ? $stage : null];
            }
        }
        return $rows;
    }

    private function requirements(?Entity $contact, ?Entity $deal): array
    {
        if ((!$contact && !$deal) || !$this->acl->checkScope('RealEstateRequest', 'read') ||
            !$this->acl->checkField('RealEstateRequest', 'name')) return [];
        $dealRequest = $deal && $this->acl->checkField('Opportunity', 'request') ? $deal->get('requestId') : null;
        $canReadContact = $this->acl->checkField('RealEstateRequest', 'contact');
        $rows = [];
        foreach ($this->records->visible('RealEstateRequest') as $record) {
            if ($record->getId() === $dealRequest ||
                ($canReadContact && $contact && $record->get('contactId') === $contact->getId())) {
                $rows[] = $this->choice($record);
            }
        }
        return $rows;
    }

    private function writeStream(Entity $activity): void
    {
        foreach (['contact' => 'Contact', 'client' => 'Contact', 'company' => 'Account', 'property' => self::PROPERTY, 'opportunity' => 'Opportunity',
            'requirement' => 'RealEstateRequest'] as $link => $scope) {
            $id = $activity->get($link . 'Id');
            if (!$id || !$this->acl->checkEntityStream($this->records->read($scope, $id))) continue;
            $note = $this->entities->getRDBRepositoryByClass(Note::class)->getNew();
            $note->set(['type' => Note::TYPE_CREATE_RELATED, 'parentType' => $scope, 'parentId' => $id,
                'relatedType' => self::ACTIVITY, 'relatedId' => $activity->getId(),
                'createdById' => $this->user->getId(), 'createdAt' => gmdate('Y-m-d H:i:s'),
                'data' => (object) ['eliQuickLog' => true]]);
            $note->setAclIsProcessed();
            $note->setTeamsIds($activity->getLinkMultipleIdList('teams'));
            $note->setUsersIds([$activity->get('assignedUserId')]);
            $this->entities->saveEntity($note, ['silent' => true]);
            if ($this->fixtures->contains(self::ACTIVITY, $activity->getId())) $this->fixtures->register($note);
        }
    }

    private function removeStream(Entity $activity): void
    {
        foreach ($this->entities->getRDBRepositoryByClass(Note::class)->forUpdate()->where([
            'relatedType' => self::ACTIVITY, 'relatedId' => $activity->getId(), 'type' => Note::TYPE_CREATE_RELATED,
        ])->find() as $note) {
            if (($note->get('data')->eliQuickLog ?? false) !== true) continue;
            $this->entities->removeEntity($note, ['silent' => true]);
        }
    }

    private function linked(array $input, string $kind, string $scope): ?Entity
    {
        $id = $this->text($input, $kind . 'Id', 36);
        if ($id === '') return null;
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $id)) throw new BadRequest('Choose a valid record.');
        $this->records->requireFields($scope, ['name']);
        return $this->records->read($scope, $id);
    }

    private function createdEffect(string $scope, array $values, array &$effects, mixed $confirmed = null): Entity
    {
        $fields = array_keys($values);
        if ($scope === 'RealEstateRequest') $fields = array_values(array_diff($fields, ['name']));
        $this->writeAccess($scope, 'create', $fields);
        if ($confirmed !== null) $this->records->warnDuplicate($scope, $values, $confirmed);
        $record = $this->create($scope, $values);
        $effects[] = ['scope' => $scope, 'id' => $record->getId(),
            'after' => $this->snapshot($record, [...array_keys($values), 'modifiedAt'])];
        return $record;
    }

    private function create(string $scope, array $values): Entity
    {
        $record = $this->records->save($scope, $values, options: ['silent' => true]);
        if ($this->config->get('eliFixtureTeamId') === $this->records->team()) $this->fixtures->register($record);
        return $record;
    }

    private function snapshot(Entity $record, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            $value = $record->get($field);
            $out[$field] = is_float($value) ? (string) $value : $value;
        }
        return $out;
    }

    private function writeAccess(string $scope, string $action, array $fields, ?Entity $record = null): void
    {
        if (!$this->acl->checkScope($scope, $action) || ($record && !$this->acl->checkEntityEdit($record))) {
            throw new Forbidden();
        }
        foreach ($fields as $field) {
            $field = match ($field) {
                'addressStreet', 'addressCity', 'addressPostalCode', 'addressState' => 'address',
                'parentId', 'parentType' => 'parent', 'dateEndDate' => 'dateEnd',
                default => str_ends_with($field, 'Id') ? substr($field, 0, -2) : $field,
            };
            if (!$this->acl->checkField($scope, $field, 'edit')) throw new Forbidden();
        }
    }

    private function transaction(callable $callback): array
    {
        return $this->entities->getTransactionManager()->run(function () use ($callback): array {
            $this->entities->getRDBRepository('User')->forUpdate()->where(['id' => $this->user->getId()])->findOne();
            return $callback();
        });
    }

    private function findActivity(array $filter, bool $includeDeleted): ?Entity
    {
        $query = $this->entities->getQueryBuilder()->select()->from(self::ACTIVITY)->where($filter)->forUpdate();
        if ($includeDeleted) $query->withDeleted();
        return $this->entities->getRDBRepository(self::ACTIVITY)->clone($query->build())->findOne();
    }

    private function ownedActivity(array $input, bool $deleted = false): Entity
    {
        $row = $this->findActivity(['id' => $this->text($input, 'id', 36)], $deleted);
        if (!$row || (!$row->get('eliLoggedAt') && $row->get('originalWording') === null) ||
            !str_starts_with((string) $row->get('submissionKey'), $this->user->getId() . ':')) {
            throw new Forbidden();
        }
        return $row;
    }

    private function version(Entity $activity, array $input): void
    {
        if (!hash_equals($this->revision($activity), $this->text($input, 'revision', 64))) {
            throw new Conflict('This activity changed. Open the saved activity before making another change.');
        }
    }

    private function revision(Entity $row): string
    {
        return hash('sha256', json_encode($this->snapshot($row, ['id', 'loggedOn', 'communicationType', 'interestStatus',
            'followUpOn', 'notes', 'contactId', 'propertyId', 'companyId', 'opportunityId', 'requirementId']), JSON_THROW_ON_ERROR));
    }

    private function result(Entity $row): array
    {
        if ($row->get('deleted')) return ['undone' => true];
        $values = $this->snapshot($row, ['id', 'contactId', 'clientId', 'propertyId', 'opportunityId', 'requirementId', 'companyId', 'notes',
            'originalWording', 'loggedOn', 'communicationType', 'interestStatus', 'followUpOn']);
        $links = [];
        foreach (self::SCOPES + ['opportunity' => 'Opportunity', 'requirement' => 'RealEstateRequest'] as $kind => $scope) {
            $id = $values[$kind . 'Id'];
            $record = $id && $this->acl->checkField(self::ACTIVITY, $kind) && $this->acl->checkField($scope, 'name') ? $this->entities->getEntityById($scope, $id) : null;
            if ($record && $this->acl->checkEntityRead($record)) $links[$kind] = $this->choice($record);
            else $values[$kind . 'Id'] = null;
        }
        $effects = json_decode($row->get('quickLogEffects') ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $followUp = null;
        if ($this->acl->checkScope('Task', 'read') && $this->acl->checkField('Task', 'name')) {
            foreach ($effects as $effect) {
                if ($effect['scope'] !== 'Task') continue;
                $task = $this->entities->getEntityById('Task', $effect['id']);
                if ($task && $this->acl->checkEntityRead($task)) $followUp = $this->choice($task);
            }
        }
        return $values + ['revision' => $this->revision($row), 'links' => $links, 'followUpTask' => $followUp];
    }

    private function choice(Entity $row): array
    {
        return ['id' => $row->getId(), 'name' => $row->get('name')];
    }

    private function exact(string $kind, string $query, array $row): bool
    {
        $query = QuickLogEvidence::normalize($query, $kind === 'property');
        if ($kind === 'property' && ($street = QuickLogEvidence::civicStreet($query)) !== null) {
            return $street === QuickLogEvidence::civicStreet($row['street']);
        }
        return $query !== '' && $query === QuickLogEvidence::normalize($row['name'], $kind === 'property');
    }

    private function proof(string $key, string $original, array $unresolved): string
    {
        $secret = $this->config->get('cryptKey');
        if (!$secret) throw new Forbidden();
        return hash_hmac('sha256', json_encode([$this->user->getId(), $key, $original, $unresolved], JSON_THROW_ON_ERROR), $secret);
    }

    private function date(array $input, string $key, bool $required): string
    {
        $value = $this->text($input, $key, 10);
        if (!$required && $value === '') return '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) || QuickLogLanguage::date($value, $value) !== $value) {
            throw new BadRequest('Enter a valid date.');
        }
        return $value;
    }

    private function option(array $input, string $field, array $options): string
    {
        $value = $this->text($input, $field, 40);
        if (!in_array($value, $options, true)) throw new BadRequest('Choose a valid ' . $field . '.');
        return $value;
    }

    private function text(array $input, string $field, int $max): string
    {
        $value = $input[$field] ?? '';
        if (!is_string($value) || mb_strlen($value) > $max) throw new BadRequest('Enter a valid ' . $field . '.');
        return $value;
    }

    private function number(array $input, string $field, bool $integer = false): int|float|null
    {
        $value = $this->text($input, $field, 20);
        if ($value === '') return null;
        if (!preg_match($integer ? '/^\d+$/D' : '/^\d+(?:\.\d{1,4})?$/D', $value) || (float) $value > 1_000_000_000) {
            throw new BadRequest('Enter a valid number or leave it Missing.');
        }
        return $integer ? (int) $value : (float) $value;
    }
}
