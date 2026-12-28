<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorage;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Throwable;

final class LoopNetEnrichment
{
    private const PROPERTY = 'RealEstateProperty';
    private const PROPOSAL = 'EliLoopNetProposal';

    public function __construct(
        private User $user,
        private Acl $acl,
        private EntityManager $entities,
        private Records $records,
        private Inventory $inventory,
        private FileStorage $storage,
    ) {}

    public function requireAccess(): void
    {
        $joseph = trim((string) getenv('ELI_GOOGLE_JOSEPH_USERNAME'));
        $approver = trim((string) getenv('ELI_ENRICH_APPROVER_USERNAME'));
        if (!(($this->user->isAdmin() && $joseph !== '' && $this->user->get('userName') === $joseph) ||
            ($this->user->isRegular() && getenv('ELI_LOOPNET_ALLOW_REGULAR') === '1' &&
                $approver !== '' && $this->user->get('userName') === $approver)) ||
            !$this->acl->checkScope(self::PROPERTY, 'edit')) {
            throw new Forbidden();
        }
        $this->records->requireFields(self::PROPERTY, ['address', 'images', ...array_keys(LoopNetData::SPECS)]);
    }

    public function list(): array
    {
        $inventory = $this->inventory->list()['properties'];
        $pending = [];
        foreach ($this->entities->getRDBRepository(self::PROPOSAL)->select(['id', 'propertyId'])
            ->where(['status' => 'Pending'])->find() as $row) {
            $pending[$row->get('propertyId')] = $row->getId();
        }
        $eligible = $reviews = [];
        foreach ($inventory as $row) {
            $id = $row['id'];
            if (!$this->user->isAdmin()) {
                $entity = $this->entities->getEntityById(self::PROPERTY, $id);
                if (!$entity || !$this->acl->checkEntityEdit($entity)) continue;
            }
            $address = ['street' => trim($row['addressStreet'] ?? ''), 'town' => trim($row['addressCity'] ?? ''),
                'state' => strtoupper(trim($row['addressState'] ?? '')), 'zip' => substr(trim($row['addressPostalCode'] ?? ''), 0, 5)];
            $summary = ['id' => $id, 'name' => $row['name'] ?? '', 'address' => $address];
            if (isset($pending[$id])) {
                $reviews[] = $summary + ['proposal' => $pending[$id]];
                continue;
            }
            $missing = [];
            foreach (['eliAvailableSf', 'eliClearHeight', 'eliDocks', 'eliInteriorDocks', 'eliDriveIns', 'eliBuildingSf', 'eliAskingRent'] as $field) {
                if (LoopNetData::blank($row[$field] ?? null) && $this->acl->checkField(self::PROPERTY, $field, 'edit')) {
                    $missing[] = LoopNetData::SPECS[$field];
                }
            }
            if (!isset($row['photoId']) && empty($row['fixturePhoto']) && $this->acl->checkField(self::PROPERTY, 'images', 'edit')) {
                $missing[] = 'Photos';
            }
            if ($missing && LoopNetData::complete($address)) $eligible[] = $summary + ['missing' => $missing];
        }
        return ['eligible' => $eligible, 'pending' => $reviews];
    }

    public function stage(string $id, array $input): array
    {
        return $this->entities->getTransactionManager()->run(function () use ($id, $input): array {
            $property = $this->property($id, true);
            $address = LoopNetData::address($property);
            if (!LoopNetData::complete($address)) throw new BadRequest('A complete street, town, and state is required.');
            $payload = LoopNetData::validate($input, $address, $this->today());
            $repo = $this->entities->getRDBRepository(self::PROPOSAL);
            $prior = $repo->where(['propertyId' => $id, 'status' => 'Pending'])->findOne();
            if ($prior) return ['id' => $prior->getId(), 'existing' => true];
            foreach ($payload['specs'] as $key => $value) {
                $current = $property->get($key);
                if (!LoopNetData::blank($current) && $current != $value) {
                    $payload['notes'][] = LoopNetData::SPECS[$key] . ": CRM has $current; {$payload['source']} reports $value. Kept the CRM value.";
                }
            }
            $changes = $this->changes($property, $payload);
            $available = $payload['specs']['eliAvailableSf'] ?? $property->get('eliAvailableSf');
            $building = $payload['specs']['eliBuildingSf'] ?? $property->get('eliBuildingSf');
            if (is_numeric($available) && is_numeric($building) && $available > $building) {
                $payload['notes'][] = "Area held: available $available SF exceeds building $building SF. Compared CRM and {$payload['source']}.";
            }
            $payload['specs'] = array_intersect_key($payload['specs'], $changes);
            if (isset($changes['eliAskingRent'])) $payload['specs']['eliRentBasis'] = 'USD/SF/year';
            $payload['photos'] = $changes['images'] ?? [];
            if (!$changes && !$payload['notes']) throw new Conflict('No blank fields or photo slots to fill.');
            $proposal = $this->entities->createEntity(self::PROPOSAL, [
                'name' => 'Property Enrichment', 'propertyId' => $id, 'status' => 'Pending',
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'stagedById' => $this->user->getId(),
                'stagedAt' => gmdate('Y-m-d H:i:s'),
            ], ['silent' => true]);
            return ['id' => $proposal->getId(), 'existing' => false];
        });
    }

    public function review(string $id): array
    {
        $proposal = $this->entities->getEntityById(self::PROPOSAL, $id) ?? throw new NotFound();
        $property = $this->property($proposal->get('propertyId'));
        $payload = $this->payload($proposal);
        $fields = [];
        $changes = $this->changes($property, $payload);
        foreach ($payload['specs'] as $name => $value) {
            if ($name === 'eliRentBasis') continue;
            $fields[] = ['key' => $name, 'warning' => LoopNetData::warning($name, $value), 'label' => LoopNetData::SPECS[$name], 'current' => $property->get($name),
                'proposed' => $value, 'willFill' => array_key_exists($name, $changes)];
        }
        return ['id' => $id, 'property' => $property->get('name'), 'address' => $payload['address'],
            'notes' => $payload['notes'] ?? [], 'status' => $proposal->get('status'), 'source' => $payload['source'], 'kind' => $payload['kind'],
            'date' => $payload['date'], 'retrieved' => $proposal->get('stagedAt'), 'fields' => $fields,
            'photos' => $payload['photos'], 'existingPhotos' => $this->photoCount($property),
            'willAddPhotos' => isset($changes['images']), 'applied' => $proposal->get('applied') ?? []];
    }

    public function decide(string $id, bool $approve, array $selected = []): array
    {
        $storedFiles = [];
        try {
            return $this->entities->getTransactionManager()->run(function () use ($id, $approve, $selected, &$storedFiles): array {
                $initial = $this->entities->getEntityById(self::PROPOSAL, $id) ?? throw new NotFound();
                // All stages and decisions lock the property before inspecting the proposal.
                $property = $this->property($initial->get('propertyId'), true);
                $proposal = $this->entities->getRDBRepository(self::PROPOSAL)->forUpdate()->where(['id' => $id])->findOne();
                if (!$proposal) throw new NotFound();
                if ($proposal->get('status') !== 'Pending') {
                    return ['status' => $proposal->get('status'), 'applied' => $proposal->get('applied') ?? []];
                }
                $payload = $this->payload($proposal);
                $applied = [];
                if ($approve) {
                    $address = LoopNetData::address($property);
                    if ($payload['address'] !== $address) throw new Conflict('The property address changed. Reject and look it up again.');
                    $validated = LoopNetData::validate($payload, $address, $this->today());
                    $payload = ['marketSpecs' => $payload['marketSpecs'] ?? $validated['marketSpecs']] + $validated;
                    $changes = $this->changes($property, $payload);
                    $allowed = array_intersect($selected, [...array_keys(LoopNetData::SPECS), 'images']);
                    $changes = array_intersect_key($changes, array_fill_keys($allowed, true) +
                        (in_array('eliAskingRent', $allowed, true) ? ['eliRentBasis' => true] : []));
                    if (!isset($changes['eliAskingRent'])) unset($changes['eliRentBasis']);
                    $this->checkArea($property, $changes);
                    if (!$changes) throw new Conflict('Select at least one available blank field or photo.');
                    if (isset($changes['images'])) {
                        $this->savePhotos($property, $changes['images'], $storedFiles);
                        $applied[] = 'Photos';
                    }
                    unset($changes['images']);
                    $applied = [...$applied, ...array_map(fn ($key) => LoopNetData::SPECS[$key], array_keys($changes))];
                    if ($applied) {
                        $mark = $payload['kind'] === 'off-market' ? '* Off-market — verify before use' : 'Active listing';
                        $note = $mark . ' · ' . ($payload['date'] ?? 'Source date not stated') . ' · Reviewed ' . $this->today()->format('Y-m-d') .
                            ' · ' . implode(', ', $applied) . "\n" . $payload['source'];
                        $property->set($changes + ['eliLoopNetEvidence' => trim((string) $property->get('eliLoopNetEvidence') . "\n\n" . $note)]);
                        $this->entities->saveEntity($property, ['silent' => true]);
                    }
                }
                $status = $approve ? 'Approved' : 'Rejected';
                $payload['photos'] = array_map(fn ($photo) => ['url' => $photo['url']], $payload['photos']);
                $proposal->set(['status' => $status, 'decidedById' => $this->user->getId(),
                    'decidedAt' => gmdate('Y-m-d H:i:s'), 'applied' => $applied, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
                $this->entities->saveEntity($proposal, ['silent' => true]);
                return ['status' => $status, 'applied' => $applied];
            });
        } catch (Throwable $error) {
            foreach ($storedFiles as $attachment) {
                try {
                    if ($attachment->hasId() && $this->storage->exists($attachment)) $this->storage->unlink($attachment);
                } catch (Throwable) {
                    // Espo's attachment cleanup can remove an orphan if storage was temporarily unavailable.
                }
            }
            throw $error;
        }
    }

    private function changes(Entity $property, array $payload): array
    {
        $result = [];
        foreach ($payload['specs'] as $key => $value) {
            if ($key === 'eliRentBasis') continue;
            if (LoopNetData::blank($property->get($key)) && $this->acl->checkField(self::PROPERTY, $key, 'edit')) {
                $result[$key] = $value;
            }
        }
        if (isset($result['eliAskingRent'])) {
            $basis = $property->get('eliRentBasis');
            if ($property->get('eliOffering') === 'Sale') {
                unset($result['eliAskingRent']);
            } elseif (LoopNetData::blank($basis) && $this->acl->checkField(self::PROPERTY, 'eliRentBasis', 'edit')) {
                $result['eliRentBasis'] = $payload['specs']['eliRentBasis'];
            } elseif ($basis !== $payload['specs']['eliRentBasis']) {
                unset($result['eliAskingRent']);
            }
        }
        if ($payload['photos'] && !$this->photoCount($property) && $this->acl->checkField(self::PROPERTY, 'images', 'edit') &&
            $this->acl->checkScope('Attachment', 'create')) {
            $result['images'] = $payload['photos'];
        }
        $this->checkArea($property, $result);
        return $result;
    }

    private function checkArea(Entity $property, array &$changes): void
    {
        $available = $changes['eliAvailableSf'] ?? $property->get('eliAvailableSf');
        $building = $changes['eliBuildingSf'] ?? $property->get('eliBuildingSf');
        if (is_numeric($available) && is_numeric($building) && $available > $building) {
            unset($changes['eliAvailableSf'], $changes['eliBuildingSf']);
        }
    }

    private function photoCount(Entity $property): int
    {
        return $this->entities->getRDBRepository('Attachment')->where(['parentType' => self::PROPERTY, 'parentId' => $property->getId()])
            ->where(['OR' => [['field' => null], ['field' => 'images']]])->count();
    }

    private function savePhotos(Entity $property, array $photos, array &$storedFiles): void
    {
        foreach ($photos as $index => $photo) {
            $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$photo['mime']];
            $attachment = $this->entities->getNewEntity('Attachment');
            $attachment->set(['name' => 'Enrichment-' . ($index + 1) . '.' . $extension, 'type' => $photo['mime'],
                'parentId' => $property->getId(), 'parentType' => self::PROPERTY, 'field' => 'images',
                'role' => 'Attachment', 'contents' => base64_decode($photo['data'], true)]);
            $storedFiles[] = $attachment;
            $this->entities->saveEntity($attachment, ['silent' => true]);
        }
    }

    private function property(string $id, bool $lock = false): Entity
    {
        $record = $this->records->read(self::PROPERTY, $id);
        if ($lock) {
            $record = $this->entities->getRDBRepository(self::PROPERTY)->forUpdate()->where(['id' => $id])->findOne() ?? throw new NotFound();
        }
        if (!$this->acl->checkEntityEdit($record)) throw new Forbidden();
        return $record;
    }

    private function payload(Entity $proposal): array
    {
        return json_decode($proposal->get('payload'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone('UTC'));
    }
}
