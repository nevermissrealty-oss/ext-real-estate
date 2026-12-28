<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class CreateContext
{
    private const PARTY_FIELDS = ['Contact' => 'contact', 'Account' => 'eliCompany'];

    public function __construct(private Records $records, private Acl $acl, private Config $config,
        private EntityManager $entities, private User $user) {}

    public function defaults(string $target, string $scope, string $id): array
    {
        $sources = match ($target) {
            'Opportunity' => ['', 'Contact', 'Account', 'RealEstateRequest', 'RealEstateProperty'],
            'RealEstateRequest' => ['Contact', 'Account'],
            'Meeting' => ['', 'RealEstateProperty', 'Opportunity', 'Contact', 'RealEstateRequest'],
            default => [],
        };
        if (!in_array($scope, $sources, true) || ($scope !== '' && !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id))) {
            throw new BadRequest('Choose a supported source record.');
        }
        $this->requireCreate($target);
        $source = $scope === '' ? null : $this->records->read($scope, $id);
        if ($target === 'Opportunity') return $this->opportunity($source);
        if ($target === 'Meeting') return $this->showing($source);

        $contact = $scope === 'Contact' ? $source : $this->soleContact($source);
        $account = $scope === 'Account' ? $source : $this->linked($source, 'account', 'Account');
        return $this->link('contact', $contact) + $this->link('eliCompany', $account) +
            $this->link('assignedUser', $this->owner()) +
            ['name' => mb_substr(implode(' — ', array_filter([$this->name($contact ?? $account), 'Requirement'])), 0, 255)];
    }

    public function opportunity(?Entity $source, ?Entity $property = null): array
    {
        $this->requireCreate('Opportunity');
        $scope = $source?->getEntityType();
        $request = $scope === 'RealEstateRequest' ? $source : null;
        $property ??= $scope === 'RealEstateProperty' ? $source : null;
        $contact = match ($scope) {
            'Contact' => $source,
            'RealEstateRequest' => $this->linked($source, 'contact', 'Contact') ?? $this->soleContact($source),
            'Account', 'RealEstateProperty' => $this->soleContact($source),
            default => null,
        };
        $account = match ($scope) {
            'Account' => $source,
            'RealEstateRequest' => $this->linked($source, 'eliCompany', 'Account'),
            'RealEstateProperty' => $this->linked($source, 'account', 'Account'),
            default => null,
        };
        $account ??= $contact ? $this->linked($contact, 'account', 'Account') : null;
        $owner = $this->owner();
        $subject = $this->name($request ?? $contact ?? $account);
        $propertyName = $this->name($property);
        $name = implode(' — ', array_filter([$propertyName, $subject])) ?: 'New opportunity';
        $values = $this->link('request', $request) + $this->link('property', $property) + $this->link('account', $account);
        if ($contact) {
            $values += $this->link('contact', $contact) + ['contactsIds' => [$contact->getId()],
                'contactsNames' => (object) [$contact->getId() => $this->name($contact)]];
        }
        return $values + $this->link('assignedUser', $owner) + [
            'name' => mb_substr($name, 0, 255),
            'eliPipeline' => $scope === 'RealEstateProperty' ? DealStage::LANDLORD : DealStage::TENANT,
            'eliStage' => DealStage::NEW,
        ];
    }

    public function partyOptions(Entity $request): array
    {
        if (!$this->acl->checkEntityEdit($request)) return [];
        $options = [];
        foreach (self::PARTY_FIELDS as $type => $field) {
            if (!$this->acl->checkScope($type, 'read') ||
                !$this->acl->checkField('RealEstateRequest', $field, 'edit')) continue;
            if ($this->linked($request, $field, $type)) continue;
            $options[] = ['type' => $type, 'replace' => (bool) $request->get($field . 'Id')];
        }
        return $options;
    }

    public function linkRequirementParty(Entity $request, ?object $party): void
    {
        $type = $party->type ?? '';
        if (!is_string($type)) throw new BadRequest('Choose a contact or company to link to this requirement.');
        $field = self::PARTY_FIELDS[$type] ?? throw new BadRequest('Choose a contact or company to link to this requirement.');
        if (!$this->acl->checkEntityEdit($request) || !$this->acl->checkField('RealEstateRequest', $field, 'edit') ||
            !$this->acl->checkScope($type, 'read')) throw new Forbidden();
        if ($request->get($field . 'Id')) {
            if ($this->linked($request, $field, $type)) {
                throw new BadRequest('This requirement already has a link. Review it on the requirement first.');
            }
            if (($party->confirmReplace ?? false) !== true) {
                throw new BadRequest('Confirm replacement of the unreadable requirement link.');
            }
        }
        $id = $party->id ?? '';
        if ($id !== '') {
            if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id)) throw new BadRequest('Choose a valid record.');
            $entity = $this->records->read($type, $id);
        } else {
            $text = $party->name ?? null;
            if (!is_string($text) || trim($text) === '' || mb_strlen($text) > 100) throw new BadRequest('Enter the exact new record name.');
            $attribute = $type === 'Contact' ? 'lastName' : 'name';
            $this->requireCreate($type);
            foreach ([$attribute, 'assignedUser', 'teams'] as $key) {
                if (!$this->acl->checkField($type, $key, 'edit')) throw new Forbidden();
            }
            [$owner, $team] = $this->assignment();
            $values = [$attribute => trim($text)];
            if ($type === 'Contact') $values += $this->records->contactDetails((array) $party);
            $this->records->warnDuplicate($type, $values, $party->confirmDuplicate ?? false);
            $entity = $this->records->save($type, $values, $owner, $team);
        }
        $request->set($field . 'Id', $entity->getId());
        if ($type === 'Contact' && !$request->get('eliCompanyId') &&
            $this->acl->checkField('RealEstateRequest', 'eliCompany', 'edit')) {
            $request->set('eliCompanyId', $this->linked($entity, 'account', 'Account')?->getId());
        }
        $this->entities->saveEntity($request);
    }

    public function owner(): User
    {
        $eli = $this->entities->getEntityById('User', (string) $this->config->get('eliApproverId'));
        return $eli instanceof User && $eli->isActive() && $eli->isRegular() &&
            $this->acl->checkAssignmentPermission($eli) ? $eli : $this->user;
    }

    public function assignment(?User $owner = null): array
    {
        $owner ??= $this->owner();
        $team = $owner->get('defaultTeamId');
        if (!$team || !in_array($team, $owner->getTeamIdList(), true)) {
            throw new BadRequest('The assigned user needs a default CRM team.');
        }
        return [$owner->getId(), $team];
    }

    private function showing(?Entity $source): array
    {
        $scope = $source?->getEntityType();
        $deal = $scope === 'Opportunity' ? $source : null;
        $property = $scope === 'RealEstateProperty' ? $source : ($deal ? $this->linked($deal, 'property', 'RealEstateProperty') : null);
        if ($property && !$deal && $this->acl->checkScope('Opportunity', 'read')) {
            $visible = [];
            foreach ($this->entities->getRDBRepository('Opportunity')->where(['propertyId' => $property->getId()])->find() as $row) {
                if ($this->acl->checkEntityRead($row) && $this->acl->checkField('Opportunity', 'property')) $visible[] = $row;
            }
            if (count($visible) === 1) $deal = $visible[0];
        }
        $requirement = $scope === 'RealEstateRequest' ? $source : ($deal ? $this->linked($deal, 'request', 'RealEstateRequest') : null);
        $contact = $scope === 'Contact' ? $source : null;
        if (!$contact && $deal) $contact = $this->linked($deal, 'contact', 'Contact') ?? $this->soleContact($deal);
        if (!$contact && $requirement) $contact = $this->linked($requirement, 'contact', 'Contact');
        if (!$contact && $property) $contact = $this->soleContact($property);
        return $this->link('property', $property) + $this->link('opportunity', $deal) +
            $this->link('requirement', $requirement) + $this->link('contact', $contact) +
            $this->link('assignedUser', $this->user);
    }

    private function requireCreate(string $type): void
    {
        if (!$this->acl->checkScope($type, 'create')) throw new Forbidden();
    }

    private function linked(Entity $source, string $field, string $type): ?Entity
    {
        if (!$this->acl->checkField($source->getEntityType(), $field) || !$source->get($field . 'Id')) return null;
        $entity = $this->entities->getEntityById($type, $source->get($field . 'Id'));
        return $entity && $this->acl->checkEntityRead($entity) ? $entity : null;
    }

    private function soleContact(Entity $source): ?Entity
    {
        $type = $source->getEntityType();
        if (!$this->acl->checkField($type, 'contacts') || !$this->acl->checkScope('Contact', 'read')) return null;
        $rows = $this->entities->getRDBRepository($type)->getRelation($source, 'contacts')->limit(0, 2)->find();
        if (count($rows) !== 1) return null;
        foreach ($rows as $contact) {
            return $this->acl->checkEntityRead($contact) ? $contact : null;
        }
        return null;
    }

    private function name(?Entity $entity): ?string
    {
        return $entity && ($entity instanceof User || $this->acl->checkField($entity->getEntityType(), 'name')) ?
            $entity->get('name') : null;
    }

    private function link(string $field, ?Entity $entity): array
    {
        return $entity ? [$field . 'Id' => $entity->getId(), $field . 'Name' => $this->name($entity)] : [];
    }
}
