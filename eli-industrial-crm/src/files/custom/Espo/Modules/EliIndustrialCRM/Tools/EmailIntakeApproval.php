<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class EmailIntakeApproval
{
    public function __construct(private EntityManager $entities, private Config $config, private Acl $acl,
        private Records $records, private EmailIntakeDedupe $dedupe) {}

    public function apply(Entity $item, array $input): array
    {
        // Serialize approvals across different tray items before reading the Property candidates.
        $eli = $this->entities->getRDBRepository('User')->forUpdate()
            ->where(['id' => (string) $this->config->get('eliApproverId')])->findOne();
        if ($item->get('expiresAt') <= gmdate('Y-m-d H:i:s')) {
            throw new Conflict('This intake item is no longer pending.');
        }
        $team = $eli?->get('defaultTeamId');
        if (!$eli instanceof User || !$eli->isActive() || !$team || !in_array($team, $eli->getTeamIdList(), true)) {
            throw new Conflict('The intake approver needs an active user and default team.');
        }
        $requirementId = $this->optionalId($input['requirementId'] ?? '');
        $requirement = $requirementId ? $this->records->read('RealEstateRequest', $requirementId) : null;
        $this->checkCreate('Task', ['name', 'status', 'assignedUser', 'teams', 'parent']);
        $fields = $item->get('fields');
        $property = $this->property($fields, $input, $eli->getId(), $team);
        $contact = $this->contact($input, $property, $eli->getId(), $team);
        $prior = $this->entities->getRDBRepository('EliIntakeItem')->where([
            'approvedPropertyId' => $property->getId(), 'status' => 'Approved', 'propertyTaskId!=' => null,
        ])->findOne();
        $taskId = $prior?->get('propertyTaskId') ?: $this->records->save('Task', [
            'name' => mb_substr('Confirm rent/availability — ' . $property->get('name'), 0, 255), 'status' => 'Not Started',
            'parentType' => 'RealEstateProperty', 'parentId' => $property->getId(),
        ], $eli->getId(), $team, ['silent' => true])->getId();
        $shortlist = null;
        if ($requirement) {
            $priorShortlist = $this->entities->getRDBRepository('EliIntakeItem')->where([
                'approvedPropertyId' => $property->getId(), 'status' => 'Approved',
                'approvedRequirementId' => $requirementId, 'shortlistTaskId!=' => null,
            ])->findOne();
            $shortlist = $priorShortlist?->get('shortlistTaskId') ?: $this->records->save('Task', [
                'name' => mb_substr('Send shortlist — ' . $requirement->get('name'), 0, 255), 'status' => 'Not Started',
                'parentType' => 'RealEstateRequest', 'parentId' => $requirementId,
            ], $eli->getId(), $team, ['silent' => true])->getId();
        }
        return ['approvedPropertyId' => $property->getId(), 'approvedContactId' => $contact,
            'approvedRequirementId' => $requirementId ?: null, 'propertyTaskId' => $taskId, 'shortlistTaskId' => $shortlist];
    }

    private function property(object $fields, array $input, string $owner, string $team): Entity
    {
        foreach (['address', 'city', 'state', 'listingId'] as $field) {
            if (trim($fields->$field ?? '') === '') throw new BadRequest('Confirm the street, city, state, and listing ID before approval.');
        }
        $found = $this->dedupe->match($fields);
        $selected = $this->optionalId($input['propertyId'] ?? '');
        if ($found['dedupeState'] === 'Ambiguous' ||
            ($found['matchedPropertyId'] && $selected && $found['matchedPropertyId'] !== $selected)) {
            throw new Conflict('Listing identity conflicts with existing Properties. Review before approving.');
        }
        $id = $found['matchedPropertyId'] ?: $selected;
        if ($id) {
            $this->records->read('RealEstateProperty', $id);
            $property = $this->entities->getRDBRepository('RealEstateProperty')->forUpdate()->where(['id' => $id])->findOne();
            if (!$property || !$this->dedupe->sameAddress($fields, $property)) {
                throw new Conflict('The selected Property no longer has this address.');
            }
            $priorId = (string) $property->get('eliIntakeListingId');
            if ($priorId !== '' && strcasecmp($priorId, $fields->listingId) !== 0) {
                throw new Conflict('The selected Property already has a different listing ID.');
            }
            if ($priorId === '') {
                if (!$this->acl->checkEntityEdit($property)) throw new Forbidden();
                $property->set('eliIntakeListingId', $fields->listingId);
                $this->entities->saveEntity($property, ['silent' => true, PropertyLocation::SAVE_OPTION => true]);
            }
            return $property;
        }
        $confirmed = (array) ($input['confirmDuplicates'] ?? []);
        if ($found['dedupeState'] === 'AddressReview' && ($confirmed['RealEstateProperty'] ?? false) !== true) {
            $this->records->warnDuplicate('RealEstateProperty', ['addressStreet' => $fields->address,
                'addressCity' => $fields->city, 'addressState' => $fields->state], false);
            throw new Conflict('A Property already has this address. Explicitly choose the existing record to link it.');
        }
        if (!in_array($found['dedupeState'], ['NoMatch', 'AddressReview'], true)) {
            throw new BadRequest('Confirm valid Property identity fields.');
        }
        $offering = $input['offering'] ?? null;
        if (!in_array($offering, ['Sale', 'Lease', 'Both'], true)) throw new BadRequest('Choose the offering for the new Property.');
        $values = [
            'name' => mb_substr($fields->address . ', ' . $fields->city, 0, 255), 'type' => 'Warehouse',
            'status' => 'Available', 'eliOffering' => $offering, 'addressStreet' => $fields->address,
            'addressCity' => $fields->city, 'addressState' => $fields->state, 'addressPostalCode' => $fields->postalCode ?? null,
            'eliAvailableSf' => $this->measure($fields->sf ?? '', 'SF|SQ\.? FT\.?', true),
            'eliDocks' => $this->measure($fields->docks ?? '', 'DOCKS?', true),
            'eliClearHeight' => $this->measure($fields->ceiling ?? '', '(?:FT|FEET)(?: CLEAR)?', false),
        ];
        if ($offering !== 'Sale' && ($input['rentConfirmed'] ?? false) === true &&
            preg_match('~^\$((?:\d{1,9}|\d{1,3}(?:,\d{3}){1,2})(?:\.\d{1,2})?)\s*/\s*(SF/(?:YEAR|YR)|MO(?:NTH)?|YEAR|YR)(?:\s+(NNN|GROSS|MODIFIED GROSS))?$~iD',
            $fields->rent ?? '', $rent)) {
            $period = strtoupper($rent[2]);
            $term = strtoupper($rent[3] ?? '');
            $values += ['eliAskingRent' => (float) str_replace(',', '', $rent[1]),
                'eliRentBasis' => str_starts_with($period, 'SF/') ? 'USD/SF/year' :
                    (str_starts_with($period, 'MO') ? 'USD/month' : 'USD/year'),
                'eliLeaseTerms' => $term === 'NNN' ? $term : ($term !== '' ? ucwords(strtolower($term)) : null)];
        }
        $this->checkCreate('RealEstateProperty', ['name', 'type', 'status', 'address', 'assignedUser', 'teams',
            ...array_keys(array_filter($values, static fn ($value, $key) => $value !== null && str_starts_with($key, 'eli'), ARRAY_FILTER_USE_BOTH))]);
        return $this->records->save('RealEstateProperty', $values + ['eliIntakeListingId' => $fields->listingId],
            $owner, $team, ['silent' => true, PropertyLocation::SAVE_OPTION => true]);
    }

    private function contact(array $input, Entity $property, string $owner, string $team): ?string
    {
        $id = $this->optionalId($input['contactId'] ?? '');
        $create = (array) ($input['newContact'] ?? []);
        if (!$id && !$create) return null;
        if (($input['contactConfirmed'] ?? false) !== true || ($id && $create)) {
            throw new BadRequest('Confirm the contact identity, or skip the contact.');
        }
        if (!$this->acl->checkEntityEdit($property) || !$this->acl->checkField('RealEstateProperty', 'contacts', 'edit')) throw new Forbidden();
        if ($id) {
            $contact = $this->records->read('Contact', $id);
            if (!in_array($contact->get('eliRole'), ['Landlord', 'Broker'], true)) {
                throw new BadRequest('Select a Contact marked as Landlord or Broker, or skip the contact.');
            }
        } else {
            $this->checkCreate('Contact', ['firstName', 'lastName', 'emailAddress', 'eliRole', 'assignedUser', 'teams']);
            $email = strtolower(trim(is_string($create['email'] ?? null) ? $create['email'] : ''));
            $first = trim(is_string($create['firstName'] ?? null) ? $create['firstName'] : '');
            $last = trim(is_string($create['lastName'] ?? null) ? $create['lastName'] : '');
            $role = $create['role'] ?? null;
            if ($last === '' || mb_strlen($first) > 100 || mb_strlen($last) > 100 || strlen($email) > 254 ||
                !filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($role, ['Landlord', 'Broker'], true)) {
                throw new BadRequest('Enter a verified landlord or broker name and email, or skip the contact.');
            }
            $values = ['firstName' => $first, 'lastName' => $last, 'emailAddress' => $email, 'eliRole' => $role];
            $confirmed = (array) ($input['confirmDuplicates'] ?? []);
            $confirmedDuplicate = ($confirmed['Contact'] ?? false) === true;
            $this->records->warnDuplicate('Contact', $values, $confirmedDuplicate);
            if (!$confirmedDuplicate && $this->entities->getRDBRepository('EmailAddress')->where(['lower' => $email])->count()) {
                throw new Conflict('That email already exists. Explicitly select the existing Contact.');
            }
            $id = $this->records->save('Contact', $values, $owner, $team, ['silent' => true])->getId();
        }
        $relation = $this->entities->getRDBRepository('RealEstateProperty')->getRelation($property, 'contacts');
        if (!$relation->where(['id' => $id])->findOne()) $relation->relateById($id);
        return $id;
    }

    private function checkCreate(string $scope, array $fields): void
    {
        if (!$this->acl->checkScope($scope, 'create')) throw new Forbidden();
        foreach ($fields as $field) {
            if (!$this->acl->checkField($scope, $field, 'edit')) throw new Forbidden();
        }
    }

    private function optionalId(mixed $id): string
    {
        if (!is_string($id) || ($id !== '' && !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id))) {
            throw new BadRequest('Select a valid CRM record.');
        }
        return $id;
    }

    private function measure(string $value, string $unit, bool $integer): int|float|null
    {
        $digits = '(?:\d+|\d{1,3}(?:,\d{3})+)' . ($integer ? '' : '(?:\.\d+)?');
        if (!preg_match('/^(' . $digits . ')\s*(?:' . $unit . ')?$/iD', trim($value), $parts)) return null;
        $number = str_replace(',', '', $parts[1]);
        if (!is_numeric($number) || (float) $number > 1000000000) return null;
        return $integer ? (int) $number : (float) $number;
    }
}
