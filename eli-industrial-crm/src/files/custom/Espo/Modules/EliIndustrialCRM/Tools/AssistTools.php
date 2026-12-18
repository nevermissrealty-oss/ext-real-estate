<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\ORM\Entity;

final class AssistTools
{
    private const SCOPES = [
        'property' => 'RealEstateProperty', 'contact' => 'Contact', 'company' => 'Account',
        'requirement' => 'RealEstateRequest', 'listing' => 'EliListing', 'lease' => 'EliLease',
        'showing' => 'Meeting', 'task' => 'Task', 'opportunity' => 'Opportunity',
        'activity' => 'EliQuickActivity', 'note' => 'EliNote',
    ];

    private const FIELDS = [
        'property' => ['addressStreet' => 'Street', 'addressCity' => 'City', 'status' => 'Status',
            'eliOffering' => 'Deal type', 'type' => 'Property type', 'eliAvailableSf' => 'Available SF',
            'eliClearHeight' => 'Clear height', 'eliDocks' => 'Docks', 'eliDriveIns' => 'Drive-ins',
            'eliAskingRent' => 'Asking rent', 'eliRentBasis' => 'Rent basis', 'eliSaleTotal' => 'Purchase price'],
        'requirement' => ['eliTransaction' => 'Transaction', 'eliMinSf' => 'Minimum SF', 'eliMaxSf' => 'Maximum SF',
            'eliTowns' => 'Towns', 'eliClearHeight' => 'Clear height', 'eliDocks' => 'Docks', 'eliDriveIns' => 'Drive-ins',
            'eliBudget' => 'Budget', 'eliBudgetBasis' => 'Budget basis'],
        'lease' => ['tenantLegalName' => 'Tenant', 'endsOn' => 'Expiry date'],
        'listing' => ['status' => 'Status', 'startsOn' => 'Starts', 'endsOn' => 'Ends'],
        'showing' => ['status' => 'Status', 'dateStart' => 'Date', 'eliOutcome' => 'Outcome'],
        'task' => ['status' => 'Status', 'dateEndDate' => 'Due'],
        'opportunity' => ['eliStage' => 'Stage', 'closeDate' => 'Close date'],
        'activity' => ['loggedOn' => 'Date', 'communicationType' => 'Communication', 'notes' => 'Notes'],
        'note' => ['body' => 'Note'],
    ];

    // Used for provider declarations and server-side validation.
    private const TOOLS = [
        'search' => ['Search records; extract only meaningful name/address/city words and explicit filters.',
            ['scope', 'query', 'status', 'dealType', 'propertyType', 'minDocks', 'minSf', 'minHeight', 'minDriveIns']],
        'geocode' => ['Explain why a property is or is not pinned. Extract only the property name or address.', ['query']],
        'match' => ['Find or explain eligibility. Extract the requirement name in query and the property name in property.',
            ['query', 'property']],
        'history' => ['Look up activity for a specific contact, company or property. Extract the name only.', ['query', 'scope']],
        'leases' => ['Find leases expiring within the requested number of months; defaults to eight.', ['months']],
        'missing' => ['Find missing or suspect property or lease data, optionally by name or town.', ['query', 'scope']],
        'tasks' => ['Find my open follow-up tasks.', []],
    ];

    private const NUMBERS = ['minDocks', 'minSf', 'minHeight', 'minDriveIns', 'months'];

    public function __construct(private Records $records, private Acl $acl, private Assistant $assistant) {}

    public function declarations(bool $action): array
    {
        $result = [];
        foreach ($action ? ['match' => self::TOOLS['match']] : self::TOOLS as $name => [$description, $fields]) {
            $properties = [];
            foreach ($fields as $field) {
                $properties[$field] = ['type' => in_array($field, self::NUMBERS, true) ? 'integer' : 'string'];
            }
            $result[] = ['name' => $name, 'description' => $description, 'parameters' => [
                'type' => 'object', 'properties' => (object) $properties,
            ]];
        }
        return $result;
    }

    public function run(mixed $tool, mixed $args, array $context, bool $action): array
    {
        if (!is_string($tool) || !isset(self::TOOLS[$tool]) || ($action && $tool !== 'match') || !is_array($args)) {
            throw new BadRequest('AI could not interpret this request. Try a direct CRM lookup.');
        }
        foreach ($args as $key => $value) {
            if (!in_array($key, self::TOOLS[$tool][1], true) ||
                (in_array($key, self::NUMBERS, true) ? !is_int($value) || $value < 0 || $value > 100000000 :
                    !is_string($value) || mb_strlen($value) > 160)) {
                throw new BadRequest('AI could not interpret these search filters.');
            }
        }
        if (isset($args['scope']) && !isset(self::SCOPES[$args['scope']])) {
            throw new BadRequest('Choose a supported CRM record type.');
        }
        return match ($tool) {
            'search' => $this->lookup($args),
            'geocode' => $this->geocode($args['query'] ?? ''),
            'match' => $this->match($args, $context),
            'history' => $this->history($args),
            'leases' => $this->leaseDates(min(24, $args['months'] ?? 8)),
            'missing' => $this->missing($args),
            'tasks' => $this->assistant->ask(['kind' => 'tasks']),
        };
    }

    private function match(array $args, array $context): array
    {
        $query = $args['query'] ?? '';
        $selected = $context['requirementId'] ?? '';
        if ($query !== '' && $selected === '' && !$this->find('requirement', $query)) {
            $contacts = $this->find('contact', $query);
            $companies = $this->find('company', $query);
            if (count($contacts) + count($companies) > 1) {
                return ['kind' => 'clarify', 'message' => 'Which customer do you mean? Select their exact requirement.',
                    'records' => [...array_map(fn ($row) => $this->present('contact', $row), array_slice($contacts, 0, 10)),
                        ...array_map(fn ($row) => $this->present('company', $row), array_slice($companies, 0, 10))]];
            }
            $customers = $contacts ?: $companies;
            if ($customers) {
                $field = $contacts ? 'contact' : 'eliCompany';
                $id = $customers[0]->getId();
                $linked = array_values(array_filter($this->find('requirement', ''), fn (Entity $row) =>
                    $this->acl->checkField('RealEstateRequest', $field) && $row->get($field . 'Id') === $id));
                if (count($linked) === 1) $selected = $linked[0]->getId();
                else return ['kind' => 'clarify', 'message' => 'Select the exact requirement for this customer.',
                    'records' => array_map(fn ($row) => $this->present('requirement', $row), array_slice($linked, 0, 10))];
            }
        }
        $requirement = $this->resolve('requirement', $query, $selected);
        if (is_array($requirement)) return $requirement;
        $id = $requirement->getId();
        $propertyName = trim($args['property'] ?? '');
        if ($propertyName !== '' || !empty($context['propertyId']) && !empty($context['explain'])) {
            $property = $this->resolve('property', $propertyName, $context['propertyId'] ?? '');
            if (is_array($property)) return $property;
            $answer = $this->assistant->ask(['kind' => 'explain', 'requirementId' => $id,
                'propertyId' => $property->getId()]);
            $answer['kind'] = 'matches';
        } else {
            $answer = $this->assistant->ask(['kind' => 'matches', 'requirementId' => $id]);
        }
        $answer['source'] = ['id' => $id, 'name' => $requirement->get('name'), 'scope' => 'RealEstateRequest'];
        $answer['total'] = count($answer['matches']);
        return $answer;
    }

    private function resolve(string $scope, string $query, mixed $id = ''): Entity|array
    {
        if ($id !== '') {
            if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id)) {
                throw new BadRequest('Select a valid CRM record.');
            }
            $this->records->requireFields(self::SCOPES[$scope], ['name']);
            return $this->records->read(self::SCOPES[$scope], $id);
        }
        $hits = $query !== '' ? $this->find($scope, $query) : [];
        if (count($hits) !== 1) {
            return ['kind' => 'clarify', 'message' => !$hits && $query !== '' ?
                "That $scope is not in the CRM results. Check the name or select a record." :
                "Which $scope do you mean? Confirm the exact record.", 'records' => array_map(
                    fn (Entity $row) => $this->present($scope, $row), array_slice($hits, 0, 10))];
        }
        return $hits[0];
    }

    public function diagnostic(array $input): ?array
    {
        $question = trim((string) ($input['question'] ?? ''));
        if (preg_match('/^why (?:is|was) (.+?) (?:not (?:geocoded|on the map)|missing (?:a )?(?:map )?pin)[?.]*$/iu', $question, $parts)) {
            return $this->geocode(trim($parts[1]), $input['geocodePropertyId'] ?? '');
        }
        $matchQuestion = preg_match("/^(?:explain )?why (?:didn['’]t|doesn['’]t|did|does) (.+?) (?:not )?(?:match|fit)(?: (?:(?:for|against|with) )?(.+?))?[?.]*$/iu",
            $question, $parts) || preg_match('/^(?:explain )?why (?:is|was) (.+?) not (?:a )?(?:match|fit)(?: (?:for|against|with) (.+?))?[?.]*$/iu',
            $question, $parts);
        if (!$matchQuestion) return null;
        if (empty($input['requirementId']) && empty($parts[2])) {
            return ['kind' => 'clarify', 'message' => 'Which requirement should I compare this property against?',
                'needsRequirement' => true, 'records' => []];
        }
        return $this->match(['property' => $parts[1], 'query' => $parts[2] ?? ''], $input);
    }

    private function geocode(string $query, mixed $id = ''): array
    {
        if ($id !== '') {
            $property = $this->resolve('property', '', $id);
            $properties = $property instanceof Entity ? [$property] : [];
        } else {
            $properties = $query !== '' ? $this->find('property', $query) : [];
        }
        if (!$properties) {
            return ['kind' => 'clarify', 'message' => 'No readable property matches that address or name.', 'records' => []];
        }
        $records = [];
        foreach (array_slice($properties, 0, 10) as $property) {
            $facts = [];
            $missing = [];
            foreach (['addressStreet' => 'Street', 'addressCity' => 'City', 'addressState' => 'State',
                'addressPostalCode' => 'ZIP'] as $field => $label) {
                $value = trim((string) $this->value('property', $property, $field));
                $readable = $this->acl->checkField(self::SCOPES['property'], 'address');
                $facts[$label] = !$readable ? 'Unavailable' : ($value === '' ? 'Blank' : $value);
                if ($readable && $value === '') $missing[] = $label;
            }
            $status = trim((string) $this->value('property', $property, 'eliGeocodeStatus'));
            if (preg_match('/lookup unavailable/i', $status)) $status = 'Missing — address lookup is temporarily unavailable.';
            if (preg_match('/no exact .*address match/i', $status)) $status = 'Missing — no exact address match.';
            $latitude = $this->value('property', $property, 'eliLatitude');
            $longitude = $this->value('property', $property, 'eliLongitude');
            $requiredMissing = array_diff($missing, ['ZIP']);
            $reason = match (true) {
                PropertyLocation::valid($latitude, $longitude) => 'This property has a saved map pin.',
                (bool) $requiredMissing => 'Address incomplete. Blank required fields: ' . implode(', ', $requiredMissing) . '.',
                str_starts_with($status, 'Missing') => $status,
                default => 'No geocoding failure reason is recorded. Verify the address and retry.',
            };
            $record = $this->present('property', $property);
            $record['facts'] = $facts;
            $record['reason'] = $reason;
            $records[$record['id']] = $record;
        }
        return ['kind' => 'records', 'message' => count($properties) > 1 ?
            count($properties) . ' property records match. Review each record before choosing.' : 'Map diagnosis',
            'records' => array_values($records)];
    }

    private function lookup(array $args): array
    {
        $query = $args['query'] ?? '';
        $result = [];
        foreach (isset($args['scope']) ? [$args['scope']] : array_keys(self::SCOPES) as $scope) {
            foreach ($this->find($scope, $query) as $row) {
                foreach (['status' => 'status', 'dealType' => 'eliOffering', 'propertyType' => 'type',
                    'minDocks' => 'eliDocks', 'minSf' => 'eliAvailableSf', 'minHeight' => 'eliClearHeight',
                    'minDriveIns' => 'eliDriveIns'] as $filter => $field) {
                    if (!isset($args[$filter])) continue;
                    $value = $this->value($scope, $row, $field);
                    if ($value === null || $value === '' || (in_array($filter, self::NUMBERS, true)
                        ? !is_numeric($value) || $value < $args[$filter]
                        : strcasecmp((string) $value, $args[$filter]) !== 0)) continue 2;
                }
                $result[] = $this->present($scope, $row);
                if (count($result) === 20) break 2;
            }
        }
        return ['kind' => 'records', 'records' => $result];
    }

    private function history(array $args): array
    {
        $scope = $args['scope'] ?? 'contact';
        if (!in_array($scope, ['contact', 'company', 'property'], true)) throw new BadRequest('Select a customer or property.');
        $target = $this->resolve($scope, $args['query'] ?? '');
        if (is_array($target)) return $target;
        $source = $this->present($scope, $target);
        $result = [];
        foreach (['activity', 'note', 'task', 'showing', 'opportunity'] as $type) {
            foreach ($this->find($type, '') as $row) {
                $link = match ($scope) {
                    'contact' => $this->value($type, $row, 'contact'),
                    'property' => $this->value($type, $row, 'property'),
                    'company' => $this->value($type, $row, 'account'),
                };
                $parent = $this->value($type, $row, 'parent');
                if ($link === $target->getId() || ($parent === $target->getId() && $row->get('parentType') === self::SCOPES[$scope])) {
                    $result[] = $this->present($type, $row);
                }
            }
        }
        usort($result, static fn ($a, $b) => ($b['facts']['Date'] ?? $b['facts']['Due'] ?? '') <=> ($a['facts']['Date'] ?? $a['facts']['Due'] ?? ''));
        return ['kind' => 'records', 'source' => $source, 'records' => array_slice($result, 0, 20)];
    }

    private function leaseDates(int $months): array
    {
        $start = gmdate('Y-m-d');
        $end = (new \DateTimeImmutable($start))->modify("+$months months")->format('Y-m-d');
        $rows = [];
        foreach ($this->find('lease', '') as $lease) {
            $date = $this->value('lease', $lease, 'endsOn');
            if ($date && $date >= $start && $date <= $end) $rows[] = $this->present('lease', $lease);
        }
        usort($rows, static fn ($a, $b) => $a['facts']['Expiry date'] <=> $b['facts']['Expiry date']);
        return ['kind' => 'records', 'records' => array_slice($rows, 0, 20)];
    }

    private function missing(array $args): array
    {
        $rows = [];
        foreach (isset($args['scope']) ? [$args['scope']] : ['property', 'lease'] as $scope) {
            if (!in_array($scope, ['property', 'lease'], true)) throw new BadRequest('Choose properties or leases.');
            foreach ($this->find($scope, $args['query'] ?? '') as $row) {
                $issues = [];
                $fields = $scope === 'lease' ? ['tenantContactEmail' => 'Tenant email', 'endsOn' => 'Expiry date'] :
                    ['eliAvailableSf' => 'Available SF', 'eliClearHeight' => 'Clear height', 'eliDocks' => 'Docks',
                        'eliDriveIns' => 'Drive-ins', 'eliLatitude' => 'Latitude', 'eliLongitude' => 'Longitude',
                        'images' => 'Photos', 'status' => 'Status', 'eliOffering' => 'Deal type'];
                foreach ($fields as $field => $label) {
                    if (!$this->acl->checkField(self::SCOPES[$scope], $field)) continue;
                    $value = $field === 'images' ? $row->getLinkMultipleIdList('images') : $this->value($scope, $row, $field);
                    if ($value === null || $value === '' || $value === []) $issues[$label] = 'Missing';
                }
                $modified = $this->value($scope, $row, 'modifiedAt');
                if ($modified && $modified < gmdate('Y-m-d', strtotime('-180 days'))) $issues['Last updated'] = 'Over 180 days ago';
                if ($scope === 'property' && $this->acl->checkField(self::SCOPES[$scope], 'eliSaleQuote') &&
                    $this->acl->checkField(self::SCOPES[$scope], 'eliSaleBasis') &&
                    Matcher::hasAmbiguousQuote(['eliSaleQuote' => $row->get('eliSaleQuote'), 'eliSaleBasis' => $row->get('eliSaleBasis')])) {
                    $issues['Purchase price'] = 'Unverified quote';
                }
                if ($issues) $rows[] = $this->present($scope, $row, $issues);
                if (count($rows) === 20) break 2;
            }
        }
        return ['kind' => 'records', 'records' => $rows];
    }

    private function find(string $scope, string $query): array
    {
        $type = self::SCOPES[$scope];
        if (!$this->acl->checkScope($type, 'read') || !$this->acl->checkField($type, 'name')) return [];
        $terms = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $result = [];
        foreach ($this->records->visible($type) as $row) {
            $fields = ['name', ...($scope === 'property' ? ['addressStreet', 'addressCity'] : [])];
            $haystack = mb_strtolower(implode(' ', array_map(fn ($field) => (string) $this->value($scope, $row, $field), $fields)));
            foreach ($terms as $term) {
                if (!preg_match('/(?<![\p{L}\p{N}])' . preg_quote($term, '/') . '(?![\p{L}\p{N}])/u', $haystack)) continue 2;
            }
            $result[] = $row;
        }
        return $result;
    }

    private function value(string $scope, Entity $row, string $field): mixed
    {
        if (!$this->acl->checkField(self::SCOPES[$scope], str_starts_with($field, 'address') ? 'address' : $field)) return null;
        return $row->get(in_array($field, ['contact', 'property', 'parent', 'account'], true) ? $field . 'Id' : $field);
    }

    private function present(string $scope, Entity $row, array $facts = []): array
    {
        foreach (self::FIELDS[$scope] ?? [] as $field => $label) {
            $value = $this->value($scope, $row, $field);
            if (is_scalar($value) && $value !== '') $facts[$label] ??= mb_substr((string) $value, 0, 500);
        }
        return ['id' => $row->getId(), 'name' => $row->get('name'), 'scope' => self::SCOPES[$scope],
            'label' => ucfirst($scope), 'facts' => $facts];
    }
}
