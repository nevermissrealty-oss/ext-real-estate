<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\ORM\EntityManager;

final class MigrationImport
{
    private const NUMBERS = [
        'amount', 'eliAvailableSf', 'eliBuildingSf', 'eliClearHeight', 'eliDocks', 'eliDriveIns',
        'eliDivisibleMin', 'eliDivisibleMax', 'eliSaleTotal', 'eliSalePerSf', 'eliAskingRent',
        'eliPowerAmps', 'eliOfficePercent', 'eliParking', 'eliTrailerParking', 'eliMinSf', 'eliMaxSf',
    ];
    private const OPTIONS = [
        'eliOffering' => ['Sale', 'Lease', 'Both'], 'status' => ['Available', 'Leased', 'Sold', 'Off Market'],
        'eliDivisibility' => ['Whole', 'Divisible', 'Verify'], 'eliTransaction' => ['Buy', 'Lease'],
        'eliSaleBasis' => ['USD total', 'USD/SF', 'Unverified'], 'eliRentBasis' => ['USD/SF/year', 'USD/month', 'USD/year'],
        'eliSprinkler' => ['Yes', 'No'], 'eliYard' => ['Yes', 'No'], 'eliRail' => ['Yes', 'No'],
    ];

    public function __construct(
        private ImportMapping $mapping,
        private EntityManager $entities,
        private Records $records,
        private Fixtures $fixtures,
        private Config $config,
        private Acl $acl,
    ) {}

    public function preview(array $input): array
    {
        $this->assertAdmin();
        $plan = $this->plan($input);

        return $this->present($plan);
    }

    public function apply(array $input): array
    {
        $this->assertAdmin();
        if (getenv('ELI_PRIVATE_FIXTURE') !== '1' || ($input['synthetic'] ?? null) !== true) {
            throw new Forbidden('Only explicitly confirmed synthetic imports are enabled.');
        }
        $token = $input['previewToken'] ?? null;
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new BadRequest('Preview and approve the batch before applying it.');
        }
        return $this->fixtures->withFixtureLock(function () use ($input, $token): array {
            $plan = $this->plan($input);
            if (!hash_equals($this->token($plan), $token)) {
                throw new Conflict('Input or existing records changed. Run a fresh preview.');
            }
            $counts = $plan['counts'];
            $created = array_sum(array_column($counts, 'create'));
            if ($created === 0) {
                return $counts;
            }
            $batch = $this->records->save('EliImportBatch', [
                'name' => 'FAKE import — ' . gmdate('Y-m-d H:i:s') . ' UTC',
                'sourceLabel' => $plan['source'] === 'ghl' ? 'HighLevel' : 'Salesforce',
                'recordCount' => $created, 'importedAt' => gmdate('Y-m-d H:i:s'),
            ]);
            $batchId = $batch->getId();
            $this->fixtures->register($batch, $batchId);
            $ids = [];
            foreach ($plan['rows'] as $key => $row) {
                if ($row['existing']) {
                    $ids[$key] = $row['existing'];
                    continue;
                }
                if ($row['errors']) {
                    continue;
                }
                $values = $row['values'];
                $contact = null;
                foreach ($row['refs'] as $field => $dependency) {
                    $id = $ids[$dependency] ?? $this->existing($dependency);
                    if (!$id) {
                        throw new Conflict('A linked record changed. Preview again.');
                    }
                    if ($field === '@contact') {
                        $contact = $id;
                    } else {
                        $values[$field] = $id;
                    }
                }
                $record = $this->records->save($row['scope'], $values, options: ['silent' => true]);
                if ($contact) {
                    $this->entities->getRDBRepository('Opportunity')->getRelation($record, 'contacts')->relateById($contact);
                }
                $ids[$key] = $record->getId();
                $this->fixtures->register($record, $batchId);
                $link = $this->records->save('EliImportLink', [
                    'name' => 'FAKE migration source link', 'sourceKey' => $key, 'targetId' => $record->getId(),
                    'targetType' => $row['scope'],
                ]);
                $this->fixtures->register($link, $batchId);
                if ($row['kind'] === 'contacts' && isset($values['emailAddress'])) {
                    $email = $this->entities->getRDBRepository('EmailAddress')->where([
                        'lower' => strtolower($values['emailAddress']),
                    ])->findOne();
                    if ($email && !$this->fixtures->contains('EmailAddress', $email->getId())) {
                        $this->fixtures->register($email, $batchId);
                    }
                }
            }
            return $counts;
        });
    }

    public function batches(): array
    {
        $this->assertAdmin();
        $batches = [];
        foreach ($this->entities->getRDBRepository('EliImportBatch')->order('importedAt', 'DESC')->find() as $batch) {
            $batches[] = [
                'id' => $batch->getId(), 'name' => $batch->get('name'),
                'source' => $batch->get('sourceLabel'), 'count' => $batch->get('recordCount'),
            ];
        }
        return $batches;
    }

    public function undo(array $input): array
    {
        $this->assertAdmin();
        if (getenv('ELI_PRIVATE_FIXTURE') !== '1' || ($input['confirmation'] ?? null) !== 'UNDO FAKE IMPORT') {
            throw new Forbidden('Confirm undo for this synthetic batch.');
        }
        $id = $input['id'] ?? null;
        if (!is_string($id) || !$this->entities->getEntityById('EliImportBatch', $id)) {
            throw new BadRequest('This synthetic import batch is no longer available.');
        }
        return $this->fixtures->deleteImportBatch($id);
    }

    private function plan(array $input): array
    {
        $source = $input['source'] ?? null;
        $namespace = $input['namespace'] ?? null;
        $files = $input['files'] ?? null;
        if (!in_array($source, ['ghl', 'salesforce'], true) || !is_string($namespace) ||
            !preg_match('/^[a-zA-Z0-9_-]{2,40}$/D', $namespace) || !is_array($files) || !$files || count($files) > 8) {
            throw new BadRequest('Choose a source, a stable account/org key, and up to eight typed CSV files.');
        }
        $total = 0;
        $sets = [];
        foreach ($files as $file) {
            $file = (array) $file;
            $kind = $file['kind'] ?? null;
            $csv = $file['csv'] ?? null;
            if (!is_string($kind) || !isset(ImportMapping::TYPES[$kind]) || isset($sets[$kind]) || !is_string($csv)) {
                throw new BadRequest('Select a different supported record type for each CSV.');
            }
            $total += strlen($csv);
            if ($total > 2_000_000) {
                throw new BadRequest('This preview supports up to 2 MB of CSV data per batch.');
            }
            [$headers, $rows] = $this->csv($csv);
            $allowed = $this->mapping->fields($kind, $source);
            $map = isset($file['mapping']) ? (array) $file['mapping'] : $this->mapping->suggest($kind, $source, $headers);
            $used = [];
            foreach ($map as $field => $header) {
                if (!isset($allowed[$field]) || !is_string($header) || !in_array($header, $headers, true) || isset($used[$header])) {
                    throw new BadRequest('The mapping contains an invalid or repeated column.');
                }
                $used[$header] = true;
            }
            $sets[$kind] = compact('headers', 'rows', 'map', 'allowed');
        }

        $rows = [];
        $counts = [];
        $summary = [];
        $emails = [];
        $prefix = $source . ':' . strtolower($namespace) . ':';
        foreach (ImportMapping::TYPES as $kind => $scope) {
            if (!isset($sets[$kind])) {
                continue;
            }
            $set = $sets[$kind];
            $summary[$kind] = ['headers' => $set['headers'], 'mapping' => (object) $set['map'], 'fields' => array_keys($set['allowed'])];
            $counts[$kind] = ['create' => 0, 'skip' => 0, 'review' => 0];
            $identities = [];
            foreach ($set['rows'] as $columns) {
                $id = trim($columns[$set['map']['externalId'] ?? ''] ?? '');
                $identities[$id] = ($identities[$id] ?? 0) + 1;
            }
            foreach ($set['rows'] as $index => $columns) {
                $mapped = [];
                foreach ($set['map'] as $field => $header) {
                    $mapped[$field] = trim($columns[$header]);
                }
                $external = $mapped['externalId'] ?? '';
                unset($mapped['externalId']);
                $key = $this->key($prefix, $kind, $external);
                $errors = [];
                $warnings = [];
                $refs = [];
                $references = [];
                $existing = null;
                if ($external === '' || strlen($external) > 128 || $identities[$external] > 1) {
                    $errors[] = 'A unique source record ID is required.';
                    $key .= ":row$index";
                } else {
                    $existing = $this->existing($key);
                }
                foreach (ImportMapping::LINKS[$kind] as $inputField => [$targetKind, $field]) {
                    $ref = $mapped[$inputField] ?? '';
                    unset($mapped[$inputField]);
                    if ($ref === '') {
                        continue;
                    }
                    $references[$inputField] = $ref;
                    $dependency = $this->key($prefix, $targetKind, $ref);
                    if ((!isset($rows[$dependency]) || ($rows[$dependency]['errors'] && !$rows[$dependency]['existing'])) &&
                        !$this->existing($dependency)) {
                        $errors[] = 'Unresolved ' . strtolower(preg_replace('/(?<!^)[A-Z]/', ' $0',
                            preg_replace('/Ref$/', '', $inputField))) . ' link.';
                    } else {
                        $refs[$field] = $dependency;
                    }
                }
                $values = $this->validatedValues($kind, $mapped, $refs, $errors, $warnings);
                if (!$existing && $kind === 'contacts' && isset($values['emailAddress'])) {
                    $emailKey = strtolower($values['emailAddress']);
                    $emailRepo = $this->entities->getRDBRepository('EmailAddress');
                    if (isset($emails[$emailKey]) || $emailRepo->where(['lower' => $emailKey])->findOne()) {
                        $errors[] = 'This email already appears in Espo or earlier in the batch; review the duplicate manually.';
                    }
                    $emails[$emailKey] = true;
                }
                $action = $existing ? 'skip' : ($errors ? 'review' : 'create');
                ++$counts[$kind][$action];
                $rows[$key] = [
                    'kind' => $kind, 'scope' => $scope, 'row' => $index + 2, 'externalId' => $external,
                    'values' => $values, 'refs' => $refs, 'references' => $references, 'existing' => $existing,
                    'action' => $action, 'errors' => $errors, 'warnings' => $warnings,
                ];
            }
        }
        return ['source' => $source, 'namespace' => $namespace, 'files' => $summary, 'counts' => $counts, 'rows' => $rows];
    }

    public function validatedValues(string $kind, array $mapped, array $refs, array &$errors, array &$warnings, bool $synthetic = true): array
    {
        $values = [];
        foreach ($mapped as $field => $value) {
            if ($value === '') {
                continue;
            }
            $label = strtolower(preg_replace('/(?<!^)[A-Z]/', ' $0', preg_replace('/^eli/', '', $field)));
            if (isset(self::OPTIONS[$field])) {
                foreach (self::OPTIONS[$field] as $option) {
                    if (strcasecmp($value, $option) === 0) {
                        $value = $option;
                        break;
                    }
                }
            }
            if (isset(PropertyArea::PARTS[$field])) {
                if (!preg_match('/^\d+(?:\.0+)?$/D', $value) || (float) $value > PropertyArea::MAX) {
                    $errors[] = 'Enter a non-negative whole number for ' . PropertyArea::PARTS[$field] . '.';
                    continue;
                }
                $value = (int) $value;
            } elseif (in_array($field, self::NUMBERS, true)) {
                if (!preg_match('/^\d+(?:\.\d+)?$/D', $value) || !is_finite((float) $value)) {
                    $errors[] = "Enter an unambiguous non-negative number for $label.";
                    continue;
                }
                $value = (float) $value;
            }
            if (isset(self::OPTIONS[$field]) && !in_array($value, self::OPTIONS[$field], true)) {
                $errors[] = ucfirst($label) . " needs a destination value: " . implode(', ', self::OPTIONS[$field]) . '.';
                continue;
            }
            if (!$synthetic && in_array($field, ['closeDate', 'dateEndDate'], true)) {
                $date = SpreadsheetRows::date($value);
                if ($date === null) {
                    $errors[] = ucfirst($label) . ' is invalid. Use YYYY-MM-DD or an unambiguous date with a four-digit year.';
                    continue;
                }
                $value = $date;
            }
            if (in_array($field, ['closeDate', 'dateEndDate'], true) &&
                (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) ||
                    !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)))) {
                $errors[] = ucfirst($label) . " must use YYYY-MM-DD.";
                continue;
            }
            $values[$field] = $value;
        }
        if ($kind === 'properties') {
            $values += ['type' => 'Warehouse', 'status' => 'Off Market'];
            if (Matcher::hasAmbiguousQuote($values)) {
                unset($values['eliSaleTotal'], $values['eliSalePerSf']);
                $warnings[] = 'Unverified sale quote retained as text; numeric sale prices remain blank.';
            }
        }
        if (in_array($kind, ['contacts', 'leads'], true)) {
            if (empty($values['lastName'])) {
                $errors[] = 'Last name is required.';
            }
            if (isset($values['emailAddress']) && (!filter_var($values['emailAddress'], FILTER_VALIDATE_EMAIL) ||
                ($synthetic && !str_ends_with(strtolower($values['emailAddress']), '@example.invalid')))) {
                $errors[] = $synthetic ? 'Use a synthetic email ending in @example.invalid.' : 'Enter a valid email address.';
            }
        } else {
            if (empty($values['name'])) {
                $errors[] = 'Name is required.';
            }
            if ($synthetic && isset($values['name']) && !str_starts_with($values['name'], 'FAKE ')) {
                $values['name'] = 'FAKE ' . $values['name'];
            }
        }
        if ($synthetic && in_array($kind, ['contacts', 'leads'], true) && isset($values['lastName']) && !str_starts_with($values['lastName'], 'FAKE ')) {
            $values['lastName'] = 'FAKE ' . $values['lastName'];
        }
        if (in_array($kind, ['listings', 'notes'], true) && !isset($refs['propertyId'])) {
            $errors[] = 'A linked Property is required.';
        }
        if ($kind === 'notes' && empty($values['body'])) {
            $errors[] = 'Note text is required.';
        }
        if ($kind === 'requirements' && !isset($refs['contactId']) && !isset($refs['eliCompanyId'])) {
            $errors[] = 'Link a Contact or Company.';
        }
        if ($kind === 'listings') {
            $values['status'] = 'Draft';
        }
        if ($kind === 'tasks' && isset($refs['parentId'])) {
            $values['parentType'] = 'RealEstateProperty';
        }
        if ($kind === 'opportunities') {
            if (!isset($refs['accountId']) && !isset($refs['@contact'])) {
                $errors[] = 'Link a Contact or Company to this opportunity.';
            }
            $pipeline = DealStage::importPipeline($values['eliPipeline'] ?? null);
            if (!$pipeline) {
                $errors[] = 'Choose an exact representation pipeline.';
            } else {
                if (!empty($values['eliStage']) && $values['eliStage'] !== DealStage::NEW) {
                    $warnings[] = 'New opportunities enter at New leads. The spreadsheet stage will not be applied.';
                }
                $values['eliPipeline'] = $pipeline;
                $values['eliStage'] = DealStage::NEW;
            }
        }
        if ($kind === 'requirements' && isset($values['eliMinSf'], $values['eliMaxSf']) &&
            $values['eliMinSf'] > $values['eliMaxSf']) {
            $errors[] = 'Minimum SF cannot exceed maximum SF.';
        }
        return $values;
    }

    private function existing(string $key): ?string
    {
        $link = $this->entities->getRDBRepository('EliImportLink')->where(['sourceKey' => $key])->findOne();
        if (!$link || !$this->entities->getEntityById($link->get('targetType'), $link->get('targetId'))) {
            return null;
        }
        return $link->get('targetId');
    }

    private function csv(string $contents): array
    {
        if (!mb_check_encoding($contents, 'UTF-8')) {
            throw new BadRequest('Save exports as UTF-8 CSV.');
        }
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents);
        rewind($stream);
        try {
            $headers = array_map(static fn ($field) => trim((string) $field), fgetcsv($stream, escape: '') ?: []);
            if (!$headers || in_array('', $headers, true) || count($headers) !== count(array_unique($headers)) || count($headers) > 120) {
                throw new BadRequest('CSV headers must be nonblank and unique, with at most 120 columns.');
            }
            $rows = [];
            while (($fields = fgetcsv($stream, escape: '')) !== false) {
                if ($fields === [null]) {
                    continue;
                }
                if (count($fields) !== count($headers) || count($rows) >= 500) {
                    throw new BadRequest('CSV rows must match the header and each file can contain at most 500 rows.');
                }
                $rows[] = array_combine($headers, $fields);
            }
            return [$headers, $rows];
        } finally {
            fclose($stream);
        }
    }

    private function key(string $prefix, string $kind, string $id): string
    {
        return hash('sha256', $prefix . $kind . ':' . $id);
    }

    private function token(array $plan): string
    {
        return hash_hmac('sha256', json_encode($plan, JSON_THROW_ON_ERROR), $this->config->get('cryptKey'));
    }

    private function present(array $plan): array
    {
        $plan['previewToken'] = $this->token($plan);
        $plan['rows'] = array_values($plan['rows']);
        return $plan;
    }

    private function assertAdmin(): void
    {
        if (!$this->acl->checkAdmin()) {
            throw new Forbidden();
        }
    }
}
