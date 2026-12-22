<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Entities\Note;
use Espo\Modules\EliIndustrialCRM\Hooks\EliNote\RelatedStreams;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Closure;
use PDO;

final class Fixtures
{
    private const ORDER = [
        'EliLeaseImportBatch', 'EliAssistantAction', 'EliAssistShortlist', 'EliImportLink', 'EliImportBatch', 'EliDraftRevision', 'EliApprovalDraft', 'EliWorkflowRun', 'EliInquiry', 'EliConversion', 'Note',
        'EliConnectorFixture', 'EliQuickActivity', 'EliNote', 'Task', 'Meeting', 'EliLease', 'Opportunity', 'EliListing',
        'RealEstateRequest', 'Contact', 'RealEstateProperty', 'Account', 'EmailAddress',
    ];

    public function __construct(private EntityManager $entities, private Records $records, private Acl $acl) {}

    public function count(): int
    {
        $this->assertAdmin();
        return $this->entities->getRDBRepository('EliFixture')->count();
    }

    public function seed(): array
    {
        $this->assertAdmin();
        return $this->withFixtureLock(function (): array {
            foreach ($this->entities->getRDBRepository('RealEstateProperty')->where(['name' => 'FAKE Warehouse 1'])->find() as $property) {
                if ($this->entities->getRDBRepository('EliFixture')->where([
                    'fixtureKey' => 'RealEstateProperty:' . $property->getId(), 'importBatchId' => null,
                ])->findOne()) {
                    return ['created' => false, 'registered' => $this->count()];
                }
            }
            $properties = [];
            for ($i = 1; $i <= 20; $i++) {
                $properties[] = $this->create('RealEstateProperty', [
                    'name' => "FAKE Warehouse $i", 'type' => 'Warehouse', 'status' => 'Available',
                    'addressStreet' => "$i Fixture Way", 'addressCity' => 'Eli Demo Town',
                    'addressState' => 'NJ', 'addressPostalCode' => '00000', 'eliCounty' => 'FAKE County',
                    'eliOffering' => $i <= 15 ? 'Lease' : 'Sale',
                    'eliAvailableSf' => 24000, 'eliBuildingSf' => 40000,
                    'eliDivisibility' => $i === 4 ? 'Divisible' : 'Whole',
                    'eliDivisibleMin' => $i === 4 ? 15000 : null, 'eliDivisibleMax' => $i === 4 ? 30000 : null,
                    'eliClearHeight' => $i === 3 ? null : 30, 'eliDocks' => $i === 2 ? 1 : 3,
                    'eliDriveIns' => $i === 5 ? 0 : 1, 'eliSprinkler' => 'Yes',
                    'eliAskingRent' => $i === 2 ? 7 : 12 + $i % 3, 'eliRentBasis' => 'USD/SF/year',
                    'eliSaleQuote' => $i === 16 ? '150' : null,
                    'eliSaleBasis' => $i === 16 ? 'Unverified' : ($i > 16 ? 'USD total' : null),
                    'eliSaleTotal' => $i > 16 ? 3_000_000 + $i * 200_000 : null,
                    'eliAvailableOn' => $i % 4 === 0 ? gmdate('Y-m-d', strtotime('+4 months')) : gmdate('Y-m-d'),
                    'eliLeaseTerms' => $i % 5 === 0 ? 'Gross' : 'NNN',
                    'eliLatitude' => $i <= 17 ? 40.37 + ($i % 6) * .018 : null,
                    'eliLongitude' => $i <= 17 ? -74.52 + ($i % 7) * .023 : null,
                    'eliSource' => 'FAKE fixture',
                ]);
            }
            foreach ([
                ['FAKE Inventory Edison', 'Edison', 'Lease', 'Available', 86000, 32, 10, 2, 40.521, -74.381, 14.5, null],
                ['FAKE Inventory Carteret', 'Carteret', 'Lease', 'Available', 145000, 28, 20, 1, 40.585, -74.228, 17, null],
                ['FAKE Inventory Newark', 'Newark', 'Sale', 'Available', 310000, 36, 30, 4, 40.714, -74.167, null, 18_500_000],
                ['FAKE Inventory Cranbury', 'Cranbury', 'Lease', 'Available', 68000, null, null, null, 40.315, -74.504, null, null],
                ['FAKE Inventory Woodbridge', 'Woodbridge', 'Lease', 'Leased', 112500, 30, 6, 1, 40.554, -74.276, 15.25, null],
                ['FAKE Inventory Elizabeth', 'Elizabeth', 'Sale', 'Leased', 42000, 24, 2, 1, null, null, null, null],
            ] as [$name, $town, $deal, $status, $size, $height, $docks, $doors, $lat, $lng, $rent, $price]) {
                $this->create('RealEstateProperty', [
                    'name' => $name, 'type' => 'Warehouse', 'addressStreet' => 'FAKE Demo Way', 'addressCity' => $town,
                    'addressState' => 'NJ', 'addressPostalCode' => '00000', 'eliOffering' => $deal, 'status' => $status,
                    'eliAvailableSf' => $size, 'eliClearHeight' => $height, 'eliDocks' => $docks, 'eliDriveIns' => $doors,
                    'eliLatitude' => $lat, 'eliLongitude' => $lng, 'eliAskingRent' => $rent, 'eliRentBasis' => 'USD/SF/year',
                    'eliLeaseTerms' => 'NNN', 'eliSaleTotal' => $price, 'eliSaleBasis' => $price ? 'USD total' : null,
                    'eliCallBroker' => $town === 'Cranbury', 'eliSource' => 'FAKE fixture',
                    'eliAvailableOn' => match ($town) {
                        'Carteret' => gmdate('Y-m-d', strtotime('+2 months')),
                        'Newark' => '2027-03-01',
                        default => gmdate('Y-m-d'),
                    },
                ]);
            }
            $companies = [
                $this->create('Account', ['name' => 'FAKE Harbor Logistics']),
                $this->create('Account', ['name' => 'FAKE Meridian Warehousing']),
            ];
            $contacts = [];
            for ($i = 1; $i <= 10; $i++) {
                $address = "fake$i@example.invalid";
                $emailRepo = $this->entities->getRDBRepository('EmailAddress');
                $existingAddress = $emailRepo->where(['lower' => $address])->findOne();
                $contacts[] = $this->create('Contact', [
                    'firstName' => 'FAKE', 'lastName' => "Broker Contact $i", 'emailAddress' => $address,
                    'accountId' => $companies[($i - 1) % count($companies)]->getId(),
                ]);
                $this->entities->getRDBRepository('Contact')->getRelation($contacts[$i - 1], 'accounts')
                    ->relate($companies[($i - 1) % count($companies)]);
                $email = $existingAddress ? null : $emailRepo->where(['lower' => $address])->findOne();
                if ($email) {
                    $this->register($email);
                }
            }
            $requests = [];
            for ($i = 1; $i <= 5; $i++) {
                $requests[] = $this->create('RealEstateRequest', [
                    'name' => "FAKE Requirement $i", 'contactId' => $contacts[$i - 1]->getId(), 'status' => 'In Process',
                    'eliTransaction' => $i === 5 ? 'Buy' : 'Lease',
                    'eliMinSf' => $i === 3 ? null : 20000, 'eliMaxSf' => $i === 3 ? null : 25000,
                    'eliTowns' => $i === 3 ? null : 'Eli Demo Town',
                    'eliClearHeight' => $i === 3 ? null : 28, 'eliDocks' => $i === 3 ? null : 2,
                    'eliDriveIns' => $i === 2 ? 1 : null,
                ]);
            }
            $listing = $this->create('EliListing', [
                'name' => 'FAKE Listing 1', 'propertyId' => $properties[0]->getId(),
                'partyId' => $contacts[0]->getId(), 'status' => 'Active', 'channel' => 'Manual fixture',
            ]);
            for ($i = 0; $i < 3; $i++) {
                $this->create('Opportunity', [
                    'name' => 'FAKE Opportunity ' . ($i + 1), 'propertyId' => $properties[$i + 6]->getId(),
                    'requestId' => $requests[0]->getId(),
                    'eliPipeline' => $i === 0 ? DealStage::LANDLORD : DealStage::TENANT,
                    'eliStage' => DealStage::NEW,
                ]);
            }
            return ['created' => true, 'registered' => $this->count(), 'listingId' => $listing->getId()];
        });
    }

    public function contains(string $type, string $id): bool
    {
        return (bool) $this->entities->getRDBRepository('EliFixture')
            ->where(['fixtureKey' => "$type:$id"])->findOne();
    }

    public function register(Entity $record, ?string $importBatchId = null): void
    {
        $type = $record->getEntityType();
        $id = $record->getId();
        $this->records->save('EliFixture', [
            'name' => 'FAKE provenance', 'recordType' => $type, 'recordId' => $id, 'fixtureKey' => "$type:$id",
            'importBatchId' => $importBatchId,
        ]);
    }

    public function delete(int $expected): array
    {
        return $this->deleteRegistered([], $expected);
    }

    public function deleteImportBatch(string $id): array
    {
        return $this->deleteRegistered(['importBatchId' => $id], null);
    }

    private function deleteRegistered(array $filter, ?int $expected): array
    {
        $this->assertAdmin();
        return $this->withFixtureLock(function () use ($expected, $filter): array {
            $registry = $this->entities->getRDBRepository('EliFixture')->forUpdate()->where($filter)->find();
            $items = iterator_to_array($registry, false);
            if ($expected !== null && count($items) !== $expected) {
                throw new Conflict('The fixture count changed. Refresh and confirm again.');
            }
            if (!$items) {
                return ['deleted' => 0];
            }
            $allowed = array_fill_keys(self::ORDER, true);
            $ids = [];
            $records = [];
            foreach ($items as $item) {
                $type = $item->get('recordType');
                $id = $item->get('recordId');
                if (!isset($allowed[$type])) {
                    throw new Conflict('The fixture registry contains an unsupported record type.');
                }
                $record = $this->entities->getRDBRepository($type)->forUpdate()->where(['id' => $id])->findOne();
                if ($record) {
                    $ids[$id] = true;
                    $records[$type][] = $record;
                }
            }
            $this->collectSystemNotes($ids, $records);
            $this->assertNoRetainedReferences($ids);
            $deleted = 0;
            foreach (self::ORDER as $type) {
                foreach ($records[$type] ?? [] as $record) {
                    if (in_array($type, ['EliImportLink', 'EliConnectorFixture'], true)) {
                        // Release the unique identity for a subsequent import or synthetic connection.
                        $this->entities->getRDBRepository($type)->deleteFromDb($record->getId());
                    } else {
                        $this->entities->removeEntity($record, ['silent' => true]);
                        if ($filter) {
                            $this->entities->getRDBRepository($type)->deleteFromDb($record->getId(), onlyDeleted: true);
                        }
                    }
                    ++$deleted;
                }
            }
            foreach ($items as $item) {
                $this->entities->getRDBRepository('EliFixture')->deleteFromDb($item->getId());
            }

            return ['deleted' => $deleted];
        });
    }

    public function assertNoRetainedReferences(array $ids): void
    {
        if (!$ids) {
            return;
        }
        foreach ($this->entities->getRDBRepository('EliApprovalDraft')->forUpdate()->find() as $draft) {
            if (!isset($ids[$draft->getId()]) && array_intersect_key(array_fill_keys($draft->get('shortlistPropertyIds') ?? [], true), $ids)) {
                throw new Conflict('A retained shortlist refers to a Property being removed. Resolve it before undo or cleanup.');
            }
        }
        $pdo = $this->entities->getPDO();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new Conflict('Undo and fixture cleanup require MariaDB or MySQL.');
        }
        $columns = $pdo->query(
            "SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = DATABASE()"
        )->fetchAll(PDO::FETCH_NUM);
        $tables = [];
        foreach ($columns as [$table, $column]) {
            $tables[$table][$column] = true;
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        foreach ($tables as $table => $fields) {
            // Core audit history is retained for accountability; it is not a business relationship.
            if (!isset($fields['id']) || in_array($table, ['eli_fixture', 'entity_team', 'array_value', 'action_history_record'], true)) {
                continue;
            }
            foreach (array_keys($fields) as $column) {
                if (!str_ends_with($column, '_id')) {
                    continue;
                }
                $filter = isset($fields['deleted']) ? ' AND `deleted` = 0' : '';
                $query = $pdo->prepare("SELECT * FROM `$table` WHERE `$column` IN ($marks)$filter FOR UPDATE");
                $query->execute(array_keys($ids));
                foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if (isset($ids[$row['id']]) ||
                        ($table === 'note' && $row['type'] === Note::TYPE_CREATE_RELATED && $row['related_type'] === 'EliNote' &&
                            isset($ids[$row['related_id']]) && RelatedStreams::isProjection(json_decode($row['data'] ?? '')))) {
                        // Removing the Working Note also removes these generated Stream entries.
                        continue;
                    }
                    $ownerColumn = match ($table) {
                        'entity_email_address', 'entity_phone_number', 'entity_collaborator', 'stream_subscription' => 'entity_id',
                        'meeting_user' => 'meeting_id',
                        'note_team', 'note_user' => 'note_id',
                        'opportunity_contact' => 'opportunity_id',
                        'account_contact' => 'contact_id',
                        'contact_real_estate_request' => 'real_estate_request_id',
                        default => null,
                    };
                    if ($ownerColumn && isset($ids[$row[$ownerColumn]])) {
                        continue;
                    }
                    // Espo junction tables have a numeric row ID rather than a record ID.
                    $other = array_filter($row, static fn ($key) => str_ends_with($key, '_id'), ARRAY_FILTER_USE_KEY);
                    if (is_numeric($row['id']) && count($other) >= 2 &&
                        count(array_filter($other, static fn ($value) => isset($ids[$value]))) === count($other)) {
                        continue;
                    }
                    throw new Conflict('A retained record refers to a record being removed. Unlink it before undo or cleanup.');
                }
            }
        }
    }

    private function collectSystemNotes(array &$ids, array &$records): void
    {
        // Generated stream events may be written by Espo after the fixture transaction.
        // Authored posts and events touching another business record are not fixture data.
        foreach ($this->entities->getRDBRepository('Note')->where([
            'parentId' => array_keys($ids),
            'type' => ['Create', 'Update', 'Status', 'Relate', 'Unrelate', 'CreateRelated', 'Assign'],
        ])->forUpdate()->find() as $note) {
            $related = $note->get('relatedId');
            if ($related && !isset($ids[$related])) {
                continue;
            }
            $ids[$note->getId()] = true;
            $records['Note'][] = $note;
        }
    }

    private function create(string $type, array $values): Entity
    {
        $record = $this->records->save($type, $values, options: ['silent' => true]);
        $this->register($record);
        return $record;
    }

    public function withFixtureLock(Closure $operation): array
    {
        $this->assertAdmin();
        $pdo = $this->entities->getPDO();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new Conflict('Fixture operations require MariaDB.');
        }
        $name = "CONCAT('eli-fixture:', DATABASE())";
        if ((int) $pdo->query("SELECT GET_LOCK($name, 5)")->fetchColumn() !== 1) {
            throw new Conflict('Another fixture operation is running.');
        }
        try {
            return $this->entities->getTransactionManager()->run($operation);
        } finally {
            $pdo->query("SELECT RELEASE_LOCK($name)");
        }
    }

    private function assertAdmin(): void
    {
        if (!$this->acl->checkAdmin()) {
            throw new Forbidden();
        }
    }
}
