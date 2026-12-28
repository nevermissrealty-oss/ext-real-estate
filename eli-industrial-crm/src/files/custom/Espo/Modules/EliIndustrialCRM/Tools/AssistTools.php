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
        'activity' => 'EliQuickActivity', 'note' => 'EliNote', 'lead' => 'Lead',
    ];

    private const FIELDS = [
        'property' => ['addressStreet' => 'Street', 'addressCity' => 'City', 'status' => 'Status',
            'eliOffering' => 'Deal type', 'type' => 'Property type', 'eliAvailableSf' => 'Available SF',
            ...PropertyArea::FIELDS,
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
        'lead' => ['eliStage' => 'Stage'],
        'activity' => ['loggedOn' => 'Date', 'communicationType' => 'Communication', 'notes' => 'Notes'],
        'note' => ['body' => 'Note'],
    ];

    // Used for provider declarations and server-side validation.
    private const TOOLS = [
        'search' => ['Search records by meaningful name/address/city words and explicit filters.',
            ['scope', 'query', 'status', 'dealType', 'propertyType', 'minDocks', 'minSf', 'minHeight', 'minDriveIns']],
        'geocode' => ['Explain why a property is or is not pinned. Extract only the property name or address.', ['query']],
        'match' => ['Find or explain eligibility. Extract the requirement name in query and the property name in property.',
            ['query', 'property']],
        'history' => ['Look up activity for a specific contact, company or property. Extract the name only.', ['query', 'scope']],
        'leases' => ['Find leases expiring within the requested number of months; defaults to eight.', ['months']],
        'missing' => ['Find missing or suspect property or lease data, optionally by name or town.', ['query', 'scope']],
        'tasks' => ['Find my open follow-up tasks.', []],
        'email_search' => ['Search the signed-in user’s read-only inbox. Copy the contact or company name and building address, name, or square footage literally from the question. Do not guess.', ['contact', 'property']],
    ];

    private const NUMBERS = ['minDocks', 'minSf', 'minHeight', 'minDriveIns', 'months'];

    public function __construct(private Records $records, private Acl $acl, private Assistant $assistant,
        private AssistInboxSearch $inbox) {}

    public function declarations(bool $action, bool $email = false): array
    {
        $result = [];
        $tools = match (true) {
            $action => ['match' => self::TOOLS['match']],
            $email => ['email_search' => self::TOOLS['email_search']],
            default => array_diff_key(self::TOOLS, ['email_search' => true]),
        };
        foreach ($tools as $name => [$description, $fields]) {
            if ($name === 'search') {
                $description .= ' For leads and opportunities, use an exact status: ' . implode(', ', DealStage::opportunityStages()) . '.';
            }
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
        if (!is_string($tool) || !isset(self::TOOLS[$tool]) || ($action && $tool !== 'match') || !is_array($args) ||
            ($tool === 'email_search' && (!is_string($context['question'] ?? null) || !AssistInboxSearch::requested($context['question'])))) {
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
            'match' => $this->matchTool($args, $context, $action),
            'history' => $this->history($args),
            'leases' => $this->leaseDates(min(24, $args['months'] ?? 8)),
            'missing' => $this->missing($args),
            'tasks' => $this->assistant->ask(['kind' => 'tasks']),
            'email_search' => $this->inbox->search($args, $context['question']),
        };
    }

    private function matchTool(array $args, array $context, bool $action): array
    {
        $answer = $this->match($args, $context, !$action);
        return !$action && $answer['kind'] === 'matches' && !isset($answer['verdict']) ?
            $this->formatRankedMatches($answer, 3) : $answer;
    }

    private function match(array $args, array $context, bool $preferPopulatedDuplicate): array
    {
        $requirement = $this->resolveRequirement($args['query'] ?? '', $context['requirementId'] ?? '');
        if (is_array($requirement)) return $requirement;
        $id = $requirement->getId();
        $propertyName = trim($args['property'] ?? '');
        $propertyId = $context['propertyId'] ?? '';
        $duplicateNotice = null;
        if ($propertyName !== '' || !empty($propertyId) && !empty($context['explain'])) {
            if ($preferPopulatedDuplicate && $propertyId === '' && $propertyName !== '') {
                [$property, $duplicateNotice] = $this->comparisonProperty($propertyName);
            } else {
                $property = $this->resolve('property', $propertyName, $propertyId);
            }
            if (is_array($property)) return $property;
            $answer = $this->assistant->ask(['kind' => 'explain', 'requirementId' => $id,
                'propertyId' => $property->getId()]);
            $answer['kind'] = 'matches';
        } else {
            $answer = $this->assistant->ask(['kind' => 'matches', 'requirementId' => $id]);
        }
        $answer['source'] = ['id' => $id, 'name' => $requirement->get('name'), 'scope' => 'RealEstateRequest'];
        $answer['total'] = count($answer['matches']);
        if ($propertyName !== '' || !empty($context['explain'])) {
            $notes = array_filter([$duplicateNotice, $this->requirementSizeWarning($requirement)]);
            if ($notes) $answer['message'] = implode(' ', $notes);
        }
        return $answer;
    }

    private function resolveRequirement(string $query, mixed $selected): Entity|array
    {
        if ($selected !== '') return $this->resolve('requirement', '', $selected);
        if (trim($query) === '') return $this->requirementChoice([]);

        $requirements = $this->find('requirement', '');
        $exact = $this->exactNames($requirements, $query);
        if ($exact) return $this->requirementChoice($exact);

        $customerQuery = preg_replace('/^(?:the )?(?:tenant )?requirement (?:for|of)\s+|^the\s+|\s+(?:tenant )?requirements?$/iu',
            '', trim($query));
        $customerQuery = trim($customerQuery ?? $query, " \t\n\r\0\x0B\"");
        $titleHits = $this->namedCandidates($requirements, $query);
        if (!$titleHits && $customerQuery !== $query) $titleHits = $this->namedCandidates($requirements, $customerQuery);

        $customers = ['eliCompany' => $this->namedCandidates($this->find('company', ''), $customerQuery)];
        if (!$customers['eliCompany'] && !$titleHits) {
            $customers['contact'] = $this->namedCandidates($this->find('contact', ''), $customerQuery);
        }
        $hits = [];
        foreach ($titleHits as $row) $hits[$row->getId()] = $row;
        $ambiguousCustomer = false;
        foreach ($customers as $field => $rows) {
            if (!$rows || !$this->acl->checkField(self::SCOPES['requirement'], $field)) continue;
            $ids = array_map(static fn (Entity $row) => $row->getId(), $rows);
            $ambiguousCustomer = $ambiguousCustomer || count($ids) > 1;
            foreach ($requirements as $row) {
                if (in_array($row->get($field . 'Id'), $ids, true)) $hits[$row->getId()] = $row;
            }
        }
        if ($ambiguousCustomer) {
            return ['kind' => 'clarify', 'message' => 'More than one customer matches. Choose the exact requirement.',
                'records' => $this->requirementLinks($hits), 'needsRequirement' => true];
        }
        if ($hits) return $this->requirementChoice(array_values($hits));
        if (array_filter($customers)) {
            return ['kind' => 'clarify', 'message' => 'This customer has no readable linked requirement. Choose a requirement.',
                'records' => [], 'needsRequirement' => true];
        }
        return ['kind' => 'clarify', 'message' => 'No readable requirement matches that title or customer. Choose a requirement.',
            'records' => [], 'needsRequirement' => true];
    }

    /** @param Entity[] $rows */
    private function requirementChoice(array $rows): Entity|array
    {
        if (count($rows) === 1) return $rows[0];
        return ['kind' => 'clarify', 'message' => $rows ?
            'More than one requirement matches. Choose the exact record.' : 'Choose the requirement to compare.',
            'records' => $this->requirementLinks($rows), 'needsRequirement' => true];
    }

    /** @param Entity[] $rows */
    private function requirementLinks(array $rows): array
    {
        return array_map(fn (Entity $row) => $this->present('requirement', $row), array_slice(array_values($rows), 0, 10));
    }

    /** @param Entity[] $rows */
    private function exactNames(array $rows, string $query): array
    {
        $words = $this->nameWords($query);
        if (!$words) return [];
        return array_values(array_filter($rows, fn (Entity $row) => $this->nameWords((string) $row->get('name')) === $words));
    }

    /** @param Entity[] $rows */
    private function namedCandidates(array $rows, string $query): array
    {
        $exact = $this->exactNames($rows, $query);
        if ($exact) return $exact;
        $words = $this->nameWords($query);
        if (!$words) return [];

        return array_values(array_filter($rows, function (Entity $row) use ($words): bool {
            $name = $this->nameWords((string) $row->get('name'));
            foreach ($words as $index => $word) {
                if (in_array($word, $name, true)) continue;
                if ($index !== array_key_last($words)) return false;
                foreach ($name as $candidate) {
                    if (ctype_digit($word) ? in_array($candidate, [$word . 'k', $word . 'sf'], true) :
                        mb_strlen($word) >= 3 && str_starts_with($candidate, $word)) return true;
                }
                return false;
            }
            return true;
        }));
    }

    private function nameWords(string $name): array
    {
        $name = preg_replace("/(?<=\p{L})['’]s\b/iu", '', mb_strtolower($name)) ?? '';
        $words = preg_split('/[^\p{L}\p{N}]+/u', $name, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_filter($words, static fn ($word) => $word !== 'and'));
    }

    private function requirementSizeWarning(Entity $requirement): ?string
    {
        // Only compare a title range with an explicit SF or thousands suffix.
        if (!preg_match('/\b(\d[\d,]*)\s*(k)?\s*[-–—]\s*(\d[\d,]*)\s*(k|sf)\b/iu',
            (string) $requirement->get('name'), $parts)) return null;
        $min = $this->value('requirement', $requirement, 'eliMinSf');
        $max = $this->value('requirement', $requirement, 'eliMaxSf');
        if (!is_numeric($min) || !is_numeric($max)) return null;

        $thousands = strtolower($parts[4]) === 'k';
        $titleMin = (int) str_replace(',', '', $parts[1]) * ($parts[2] !== '' || $thousands ? 1000 : 1);
        $titleMax = (int) str_replace(',', '', $parts[3]) * ($thousands ? 1000 : 1);
        if ($titleMin === (int) $min && $titleMax === (int) $max) return null;
        return sprintf('Size discrepancy: the title says %s–%s SF, but the saved size fields say %s–%s SF. The verdict uses the saved fields.',
            number_format($titleMin), number_format($titleMax), number_format((float) $min), number_format((float) $max));
    }

    private function comparisonProperty(string $query): array
    {
        $hits = $this->find('property', $query);
        if (count($hits) > 1 && $this->samePropertyAddress($hits)) {
            $populated = array_values(array_filter($hits, function (Entity $row): bool {
                foreach (['eliAvailableSf', ...array_keys(Matcher::SPECS)] as $field) {
                    $value = $this->value('property', $row, $field);
                    if ($value !== null && trim((string) $value) !== '') return true;
                }
                return false;
            }));
            if (count($populated) === 1) {
                $property = $populated[0];
                return [$property, sprintf(
                    '%d property records share this address. The verdict uses %s, the only one with recorded specs.',
                    count($hits), $property->get('name'),
                )];
            }
        }

        return [$this->recordChoice('property', $query, $hits), null];
    }

    /** @param Entity[] $properties */
    private function samePropertyAddress(array $properties): bool
    {
        foreach (['addressStreet', 'addressCity', 'addressState', 'addressPostalCode', 'addressCountry'] as $field) {
            $values = array_map(function (Entity $property) use ($field): string {
                $value = trim((string) $this->value('property', $property, $field));
                return mb_strtolower(preg_replace('/\s+/u', ' ', $value) ?? $value);
            }, $properties);
            $known = array_unique(array_filter($values, static fn (string $value) => $value !== ''));
            if (count($known) > 1 ||
                (in_array($field, ['addressStreet', 'addressCity'], true) && in_array('', $values, true))) {
                return false;
            }
        }
        return true;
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
        return $this->recordChoice($scope, $query, $query !== '' ? $this->find($scope, $query) : []);
    }

    /** @param Entity[] $hits */
    private function recordChoice(string $scope, string $query, array $hits): Entity|array
    {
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
        $selected = $input['requirementId'] ?? '';
        // Hark item 6: natural count phrasings. A named requirement routes to the
        // matcher (shared nearMiss definition); a town/county routes to a plain
        // status count filtered on the same town/county fields the matcher reads.
        if (preg_match('/^how many (?:properties|warehouses|buildings|spaces) are available\s+for\s+(.+?)[?.!]*$/iu', $question, $parts)) {
            return $this->rankedMatches($parts[1], $selected, 0);
        }
        $countPatterns = [
            '/^how many (?:properties|warehouses|buildings|spaces)(?:\s+do we have)?\s+(?:in|near|around)\s+(.+?)\s+(?:are\s+)?available[?.!]*$/iu',
            '/^how many available (?:properties|warehouses|buildings|spaces) (?:are there\s+)?(?:in|near|around)\s+(.+?)[?.!]*$/iu',
            '/^(?:how many|what(?:\'s| is) the (?:count|number) of|count(?: of)?|give me the (?:count|number) of)\s+(?:available\s+)?(?:properties|warehouses|buildings|spaces)(?:\s+(?:are\s+)?available)?(?:\s+(?:in|near|around)\s+(.+?))?[?.!]*$/iu',
        ];
        foreach ($countPatterns as $pattern) {
            if (preg_match($pattern, $question, $parts)) {
                if ($selected && empty($parts[1])) return $this->rankedMatches('', $selected, 0);
                return $this->availableCount(trim($parts[1] ?? ''));
            }
        }
        if (preg_match('/^how many (?:eligible )?matches (?:does|did) (.+?) (?:have|get)[?.!]*$/iu', $question, $parts) ||
            preg_match('/^how many (?:(?:eligible )?(?:properties|warehouses) (?:match|fit)|(?:eligible )?matches(?: are there)?)(?:\s+(?:for|against))?\s*(.*?)[?.!]*$/iu',
            $question, $parts)) {
            return $this->rankedMatches($parts[1], $selected, 0);
        }
        if (preg_match('/^(?:(?:show(?: me)?|list|find|give me|what are|which are) )?(?:the )?(?:top|best)(?: (\d+))?\s+(.+)$/iu',
            $question, $parts)) {
            $detail = preg_replace('/(?:[\s,;—-]+(?:and )?why|\s+with (?:criterion(?:-level)? |matching )?reasons)[?.!]*$/iu', '', $parts[2]);
            $detail = trim($detail, " \t?.!");
            $query = preg_replace('/^(?:matches|properties|warehouses)(?:\s+(?:for|against))?(?:\s+|$)|\s+(?:matches|properties|warehouses)$/iu', '', $detail);
            $query = preg_replace('/^(?:for|against)\s+/iu', '', trim($query));
            return $this->rankedMatches(trim($query), $selected, min(3, max(1, (int) ($parts[1] ?: 3))));
        }
        if (preg_match('/^(?:find|show(?: me)?|compare|list)\s+(?:the\s+)?(?:matches|properties|warehouses)\s+(?:for|against)\s+(.+?)[?.!]*$/iu',
            $question, $parts)) {
            return $this->rankedMatches($parts[1], $selected, 3);
        }
        if (preg_match('/^why (?:is|was) (.+?) (?:not (?:geocoded|on the map)|missing (?:a )?(?:map )?pin)[?.]*$/iu', $question, $parts)) {
            return $this->geocode(trim($parts[1]), $input['geocodePropertyId'] ?? '');
        }
        $matchQuestion = preg_match("/^(?:explain )?why (?:didn['’]t|doesn['’]t|did|does) (.+?) (?:not )?(?:match|fit)(?: (?:(?:for|against|with) )?(.+?))?[?.]*$/iu",
            $question, $parts) || preg_match('/^(?:explain )?why (?:is|was) (.+?) not (?:a )?(?:match|fit)(?: (?:for|against|with) (.+?))?[?.]*$/iu',
            $question, $parts) || preg_match('/^(?:explain )?why (.+?) (?:vs\.?|versus) (.+?)[?.]*$/iu', $question, $parts);
        if (!$matchQuestion) return null;
        if (empty($input['requirementId']) && empty($parts[2])) {
            return ['kind' => 'clarify', 'message' => 'Which requirement should I compare this property against?',
                'needsRequirement' => true, 'records' => []];
        }
        $query = trim($parts[2] ?? '');
        return $this->match(['property' => $parts[1], 'query' => $query], $input, true);
    }

    private function availableCount(string $location): array
    {
        $this->records->requireFields('RealEstateProperty', ['status', 'addressCity', 'eliCounty']);
        $needle = strtolower(trim(preg_replace('/\s+(county|nj|new jersey)$/iu', '', $location)));
        $count = 0;
        foreach ($this->records->visible('RealEstateProperty', ['status', 'addressCity', 'eliCounty']) as $property) {
            if ($property->get('status') !== 'Available') continue;
            if ($needle !== '') {
                $town = strtolower(trim((string) $property->get('addressCity')));
                $county = strtolower(trim(preg_replace('/\s+county$/iu', '', (string) $property->get('eliCounty'))));
                if ($town !== $needle && $county !== $needle) continue;
            }
            ++$count;
        }
        $where = $location === '' ? '' : " in $location";
        return ['kind' => 'availablePropertyCount', 'total' => $count,
            'message' => "$count properties are available$where. This counts properties you can see with CRM status Available"
                . ($location === '' ? '; no requirement or location filter was applied.'
                    : ", filtered to town/county matching \"$location\"; no requirement filter was applied.")];
    }

    private function rankedMatches(string $query, mixed $selected, int $limit): array
    {
        $answer = $this->match(['query' => $query], ['requirementId' => $selected], false);
        if ($answer['kind'] !== 'matches') return $answer;
        return $this->formatRankedMatches($answer, $limit);
    }

    private function formatRankedMatches(array $answer, int $limit): array
    {
        $answer['kind'] = 'rankedMatches';
        $answer['countOnly'] = $limit === 0;
        $answer['matches'] = array_slice($answer['matches'], 0, $limit);
        $answer['missingSpecCount'] = count(array_filter($answer['rejected'], static fn (array $row) => $row['missing']));
        $near = array_filter($answer['rejected'], static fn (array $row) => $row['nearMiss']);
        $answer['nearMissCount'] = count($near);
        if (!$answer['total'] && !$answer['missingCriteria'] && $answer['rejected']) {
            $rejected = $answer['rejected'];
            usort($rejected, static fn (array $a, array $b) =>
                [!empty($a['missing']), count($a['failed']) + count($a['missing']), -count($a['passed'])] <=>
                [!empty($b['missing']), count($b['failed']) + count($b['missing']), -count($b['passed'])]);
            $answer['closest'] = array_intersect_key($rejected[0], array_flip(['id', 'name', 'failed', 'missing']));
        }
        unset($answer['rejected']);
        return $answer;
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
            $statusField = in_array($scope, ['lead', 'opportunity'], true) ? 'eliStage' : 'status';
            $stages = $scope === 'opportunity' ? DealStage::opportunityStages() : DealStage::STAGES;
            if ($statusField === 'eliStage' && isset($args['status']) && !in_array($args['status'], $stages, true)) continue;
            foreach ($this->find($scope, $query) as $row) {
                foreach (['status' => $statusField, 'dealType' => 'eliOffering', 'propertyType' => 'type',
                    'minDocks' => 'eliDocks', 'minSf' => 'eliAvailableSf', 'minHeight' => 'eliClearHeight',
                    'minDriveIns' => 'eliDriveIns'] as $filter => $field) {
                    if (!isset($args[$filter])) continue;
                    $value = $this->value($scope, $row, $field);
                    if ($value === null || $value === '' || (in_array($filter, self::NUMBERS, true)
                        ? !is_numeric($value) || $value < $args[$filter]
                        : ($field === 'eliStage' ? $value !== $args[$filter]
                            : strcasecmp((string) $value, $args[$filter]) !== 0))) continue 2;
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
