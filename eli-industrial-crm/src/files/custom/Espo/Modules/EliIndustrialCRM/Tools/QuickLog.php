<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Entities\User;
use Espo\Core\Utils\Config;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class QuickLog
{
    private const TYPES = ['Showing', 'Email', 'Call', 'Text'];
    private const INTEREST = ['Interested', 'Not Interested', 'Under Consideration'];
    private const ROLES = ['Landlord', 'Tenant', 'Prospect', 'Broker'];

    public function __construct(
        private EntityManager $entities,
        private Records $records,
        private Fixtures $fixtures,
        private Acl $acl,
        private User $user,
        private Config $config,
    ) {}

    public function search(string $kind, string $query, bool $wholeTokens = false): array
    {
        $scope = match ($kind) {
            'contact' => 'Contact', 'property' => 'RealEstateProperty', 'company' => 'Account',
            default => throw new BadRequest('Choose a valid search.'),
        };
        $fields = $scope === 'RealEstateProperty' ? ['name', 'address'] : ['name'];
        $this->requireAccess($scope, 'read', $fields);
        $terms = preg_split('/\s+/u', mb_strtolower(trim(mb_substr($query, 0, 120))), flags: PREG_SPLIT_NO_EMPTY);
        if (!$terms) {
            return [];
        }

        $companies = [];
        if ($scope === 'Contact' && $this->acl->checkField('Contact', 'account') &&
            $this->acl->checkScope('Account', 'read') && $this->acl->checkField('Account', 'name')) {
            foreach ($this->records->visible('Account') as $company) {
                $companies[$company->getId()] = $company->get('name');
            }
        }
        $matches = [];
        foreach ($this->records->visible($scope) as $record) {
            $item = $this->choice($record, $companies[$record->get('accountId') ?? ''] ?? null);
            $haystack = mb_strtolower($item['name'] . ' ' . ($item['company'] ?? '') . ' ' . ($item['address'] ?? ''));
            foreach ($terms as $term) {
                $matchesTerm = $wholeTokens ? preg_match('/(?<![\pL\pN])' . preg_quote($term, '/') . '(?![\pL\pN])/u', $haystack) :
                    str_contains($haystack, $term);
                if (!$matchesTerm) {
                    continue 2;
                }
            }
            $matches[] = $item;
            if (count($matches) === 20) {
                break;
            }
        }
        return $matches;
    }

    public function createContact(array $input): array
    {
        $this->requireAccess('Contact', 'create', ['firstName', 'lastName', 'account', 'eliRole']);
        $first = $this->text($input, 'firstName', 100);
        $last = $this->text($input, 'lastName', 100, true);
        $role = $this->option($input, 'role', self::ROLES);
        $newCompany = ($input['newCompany'] ?? false) === true;
        return $this->entities->getTransactionManager()->run(function () use ($input, $first, $last, $role, $newCompany): array {
            if ($newCompany) {
                $this->requireAccess('Account', 'create', ['name']);
                $name = $this->text($input, 'companyName', 150, true);
                $company = $this->records->save('Account', ['name' => $name], options: ['silent' => true]);
                $this->registerDemo($company);
            } else {
                $this->requireAccess('Account', 'read', ['name']);
                $company = $this->records->read('Account', $this->id($input, 'companyId'));
            }
            $contact = $this->records->save('Contact', [
                'firstName' => $first, 'lastName' => $last, 'accountId' => $company->getId(), 'eliRole' => $role,
            ], options: ['silent' => true]);
            $this->entities->getRDBRepository('Contact')->getRelation($contact, 'accounts')->relateById($company->getId());
            $this->registerDemo($contact);
            return $this->choice($contact, $company->get('name'));
        });
    }

    public function createProperty(array $input): array
    {
        $this->requireAccess('RealEstateProperty', 'create', ['name', 'address']);
        return $this->entities->getTransactionManager()->run(function () use ($input): array {
            $property = $this->records->save('RealEstateProperty', [
                'name' => $this->text($input, 'name', 150, true),
                'addressStreet' => $this->text($input, 'street', 250, true),
                'addressCity' => $this->text($input, 'city', 100, true),
                'status' => null, 'type' => null, 'eliOffering' => null,
            ], options: ['silent' => true]);
            $this->registerDemo($property);
            return $this->choice($property);
        });
    }

    public function save(array $input): array
    {
        $this->requireAccess('EliQuickActivity', 'create', ['loggedOn', 'contact', 'property',
            'notes', 'communicationType', 'interestStatus']);
        $contact = $this->records->read('Contact', $this->id($input, 'contactId'));
        $property = $this->records->read('RealEstateProperty', $this->id($input, 'propertyId'));
        $this->records->requireFields('Contact', ['name']);
        $this->records->requireFields('RealEstateProperty', ['name']);
        $date = $this->text($input, 'date', 10, true);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) ||
            !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new BadRequest('Enter a valid activity date.');
        }
        $type = $this->option($input + ['communicationType' => 'Showing'], 'communicationType', self::TYPES);
        $interest = $this->text($input, 'interestStatus', 30);
        if ($interest !== '' && !in_array($interest, self::INTEREST, true)) {
            throw new BadRequest('Choose a valid interest status.');
        }
        $notes = $this->text($input, 'notes', 10000);
        $key = $this->user->getId() . ':' . $this->id($input, 'submissionKey');
        return $this->entities->getTransactionManager()->run(function () use (
            $contact, $property, $date, $type, $interest, $notes, $key
        ): array {
            $contactId = $contact->getId();
            $propertyId = $property->getId();
            $this->entities->getRDBRepository('Contact')->forUpdate()->where(['id' => $contactId])->findOne();
            $values = [
                'loggedOn' => $date, 'contactId' => $contactId, 'propertyId' => $propertyId,
                'communicationType' => $type, 'interestStatus' => $interest ?: null, 'notes' => $notes,
            ];
            $activity = $this->entities->getRDBRepository('EliQuickActivity')->where(['submissionKey' => $key])->findOne();
            if ($activity) {
                foreach ($values as $field => $value) {
                    if ($activity->get($field) !== $value) {
                        throw new BadRequest('This save already completed. Open the customer file before logging another activity.');
                    }
                }
            } else {
                $activity = $this->records->save('EliQuickActivity', $values + [
                    'name' => "$type — $date", 'submissionKey' => $key,
                ], options: ['silent' => true]);
                $this->registerDemo($activity);
            }
            return ['id' => $activity->getId(), 'contactId' => $contactId,
                'customer' => $this->name($contact), 'property' => $property->get('name')];
        });
    }

    private function choice(Entity $record, ?string $company = null): array
    {
        $result = ['id' => $record->getId(), 'name' => $this->name($record)];
        if ($record->getEntityType() === 'Contact') {
            $result['company'] = $company;
        }
        if ($record->getEntityType() === 'RealEstateProperty') {
            $result['address'] = implode(', ', array_filter([$record->get('addressStreet'), $record->get('addressCity')]));
        }
        return $result;
    }

    private function name(Entity $record): string
    {
        return $record->get('name') ?: trim($record->get('firstName') . ' ' . $record->get('lastName'));
    }

    private function requireAccess(string $scope, string $action, array $fields): void
    {
        if (!$this->acl->checkScope($scope, $action)) {
            throw new Forbidden();
        }
        foreach ($fields as $field) {
            if (!$this->acl->checkField($scope, $field, $action === 'create' ? 'edit' : 'read')) {
                throw new Forbidden();
            }
        }
    }

    private function registerDemo(Entity $entity): void
    {
        if ($this->config->get('eliFixtureTeamId') === $this->records->team()) {
            $this->fixtures->register($entity);
        }
    }

    private function text(array $input, string $field, int $max, bool $required = false): string
    {
        $value = $input[$field] ?? '';
        if (!is_string($value) || mb_strlen($value) > $max || ($required && trim($value) === '')) {
            throw new BadRequest("Enter a valid $field.");
        }
        return trim($value);
    }

    private function id(array $input, string $field): string
    {
        $value = $this->text($input, $field, 36, true);
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $value)) {
            throw new BadRequest("Select a valid $field.");
        }
        return $value;
    }

    private function option(array $input, string $field, array $values): string
    {
        $value = $this->text($input, $field, 30, true);
        if (!in_array($value, $values, true)) {
            throw new BadRequest("Choose a valid $field.");
        }
        return $value;
    }
}
