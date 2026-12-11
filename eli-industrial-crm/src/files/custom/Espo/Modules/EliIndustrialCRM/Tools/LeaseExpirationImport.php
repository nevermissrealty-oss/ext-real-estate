<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\ORM\EntityManager;

final class LeaseExpirationImport
{
    private const FIELDS = ['tenantLegalName', 'tenantContactName', 'tenantContactEmail', 'endsOn', 'leasedSf'];

    public function __construct(
        private EntityManager $entities, private Records $records, private Fixtures $fixtures,
        private LeasePreview $csv, private ConnectorPreview $xlsx, private Config $config, private User $user,
    ) {}

    public function allowed(): bool
    {
        return $this->user->isAdmin() && getenv('ELI_PRIVATE_FIXTURE') === '1' &&
            preg_match('/^eli_fixture(?:_[a-z0-9]+)?$/D', (string) $this->config->get('database.dbname'));
    }

    public function batches(): array
    {
        if (!$this->allowed()) return [];
        $result = [];
        foreach ($this->entities->getRDBRepository('EliLeaseImportBatch')->order('importedAt', 'DESC')->find() as $batch) {
            $result[] = ['id' => $batch->getId(), 'name' => $batch->get('name'), 'createdAt' => $batch->get('importedAt')];
        }
        return $result;
    }

    public function preview(array $input): array
    {
        $this->guard();
        $plan = $this->plan($input);
        return $this->publicPlan($plan) + ['token' => $this->token($plan)];
    }

    public function apply(array $input): array
    {
        $this->guard();
        return $this->fixtures->withFixtureLock(function () use ($input): array {
            $plan = $this->plan($input);
            if (($input['accept'] ?? null) !== true || !is_string($input['token'] ?? null) ||
                !hash_equals($this->token($plan), $input['token'])) {
                throw new Conflict('The preview has changed. Preview and confirm the batch again.');
            }
            if (!$plan['counts']['new'] && !$plan['counts']['updated']) {
                throw new BadRequest('There are no eligible rows to apply.');
            }
            $batch = $this->records->save('EliLeaseImportBatch', ['name' => 'Synthetic lease spreadsheet', 'importedAt' => gmdate('Y-m-d H:i:s')]);
            $batchId = $batch->getId();
            $this->fixtures->register($batch, $batchId);
            $changes = $newProperties = [];
            foreach ($plan['rows'] as $row) {
                if (!in_array($row['outcome'], ['new', 'updated'], true)) continue;
                if ($row['outcome'] === 'updated') {
                    $lease = $this->entities->getRDBRepository('EliLease')->forUpdate()->where(['id' => $row['leaseId']])->findOne();
                    if (!$lease || $this->leaseValues($lease) !== $row['before']) {
                        throw new Conflict('A lease changed after preview. Preview the spreadsheet again.');
                    }
                    $property = $this->entities->getRDBRepository('RealEstateProperty')->forUpdate()
                        ->where(['id' => $row['propertyId'], 'status' => 'Leased'])->findOne();
                    if (!$property) throw new Conflict('A property changed after preview. Preview the spreadsheet again.');
                    $lease->set($row['attributes']);
                    $this->entities->saveEntity($lease, ['silent' => true]);
                    $changes[] = ['id' => $row['leaseId'], 'before' => $row['before'], 'after' => $this->leaseValues($lease)];
                    continue;
                }
                $id = $row['propertyId'] ?? $newProperties[$row['addressKey']] ?? null;
                if (!$id) {
                    $property = $this->records->save('RealEstateProperty', [
                        'name' => $row['values']['address'], 'status' => 'Leased', 'eliOffering' => 'Lease',
                    ] + $this->addressAttributes($row['values']['address']), options: ['silent' => true]);
                    $id = $newProperties[$row['addressKey']] = $property->getId();
                    $this->fixtures->register($property, $batchId);
                } else {
                    $property = $this->entities->getRDBRepository('RealEstateProperty')->forUpdate()
                        ->where(['id' => $id, 'status' => 'Leased'])->findOne();
                    if (!$property) throw new Conflict('A property changed after preview. Preview the spreadsheet again.');
                }
                $lease = $this->records->save('EliLease', $row['attributes'] + ['propertyId' => $id], options: ['silent' => true]);
                $this->fixtures->register($lease, $batchId);
            }
            $batch->set('changes', json_encode($changes, JSON_THROW_ON_ERROR));
            $this->entities->saveEntity($batch, ['silent' => true]);
            return ['batchId' => $batchId, 'counts' => $plan['counts']];
        });
    }

    public function undo(array $input): array
    {
        $this->guard();
        $id = $input['batchId'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id) || ($input['accept'] ?? null) !== true) {
            throw new BadRequest('Choose a synthetic lease batch and confirm undo.');
        }
        return $this->fixtures->withFixtureLock(function () use ($id): array {
            $batch = $this->entities->getRDBRepository('EliLeaseImportBatch')->forUpdate()->where(['id' => $id])->findOne();
            if (!$batch || !$this->fixtures->contains('EliLeaseImportBatch', $id)) {
                throw new Conflict('This synthetic batch is no longer available.');
            }
            $changes = json_decode($batch->get('changes') ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            foreach ($changes as $change) {
                $lease = $this->entities->getRDBRepository('EliLease')->forUpdate()->where(['id' => $change['id']])->findOne();
                if (!$lease || $this->leaseValues($lease) !== $change['after'] ||
                    $this->entities->getRDBRepository('EliApprovalDraft')->where(['leaseId' => $change['id']])->findOne()) {
                    throw new Conflict('A changed lease or dependent draft must be reviewed before undo.');
                }
                $lease->set($change['before']);
                $this->entities->saveEntity($lease, ['silent' => true]);
            }
            return $this->fixtures->deleteImportBatch($id) + ['restored' => count($changes)];
        });
    }

    private function plan(array $input): array
    {
        $preview = isset($input['workbook'])
            ? $this->xlsx->preview(['kind' => 'lease'] + $input)
            : $this->csv->preview($input['csv'] ?? null);
        $properties = $leases = $seen = [];
        foreach ($this->entities->getRDBRepository('RealEstateProperty')->find() as $property) {
            $street = $property->get('addressStreet');
            if (!$street) continue;
            $full = implode(' ', array_filter([$street, $property->get('addressCity'), $property->get('addressState'), $property->get('addressPostalCode')]));
            $withoutZip = implode(' ', array_filter([$street, $property->get('addressCity'), $property->get('addressState')]));
            foreach (array_unique([$this->key($street), $this->key($full), $this->key($withoutZip)]) as $key) {
                $properties[$key][] = $property;
            }
        }
        foreach ($this->entities->getRDBRepository('EliLease')->find() as $lease) {
            $leases[$lease->get('propertyId')][$this->key((string) $lease->get('tenantLegalName'))][] = $lease;
        }
        $counts = ['new' => 0, 'updated' => 0, 'duplicate' => 0, 'error' => 0];
        $rows = [];
        foreach ($preview['rows'] as $row) {
            $values = $row['values'];
            $addressKey = $this->key($values['address']);
            $tenantKey = $this->key($values['tenant']);
            $key = json_encode([$addressKey, $tenantKey], JSON_THROW_ON_ERROR);
            $candidates = $properties[$addressKey] ?? [];
            $property = $candidates[0] ?? null;
            $existing = $leases[$property?->getId() ?? ''][$tenantKey] ?? [];
            $lease = $existing[0] ?? null;
            $prior = $lease ? $this->leaseValues($lease) : [];
            $errors = array_values(array_diff($row['flags'], ['Missing expiry date', 'Missing tenant email']));
            if (count($candidates) > 1 || count($existing) > 1) $errors[] = 'Ambiguous Property or Lease match';
            if ($property && $property->get('status') !== 'Leased') $errors[] = 'Existing Property is not Leased';
            if ($values['email'] !== '' && !str_ends_with(strtolower($values['email']), '@example.invalid')) {
                $errors[] = 'Use a synthetic tenant email ending in @example.invalid';
            }
            if ($values['squareFeet'] !== '' && !preg_match('/^[1-9][0-9]{0,8}$/D', $values['squareFeet'])) {
                $errors[] = 'Use a positive whole number for leased SF';
            }
            foreach (['address', 'tenant', 'contact', 'email'] as $field) {
                if (mb_strlen($values[$field]) > 150) $errors[] = "$field exceeds 150 characters";
            }
            $attributes = array_combine(self::FIELDS, [$values['tenant'], $values['contact'], $values['email'],
                $values['expiry'], $values['squareFeet'] === '' ? '' : (int) $values['squareFeet']]);
            $attributes = array_filter($attributes, static fn ($value) => $value !== '') + $prior;
            $outcome = match (true) {
                (bool) $errors => 'error',
                isset($seen[$key]), $lease && !$this->changed($attributes, $prior) => 'duplicate',
                $lease !== null => 'updated',
                default => 'new',
            };
            if ($outcome !== 'error') $seen[$key] = $row['row'];
            $rows[] = ['row' => $row['row'], 'values' => $values, 'outcome' => $outcome,
                'flags' => array_values(array_unique([...$row['flags'], ...$errors])),
                'addressKey' => $addressKey, 'propertyId' => $property?->getId(),
                'leaseId' => $lease?->getId(), 'before' => $prior, 'attributes' => $attributes];
            ++$counts[$outcome];
        }
        return ['mapping' => $preview['mapping'], 'counts' => $counts, 'rows' => $rows];
    }

    private function publicPlan(array $plan): array
    {
        $plan['rows'] = array_map(static fn (array $row) => array_intersect_key($row,
            array_flip(['row', 'values', 'outcome', 'flags'])), $plan['rows']);
        return $plan;
    }

    private function leaseValues($lease): array
    {
        return array_combine(self::FIELDS, array_map(static fn ($field) => $lease->get($field), self::FIELDS));
    }

    private function changed(array $attributes, array $prior): bool
    {
        foreach ($attributes as $key => $value) if ($value !== ($prior[$key] ?? null)) return true;
        return false;
    }

    private function addressAttributes(string $address): array
    {
        if (preg_match('/^(.+?),\s*([^,]+),\s*([A-Z]{2})(?:\s+(\d{5}(?:-\d{4})?))?$/iD', $address, $parts)) {
            return ['addressStreet' => trim($parts[1]), 'addressCity' => trim($parts[2]), 'addressState' => strtoupper($parts[3]),
                'addressPostalCode' => $parts[4] ?? null];
        }
        return ['addressStreet' => $address];
    }

    private function key(string $value): string
    {
        return trim(preg_replace('/[\s,.]+/u', ' ', mb_strtolower(trim($value))) ?? '');
    }

    private function token(array $plan): string
    {
        return hash_hmac('sha256', json_encode([$this->user->getId(), $plan], JSON_THROW_ON_ERROR),
            (string) $this->config->get('cryptKey'));
    }

    private function guard(): void
    {
        if (!$this->allowed() || !$this->config->get('cryptKey')) throw new Forbidden('Import is available only to the private fixture administrator.');
    }
}
