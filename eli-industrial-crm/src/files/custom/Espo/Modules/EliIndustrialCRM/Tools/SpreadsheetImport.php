<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\Modules\EliIndustrialCRM\Classes\DuplicateWhereBuilders\ContactIdentity;
use Espo\Modules\EliIndustrialCRM\Classes\DuplicateWhereBuilders\PropertyAddress;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use PDOException;

final class SpreadsheetImport
{
    private const BATCH = 'EliSpreadsheetBatch';
    private const ENTRY = 'EliSpreadsheetEntry';
    private const SAVE = ['silent' => true, PropertyLocation::SAVE_OPTION => true];

    public function __construct(
        private ImportMapping $mapping,
        private MigrationImport $validation,
        private SpreadsheetRows $reader,
        private SpreadsheetJournal $journal,
        private EntityManager $entities,
        private Records $records,
        private Fixtures $fixtures,
        private Config $config,
        private Acl $acl,
        private User $user,
    ) {}

    public function access(): void
    {
        if (getenv('ELI_SPREADSHEET_IMPORT_ENABLED') !== '1') {
            throw new Forbidden('Ask your CRM administrator to enable spreadsheet imports.');
        }
        $joseph = trim((string) (getenv('ELI_IMPORT_ADMIN_USERNAME') ?: getenv('ELI_GOOGLE_JOSEPH_USERNAME')));
        if (($this->user->isRegular() && $this->user->getId() === $this->config->get('eliApproverId')) ||
            ($this->acl->checkAdmin() && $joseph !== '' && $this->user->get('userName') === $joseph)) return;
        throw new Forbidden('Spreadsheet import is limited to the configured broker and administrator.');
    }

    public function preview(array $input): array
    {
        $this->access();
        $plan = $this->plan($input);
        $reviewId = bin2hex(random_bytes(16));
        $expires = time() + 1800;
        return $this->previewData($plan) + ['token' => $this->token($plan, $reviewId, $expires),
            'reviewId' => $reviewId, 'expires' => $expires];
    }

    public function apply(array $input): array
    {
        $this->access();
        $token = $input['token'] ?? '';
        $reviewId = $input['reviewId'] ?? '';
        $expires = $input['expires'] ?? 0;
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token) ||
            !is_string($reviewId) || !preg_match('/^[a-f0-9]{32}$/D', $reviewId) || !is_int($expires) ||
            ($input['confirmed'] ?? false) !== true) {
            throw new BadRequest('Review the spreadsheet and confirm the import.');
        }
        return $this->journal->atomic(function () use ($input, $token, $reviewId, $expires): array {
            $key = hash('sha256', $this->user->getId() . ':' . $token);
            $existing = $this->entities->getRDBRepository(self::BATCH)->where(['confirmationKey' => $key])->findOne();
            if ($existing) return $this->batchData($existing) + ['replayed' => true];
            if ($expires < time()) throw new Conflict('This review expired. Preview your spreadsheet again.');
            $plan = $this->plan($input, true);
            if (!hash_equals($this->token($plan, $reviewId, $expires), $token)) {
                throw new Conflict('The file, choices, or CRM records changed. Review a fresh preview.');
            }
            $batch = $this->entities->getNewEntity(self::BATCH);
            $batch->set(['name' => $plan['file'], 'recordKind' => $plan['kind'], 'sheetName' => $plan['sheet'],
                'fileDigest' => $plan['digest'], 'confirmationKey' => $key, 'assignedUserId' => $this->user->getId(),
                'importedAt' => gmdate('Y-m-d H:i:s')]);
            $this->entities->saveEntity($batch, self::SAVE);
            // Record every approved update's before-image before the first CRM write.
            $snapshots = [];
            foreach ($plan['rows'] as $row) {
                if ($row['action'] !== 'update' || $row['errors']) continue;
                $target = $this->records->read($plan['scope'], $row['target']);
                $before = $this->journal->row($plan['scope'], $row['target'], true);
                if (!$this->acl->checkEntityEdit($target) || $this->journal->fingerprint($before) !== $row['version']) {
                    throw new Conflict('A record changed after preview. Run a fresh preview.');
                }
                $entry = $this->entry($plan['scope'], $batch->getId(), $row['line']);
                $entry->set(['recordKey' => $row['target'], 'beforeImage' => $this->journal->seal($before)]);
                $this->entities->saveEntity($entry, self::SAVE);
                $snapshots[$row['line']] = $entry;
            }
            $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'empty' => $plan['empty']];
            $issues = [];
            foreach ($plan['rows'] as $row) {
                if ($row['errors']) {
                    $counts['errors']++;
                    $issues[] = ['row' => $row['line'], 'result' => 'Error', 'reasons' => $row['errors']];
                    continue;
                }
                if ($row['action'] === 'skip') {
                    $counts['skipped']++;
                    $issues[] = ['row' => $row['line'], 'result' => 'Skipped',
                        'reasons' => [$row['duplicate'] ?: 'Skipped in the preview.']];
                    continue;
                }
                try {
                    $this->entities->getTransactionManager()->run(fn () => $this->writeRow($plan['scope'], $batch->getId(), $row, $snapshots[$row['line']] ?? null));
                    $counts[$row['action'] === 'update' ? 'updated' : 'created']++;
                } catch (BadRequest $error) {
                    $counts['errors']++;
                    $issues[] = ['row' => $row['line'], 'result' => 'Error',
                        'reasons' => ['The CRM could not validate this row. Review its fields and links.']];
                } catch (PDOException $error) {
                    if (!in_array((string) $error->getCode(), ['22001', '22003', '23000'], true)) throw $error;
                    $counts['errors']++;
                    $issues[] = ['row' => $row['line'], 'result' => 'Error',
                        'reasons' => ['A value exceeds a CRM field limit or conflicts with an existing record.']];
                }
            }
            $batch->set(['resultJson' => json_encode(['counts' => $counts, 'issues' => $issues], JSON_THROW_ON_ERROR)]);
            $this->entities->saveEntity($batch, self::SAVE);
            return $this->batchData($batch);
        });
    }

    public function history(?string $offset): array
    {
        $this->access();
        if ($offset !== null && !preg_match('/^\d{1,6}$/D', $offset)) throw new BadRequest('Choose a valid history page.');
        $repo = $this->entities->getRDBRepository(self::BATCH);
        if (!$this->acl->checkAdmin()) $repo = $repo->where(['assignedUserId' => $this->user->getId()]);
        $rows = iterator_to_array($repo->order('importedAt', 'DESC')->order('id', 'DESC')->limit((int) $offset, 26)->find(), false);
        return ['batches' => array_map($this->batchData(...), array_slice($rows, 0, 25)), 'hasMore' => count($rows) > 25];
    }

    public function undo(array $input): array
    {
        $this->access();
        $id = $input['id'] ?? '';
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id)) throw new BadRequest('Choose an import to undo.');
        return $this->journal->atomic(function () use ($id): array {
            $batch = $this->entities->getRDBRepository(self::BATCH)->where(['id' => $id])->forUpdate()->findOne();
            if (!$batch || (!$this->acl->checkAdmin() && $batch->get('assignedUserId') !== $this->user->getId())) throw new Forbidden();
            if ($batch->get('undoneAt')) return $this->batchData($batch);
            $entries = $this->entities->getRDBRepository(self::ENTRY)->where(['batchKey' => $id])->find();
            $created = $verified = [];
            foreach ($entries as $entry) {
                if (!$entry->get('postDigest')) continue;
                $scope = $entry->get('recordScope');
                $recordId = $entry->get('recordKey');
                $current = $this->journal->row($scope, $recordId, true);
                if (!$current) throw new Conflict('An imported record is missing. Nothing was undone.');
                $record = $this->records->read($scope, $recordId);
                if (!$this->acl->checkEntityEdit($record) ||
                    !hash_equals($entry->get('postDigest'), $this->journal->fingerprint($current))) {
                    throw new Conflict('A record changed after import. Nothing was undone.');
                }
                $verified[] = [$entry, $current, $record];
                if (!$entry->get('beforeImage')) $created[$recordId] = true;
            }
            if ($created) {
                foreach ($this->entities->getRDBRepository('EliAssistShortlist')->forUpdate()->find() as $shortlist) {
                    if (array_intersect(array_keys($created), $shortlist->get('propertyIds') ?? [])) {
                        throw new Conflict('A saved shortlist uses an imported property. Nothing was undone.');
                    }
                }
            }
            $this->fixtures->assertNoRetainedReferences($created);
            foreach (array_reverse($verified) as [$entry, $current, $record]) {
                if ($entry->get('beforeImage')) {
                    $this->journal->restore($record->getEntityType(), $record->getId(), $entry->get('beforeImage'), $current);
                } else {
                    $this->entities->removeEntity($record, ['silent' => true]);
                }
            }
            $batch->set(['undoneAt' => gmdate('Y-m-d H:i:s'), 'undoneBy' => $this->user->getId()]);
            $this->entities->saveEntity($batch, self::SAVE);
            return $this->batchData($batch);
        });
    }

    private function entry(string $scope, string $batch, int $line): Entity
    {
        $entry = $this->entities->getNewEntity(self::ENTRY);
        $entry->set(['name' => 'Spreadsheet snapshot', 'batchKey' => $batch, 'recordScope' => $scope, 'lineNumber' => $line]);
        return $entry;
    }

    private function writeRow(string $scope, string $batch, array $row, ?Entity $entry): void
    {
        $options = $scope === 'RealEstateProperty' ? ['silent' => true] : self::SAVE;
        $entry ??= $this->entry($scope, $batch, $row['line']);
        if ($row['action'] === 'update') {
            $target = $this->records->read($scope, $row['target']);
            $changes = array_column($row['changes'], 'after', 'field');
            $target->set($changes);
            $this->entities->saveEntity($target, $options);
        } else {
            $values = $row['values'] + $row['links'];
            $contact = $values['@contact'] ?? null;
            unset($values['@contact']);
            $target = $this->records->save($scope, $values, options: $options);
            if ($contact) {
                $this->entities->getRDBRepository($scope)->getRelation($target, 'contacts')->relateById($contact);
            }
            if ($scope === 'Contact' && isset($values['accountId'])) {
                $this->entities->getRDBRepository($scope)->getRelation($target, 'accounts')->relateById($values['accountId']);
            }
            $entry->set('recordKey', $target->getId());
        }
        $entry->set('postDigest', $this->journal->fingerprint($this->journal->row($scope, $target->getId(), true)));
        $this->entities->saveEntity($entry, self::SAVE);
    }

    private function plan(array $input, bool $lock = false): array
    {
        $file = $input['file'] ?? '';
        $kind = $input['kind'] ?? '';
        $sheet = $input['sheet'] ?? '';
        $contents = $input['contents'] ?? null;
        if (!is_string($file) || mb_strlen($file) > 200 || preg_match('~[\\\\/\pC]~u', $file) ||
            !is_string($kind) || !isset(ImportMapping::TYPES[$kind]) || !is_string($sheet) || mb_strlen($sheet) > 120) {
            throw new BadRequest('Choose a spreadsheet and the kind of record it contains.');
        }
        $scope = ImportMapping::TYPES[$kind];
        if (!$this->acl->checkScope($scope, 'create') || !$this->acl->checkScope($scope, 'read')) {
            throw new Forbidden('Your role cannot import this record type.');
        }
        [$sheet, $headers, $source, $empty, $rowErrors] = $this->reader->read($file, $contents, $sheet);
        $allowed = $this->mapping->fields($kind, 'spreadsheet');
        $mapping = isset($input['mapping']) ? (array) $input['mapping'] : $this->mapping->suggest($kind, 'spreadsheet', $headers);
        $decisions = isset($input['decisions']) ? (array) $input['decisions'] : [];
        if (count($decisions) > 500 || count($mapping) !== count(array_unique($mapping, SORT_REGULAR))) {
            throw new BadRequest('Review the row choices and use each column only once.');
        }
        foreach ($mapping as $field => $column) {
            if (!isset($allowed[$field]) || !is_string($column) || !in_array($column, $headers, true)) {
                throw new BadRequest('Choose a valid column for each mapped field.');
            }
        }

        $targets = $this->index($scope, $kind);
        $lookup = [];
        $rows = $seen = $selectedUpdates = [];
        foreach ($source as $line => $columns) {
            $mapped = [];
            foreach ($mapping as $field => $column) $mapped[$field] = $columns[$column];
            $errors = isset($rowErrors[$line]) ? [$rowErrors[$line]] : [];
            $warnings = [];
            $links = [];
            $linkedNames = [];
            foreach (ImportMapping::LINKS[$kind] as $field => [$targetKind, $attribute]) {
                $name = $mapped[$field] ?? '';
                unset($mapped[$field]);
                if ($name === '') continue;
                $type = ImportMapping::TYPES[$targetKind];
                if (!isset($lookup[$type])) {
                    $lookup[$type] = [];
                    if ($this->acl->checkScope($type, 'read') && $this->acl->checkField($type, 'name')) {
                        foreach ($this->records->visible($type) as $record) $lookup[$type][$this->normalize((string) $record->get('name'))][] = $record;
                    }
                }
                $matches = $lookup[$type][$this->normalize($name)] ?? [];
                if (count($matches) !== 1) {
                    $errors[] = 'No unique accessible ' . rtrim($targetKind, 's') . ' matches the linked name.';
                    continue;
                }
                $match = $matches[0];
                if ($lock && !$this->entities->getRDBRepository($type)->where(['id' => $match->getId()])->forUpdate()->findOne()) {
                    throw new Conflict('A linked record changed. Preview again.');
                }
                $links[$attribute] = $match->getId();
                $linkedNames[$field] = $match->get('name');
            }
            $values = $this->validation->validatedValues($kind, $mapped, $links, $errors, $warnings, false);
            if (isset($values['phoneNumber'])) {
                $phone = $values['phoneNumber'];
                $digits = preg_replace('/\D/', '', $phone);
                if (preg_match('~^\+?[0-9(). /-]+$~D', $phone) &&
                    ((strlen($digits) === 10 && !str_starts_with($phone, '+')) ||
                    (strlen($digits) === 11 && str_starts_with($digits, '1')) ||
                    (str_starts_with($phone, '+') && preg_match('/^[1-9][0-9]{7,14}$/D', $digits)))) {
                    $values['phoneNumber'] = '+' . (strlen($digits) === 10 && !str_starts_with($phone, '+') ? '1' : '') . $digits;
                } else {
                    $errors[] = 'Use a ten-digit US phone number or include the international calling code with +.';
                }
            }
            if (isset($values['website']) && (!filter_var($values['website'], FILTER_VALIDATE_URL) ||
                !in_array(strtolower((string) parse_url($values['website'], PHP_URL_SCHEME)), ['http', 'https'], true))) {
                $errors[] = 'Enter a website starting with http:// or https://.';
            }
            if ($kind === 'requirements' && isset($values['name'])) {
                // Espo issues the Requirement number itself. Keep the submitted name as its description.
                $values['description'] = $values['name'];
                $warnings[] = 'The CRM assigns a Requirement number. Your submitted name is kept in its description.';
                unset($values['name']);
            }
            foreach ($values + $links as $field => $value) {
                $label = $this->aclField($field);
                if (!$this->acl->checkField($scope, $label, 'edit')) $errors[] = 'Your role cannot write one or more mapped fields.';
                if (is_string($value) && mb_strlen($value) > (in_array($field, ['description', 'body'], true) ? 4000 : 255)) {
                    $errors[] = 'A mapped value is too long for its CRM field.';
                }
            }
            $keys = $this->keys($kind, $values);
            $candidates = $earlier = [];
            foreach ($keys as $key) {
                foreach ($targets[$key] ?? [] as $candidate) $candidates[$candidate] = true;
                if (isset($seen[$key])) $earlier[$seen[$key]] = true;
            }
            if (!$errors) foreach ($keys as $key) $seen[$key] ??= $line;
            $duplicate = $candidates ? 'Matches an existing CRM record.' : ($earlier ? 'Matches spreadsheet row ' . array_key_first($earlier) . '.' : '');
            $target = count($candidates) === 1 && !$earlier ? (string) array_key_first($candidates) : null;
            $record = $target ? $this->entities->getEntityById($scope, $target) : null;
            $changes = [];
            $version = null;
            $targetName = null;
            $visibleTarget = $record && $this->acl->checkEntityRead($record) ? $record->getId() : null;
            if ($visibleTarget && $this->acl->checkField($scope, 'name')) $targetName = $record->get('name');
            if ($visibleTarget && $this->acl->checkEntityEdit($record)) {
                $version = $this->journal->fingerprint($this->journal->row($scope, $target, $lock));
                foreach (array_intersect_key($values, $mapped) as $field => $after) {
                    // These values live in shared tables. Preserve them and all links during updates.
                    if (in_array($field, ['emailAddress', 'phoneNumber'], true)) continue;
                    if ($scope === 'Opportunity' && in_array($field, ['eliStage', 'eliPipeline'], true)) continue;
                    $aclField = $this->aclField($field);
                    if (!$this->acl->checkField($scope, $aclField) || !$this->acl->checkField($scope, $aclField, 'edit')) continue;
                    $before = $record->get($field);
                    if (isset(PropertyArea::PARTS[$field]) && !PropertyArea::blank($before)) continue;
                    if ((string) $before !== (string) $after) $changes[] = compact('field', 'before', 'after');
                }
            }
            if ($scope === 'RealEstateProperty' && $record && $changes &&
                Matcher::hasAmbiguousQuote(array_replace((array) $record->getValueMap(), array_column($changes, 'after', 'field')))) {
                foreach (['eliSaleTotal', 'eliSalePerSf'] as $field) {
                    $before = $record->get($field);
                    if ($before === null) continue;
                    if (!$this->acl->checkField($scope, $field) || !$this->acl->checkField($scope, $field, 'edit')) {
                        $changes = [];
                        $warnings[] = 'This update would affect a price your role cannot review.';
                        break;
                    }
                    $changes = array_values(array_filter($changes, static fn ($change) => $change['field'] !== $field));
                    $changes[] = ['field' => $field, 'before' => $before, 'after' => null];
                }
            }
            $action = $decisions[$line] ?? ($duplicate ? 'skip' : 'new');
            if (!in_array($action, ['skip', 'new', 'update'], true) || ($action === 'update' && (!$changes || !$duplicate))) {
                throw new BadRequest("Review the import choice for row $line.");
            }
            if ($action === 'update' && !$errors) {
                if (isset($selectedUpdates[$target])) $errors[] = 'This record already has an update in this import.';
                $selectedUpdates[$target] = true;
            }
            $areaChanges = $action === 'update' ? array_column($changes, 'after', 'field') : $values;
            if ($scope === 'RealEstateProperty' && $action !== 'skip' &&
                array_intersect_key($areaChanges, PropertyArea::PARTS)) {
                $area = $areaChanges + ($action === 'update' ? (array) $record->getValueMap() : []);
                $area = array_intersect_key($area, array_flip(PropertyArea::readableFields($this->acl)));
                $sum = PropertyArea::sum($area);
                $total = $area['eliBuildingSf'] ?? null;
                if ($sum !== null && !PropertyArea::blank($total) && $sum !== (int) $total) {
                    $warnings[] = sprintf('Office + Warehouse (%s SF) does not equal Total Building SF (%s SF).',
                        number_format($sum), number_format((float) $total));
                }
                if ($sum !== null && $sum > PropertyArea::MAX && PropertyArea::blank($total) &&
                    $this->acl->checkField($scope, 'eliBuildingSf', 'edit')) {
                    $errors[] = 'Office SF plus Warehouse SF exceeds the supported building size.';
                }
            }
            $rows[] = compact('line', 'values', 'links', 'linkedNames', 'errors', 'warnings', 'duplicate',
                'action', 'target', 'targetName', 'visibleTarget', 'version', 'changes');
        }
        if ($lock) $this->records->team();
        $digest = hash('sha256', $contents);
        return compact('file', 'kind', 'scope', 'sheet', 'headers', 'mapping', 'allowed', 'rows', 'empty', 'digest');
    }

    private function index(string $scope, string $kind): array
    {
        $index = [];
        $active = [];
        foreach ($this->entities->getRDBRepository($scope)->find() as $record) {
            $active[$record->getId()] = true;
            foreach ($this->keys($kind, (array) $record->getValueMap()) as $key) $index[$key][] = $record->getId();
        }
        if (in_array($scope, ['Contact', 'Account', 'Lead'], true)) {
            $pdo = $this->entities->getPDO();
            foreach (['email_address' => 'emailAddress', 'phone_number' => 'phoneNumber'] as $table => $attribute) {
                $query = $pdo->prepare("SELECT rel.entity_id, value.name FROM entity_$table rel
                    JOIN $table value ON value.id = rel.{$table}_id AND value.deleted = 0
                    WHERE rel.entity_type = ? AND rel.deleted = 0");
                $query->execute([$scope]);
                foreach ($query->fetchAll(\PDO::FETCH_NUM) as [$id, $value]) {
                    if (!isset($active[$id])) continue;
                    foreach ($this->keys($kind, [$attribute => $value]) as $key) $index[$key][] = $id;
                }
            }
        }
        return $index;
    }

    private function keys(string $kind, array $values): array
    {
        $keys = [];
        $email = strtolower(trim((string) ($values['emailAddress'] ?? '')));
        $phone = preg_replace('/\D+/', '', (string) ($values['phoneNumber'] ?? ''));
        if (strlen($phone) === 11 && str_starts_with($phone, '1')) $phone = substr($phone, 1);
        if ($email !== '') $keys[] = 'email:' . $email;
        if (strlen($phone) >= 7) $keys[] = 'phone:' . $phone;
        if ($kind === 'properties') {
            $key = PropertyAddress::key($values);
            if ($key !== null) $keys[] = 'address:' . $key;
        } elseif ($kind === 'contacts') {
            $name = ContactIdentity::nameKey($values);
            if ($name !== '') $keys[] = 'name:' . $name;
        } elseif (isset($values['name'])) {
            $keys[] = 'name:' . $this->normalize($values['name']);
        }
        return $keys;
    }

    private function normalize(string $value): string
    {
        return trim(preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($value)) ?? '');
    }

    private function aclField(string $field): string
    {
        if (str_starts_with($field, 'address')) return 'address';
        return match ($field) {
            '@contact' => 'contacts', 'parentType' => 'parent', 'dateEndDate' => 'dateEnd',
            default => str_ends_with($field, 'Id') ? substr($field, 0, -2) : $field,
        };
    }

    private function token(array $plan, string $reviewId, int $expires): string
    {
        $key = $this->config->get('cryptKey') ?: throw new Conflict('Import signing is unavailable. Contact your administrator.');
        return hash_hmac('sha256', json_encode([$this->user->getId(), $reviewId, $expires, $plan], JSON_THROW_ON_ERROR), $key);
    }

    private function previewData(array $plan): array
    {
        $rows = $plan['rows'];
        foreach ($rows as &$row) {
            unset($row['links'], $row['target'], $row['version']);
        }
        unset($row);
        $fields = array_map(static fn ($aliases) => explode('|', $aliases)[0], $plan['allowed']);
        return ['file' => $plan['file'], 'scope' => $plan['scope'], 'sheet' => $plan['sheet'], 'headers' => $plan['headers'],
            'mapping' => (object) $plan['mapping'], 'fields' => $fields, 'rows' => $rows, 'empty' => $plan['empty']];
    }

    private function batchData(Entity $batch): array
    {
        return ['id' => $batch->getId(), 'file' => $batch->get('name'), 'kind' => $batch->get('recordKind'),
            'sheet' => $batch->get('sheetName'), 'importedAt' => $batch->get('importedAt'),
            'by' => $batch->get('assignedUserName') ?? $this->entities->getEntityById('User', $batch->get('assignedUserId'))?->get('name'),
            'undoneAt' => $batch->get('undoneAt')] + json_decode($batch->get('resultJson') ?: '{}', true, 32, JSON_THROW_ON_ERROR);
    }
}
