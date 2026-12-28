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
            'contact', 'client' => 'Contact', 'property' => 'RealEstateProperty', 'company' => 'Account',
            'requirement' => 'RealEstateRequest',
            default => throw new BadRequest('Choose a valid search.'),
        };
        $fields = $scope === 'RealEstateProperty' ? ['name', 'address'] : ['name'];
        $this->requireAccess($scope, 'read', $fields);
        $query = mb_substr($query, 0, 120);
        if ($scope === 'Contact') $query = QuickLogEvidence::person($query);
        $terms = preg_split('/\s+/u', QuickLogEvidence::normalize($query, $scope === 'RealEstateProperty'),
            flags: PREG_SPLIT_NO_EMPTY);
        if (!$terms) {
            return [];
        }

        $areaFields = $scope === 'RealEstateProperty' ? array_flip(PropertyArea::readableFields($this->acl)) : [];
        $attributes = match ($scope) {
            'RealEstateProperty' => ['addressStreet', 'addressCity', 'addressState', 'addressPostalCode', ...array_keys($areaFields)],
            'Contact' => ['firstName', 'lastName', 'accountId'],
            default => [],
        };
        $companies = [];
        if ($scope === 'Contact' && $this->acl->checkField('Contact', 'account') &&
            $this->acl->checkScope('Account', 'read') && $this->acl->checkField('Account', 'name')) {
            foreach ($this->records->visible('Account', []) as $company) {
                $companies[$company->getId()] = $company->get('name');
            }
        }
        $matches = $exact = [];
        $normalized = implode(' ', $terms);
        $civic = $wholeTokens && $scope === 'RealEstateProperty' ? QuickLogEvidence::civicStreet($query) : null;
        foreach ($this->records->visible($scope, $attributes) as $record) {
            $item = $this->choice($record, $companies[$record->get('accountId') ?? ''] ?? null);
            $exactMatch = $wholeTokens && ($civic !== null ?
                $civic === QuickLogEvidence::civicStreet($item['street']) :
                $normalized === QuickLogEvidence::normalize($item['name'], $scope === 'RealEstateProperty'));
            if ($civic !== null && !$exactMatch) continue;
            $haystack = $scope === 'RealEstateProperty' ?
                QuickLogEvidence::normalize($item['name'], true) . ' ' .
                    QuickLogEvidence::normalize($item['street'], true) . ' ' .
                    QuickLogEvidence::normalize($item['town'] . ' ' . $item['state'] . ' ' . $item['zip']) :
                QuickLogEvidence::normalize($item['name'] . ' ' . ($item['company'] ?? ''));
            foreach ($terms as $term) {
                $matchesTerm = $wholeTokens ? preg_match('/(?<![\pL\pN])' . preg_quote($term, '/') . '(?![\pL\pN])/u', $haystack) :
                    str_contains($haystack, $term);
                if (!$exactMatch && !$matchesTerm) {
                    continue 2;
                }
            }
            if ($areaFields) {
                $area = PropertyArea::summary(array_intersect_key((array) $record->getValueMap(), $areaFields));
                if ($area !== null) $item['buildingArea'] = $area;
            }
            if ($exactMatch && count($exact) < 20) $exact[] = $item;
            if (!$exactMatch && count($matches) < 20) $matches[] = $item;
            if (!$wholeTokens && count($matches) === 20) break;
        }
        $matches = array_slice([...$exact, ...$matches], 0, 20);
        if ($scope === 'Contact' && $matches && $this->acl->checkScope('EliQuickActivity', 'read') &&
            $this->acl->checkField('EliQuickActivity', 'loggedOn') && $this->acl->checkField('EliQuickActivity', 'contact')) {
            $items = $this->entities->getRDBRepository('EliQuickActivity')->where(['contactId' => array_column($matches, 'id')])
                ->order('loggedOn', 'DESC')->limit(0, 200)->find();
            $last = [];
            foreach ($items as $item) {
                if ($this->acl->checkEntityRead($item)) $last[$item->get('contactId')] ??= $item->get('loggedOn');
            }
            foreach ($matches as &$item) $item['lastContact'] = $last[$item['id']] ?? null;
            unset($item);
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
            $confirmed = (array) ($input['confirmDuplicates'] ?? []);
            if ($newCompany) {
                $this->requireAccess('Account', 'create', ['name']);
                $name = $this->text($input, 'companyName', 150, true);
                $this->records->warnDuplicate('Account', ['name' => $name], $confirmed['Account'] ?? false);
                $company = $this->records->save('Account', ['name' => $name], options: ['silent' => true]);
                $this->registerDemo($company);
            } else {
                $this->requireAccess('Account', 'read', ['name']);
                $company = $this->records->read('Account', $this->id($input, 'companyId'));
            }
            $values = [
                'firstName' => $first, 'lastName' => $last, 'accountId' => $company->getId(), 'eliRole' => $role,
            ] + $this->records->contactDetails($input);
            $this->records->warnDuplicate('Contact', $values, $confirmed['Contact'] ?? false);
            $contact = $this->records->save('Contact', $values, options: ['silent' => true]);
            $this->entities->getRDBRepository('Contact')->getRelation($contact, 'accounts')->relateById($company->getId());
            $this->registerDemo($contact);
            return $this->choice($contact, $company->get('name'));
        });
    }

    public function createProperty(array $input): array
    {
        $this->requireAccess('RealEstateProperty', 'create', ['name', 'address']);
        return $this->entities->getTransactionManager()->run(function () use ($input): array {
            $confirmed = (array) ($input['confirmDuplicates'] ?? []);
            $values = [
                'name' => $this->text($input, 'name', 150, true),
                'addressStreet' => $this->text($input, 'street', 250, true),
                'addressCity' => $this->text($input, 'city', 100, true),
                'addressState' => $this->text($input, 'state', 50, true),
                'status' => null, 'type' => null, 'eliOffering' => null,
            ];
            $this->records->warnDuplicate('RealEstateProperty', $values, $confirmed['RealEstateProperty'] ?? false);
            $property = $this->records->save('RealEstateProperty', $values, options: ['silent' => true]);
            $this->registerDemo($property);
            return $this->choice($property);
        });
    }

    private function choice(Entity $record, ?string $company = null): array
    {
        $result = ['id' => $record->getId(), 'name' => $this->name($record)];
        if ($record->getEntityType() === 'Contact') {
            $result['company'] = $company;
        }
        if ($record->getEntityType() === 'RealEstateProperty') {
            $result += ['street' => $record->get('addressStreet') ?? '', 'town' => $record->get('addressCity') ?? '',
                'state' => $record->get('addressState') ?? '', 'zip' => $record->get('addressPostalCode') ?? ''];
            $result['address'] = implode(', ', array_filter([$result['street'], $result['town'], $result['state'], $result['zip']]));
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
