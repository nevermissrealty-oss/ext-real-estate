<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class ListingRefresh
{
    private const PROPOSAL = 'EliLoopNetProposal';
    private const PROPERTY = 'RealEstateProperty';
    private const DEVICE = 'EliListingRefreshDevice';
    private const STATUSES = ['active' => 'Available', 'off-market' => 'Off Market', 'sold' => 'Sold', 'leased' => 'Leased'];
    private const FIELDS = ['status' => 'Market status', 'eliSaleTotal' => 'Sale price (USD)', 'eliSalePerSf' => 'Sale price (USD/SF)',
        'eliSaleBasis' => 'Sale price basis', 'eliAvailableSf' => 'Available SF', 'eliAskingRent' => 'Asking rent', 'eliRentBasis' => 'Rent basis'];
    private const OUTCOMES = ['match', 'no-match', 'stale', 'blocked', 'ambiguous', 'error', 'cancelled'];

    public function __construct(private EntityManager $entities, private User $user, private Acl $acl) {}

    public function pair(bool $enabled): array
    {
        if (!$this->joseph($this->user)) throw new Forbidden();
        $token = $enabled ? bin2hex(random_bytes(32)) : null;
        return $this->entities->getTransactionManager()->run(function () use ($token): array {
            $this->entities->getRDBRepository('User')->forUpdate()->where(['id' => $this->user->getId()])->findOne();
            $device = $this->entities->getRDBRepository(self::DEVICE)->where(['deviceKey' => 'listing-refresh'])->findOne() ??
                $this->entities->getNewEntity(self::DEVICE);
            $device->set(['name' => 'Listing refresh browser', 'deviceKey' => 'listing-refresh', 'ownerId' => $this->user->getId(),
                'tokenDigest' => $token ? hash('sha256', $token) : '', 'expiresAt' => $token ? self::after(90) : null]);
            $this->entities->saveEntity($device, ['silent' => true]);
            return ['token' => $token, 'expiresAt' => $device->get('expiresAt')];
        });
    }

    public function device(?string $token): User
    {
        if (!$token || !preg_match('/^[a-f0-9]{64}$/D', $token)) throw new Forbidden();
        $device = $this->entities->getRDBRepository(self::DEVICE)->where(['deviceKey' => 'listing-refresh'])->findOne();
        $owner = $device ? $this->entities->getEntityById('User', $device->get('ownerId')) : null;
        if (!$owner instanceof User || !$this->joseph($owner) || $device->get('expiresAt') <= self::after(0) ||
            !hash_equals((string) $device->get('tokenDigest'), hash('sha256', $token))) throw new Forbidden();
        return $owner;
    }

    public function due(): array
    {
        $rows = $this->entities->getRDBRepository(self::PROPOSAL)->where(['status' => 'Approved'])
            ->order('decidedAt', 'DESC')->find();
        $due = $seen = [];
        foreach ($rows as $row) {
            $source = $this->source($row);
            $key = $row->get('propertyId') . ':' . ($source['source'] ?? '');
            if (isset($seen[$key]) || !LoopNetData::domain($source['source'] ?? null)) continue;
            $seen[$key] = true;
            $ready = $row->get('refreshDueAt');
            if ($row->get('refreshPending') || ($ready && $ready > self::after(0))) continue;
            $property = $this->entities->getEntityById(self::PROPERTY, $row->get('propertyId'));
            if (!$property || $source['address'] !== LoopNetData::address($property)) continue;
            $due[] = ['id' => $row->getId(), 'source' => $source['source'], 'address' => $source['address'], 'due' => $ready];
        }
        usort($due, fn ($a, $b) => ($a['due'] ?? '') <=> ($b['due'] ?? ''));
        return ['items' => array_slice($due, 0, 20), 'more' => count($due) > 20];
    }

    public function record(string $propertyId, array $outcomes, User $actor): void
    {
        $clean = [];
        foreach ($outcomes as $result) {
            $result = (array) $result;
            $domain = $result['domain'] ?? '';
            if (in_array($domain, ['loopnet.com', ...LoopNetData::BROKERS], true) &&
                in_array($result['status'] ?? null, self::OUTCOMES, true)) {
                $clean[$domain] = $result['status'];
            }
        }
        if (!$clean) return;
        $this->entities->createEntity('EliListingLookup', ['name' => 'Public listing lookup', 'propertyId' => $propertyId,
            'checkedById' => $actor->getId(), 'checkedAt' => self::after(0), 'outcomes' => json_encode($clean, JSON_THROW_ON_ERROR)],
            ['silent' => true]);
    }

    public function startLookup(array $ids): array
    {
        $limit = self::runLimit(getenv('ELI_ENRICH_RUN_LIMIT'));
        if (!$ids || count($ids) > $limit) throw new BadRequest("Select between 1 and $limit properties per run.");
        if (count(array_unique($ids)) !== count($ids)) throw new BadRequest('Select each property once.');
        $actor = $this->user->getId();
        return $this->entities->getTransactionManager()->run(function () use ($ids, $actor): array {
            $this->entities->getRDBRepository('User')->forUpdate()->where(['id' => $actor])->findOne();
            $now = new \DateTimeImmutable('now', new \DateTimeZone('America/New_York'));
            $cutoff = $now->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $used = $this->entities->getRDBRepository('EliListingLookup')
                ->where(['checkedById' => $actor, 'checkedAt>=' => $cutoff])->count();
            if ($used + count($ids) > 20) {
                throw new BadRequest('Daily limit is 20 properties. Choose fewer or try after midnight Eastern time.');
            }
            $jobs = [];
            foreach ($ids as $id) {
                $property = $this->entities->getEntityById(self::PROPERTY, $id);
                if (!$property || !$this->acl->checkEntityRead($property) || !$this->acl->checkEntityEdit($property)) {
                    throw new NotFound();
                }
                $row = $this->entities->createEntity('EliListingLookup', [
                    'name' => 'Property lookup', 'propertyId' => $id, 'checkedById' => $actor,
                    'checkedAt' => gmdate('Y-m-d H:i:s'), 'outcomes' => '[]',
                ], ['silent' => true]);
                $jobs[$id] = $row->getId();
            }
            return ['jobs' => $jobs];
        });
    }

    public static function runLimit(string|false $configured): int
    {
        return ctype_digit((string) $configured) ? max(1, min(10, (int) $configured)) : 5;
    }

    public function manualLog(string $job, array $outcomes): array
    {
        $row = $this->entities->getEntityById('EliListingLookup', $job);
        if (!$row || $row->get('checkedById') !== $this->user->getId()) throw new NotFound();
        $clean = [];
        foreach (array_slice($outcomes, 0, 10000) as $outcome) {
            $outcome = (array) $outcome;
            $status = $outcome['status'] ?? null;
            if (!in_array($status, ['found', 'blocked', 'rejected', 'skipped'], true)) continue;
            $url = is_string($outcome['url'] ?? null) ? substr($outcome['url'], 0, 1000) : '';
            $host = preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST));
            if ($url !== '' && (parse_url($url, PHP_URL_SCHEME) !== 'https' ||
                !in_array($host, ['loopnet.com', ...LoopNetData::BROKERS], true))) continue;
            $clean[] = ['url' => $url, 'status' => $status,
                'reason' => is_string($outcome['reason'] ?? null) ? mb_substr($outcome['reason'], 0, 800) : ''];
        }
        $row->set('outcomes', json_encode($clean, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        $this->entities->saveEntity($row, ['silent' => true]);
        return ['recorded' => true];
    }

    public function lookupReport(): array
    {
        if (!$this->user->isAdmin()) throw new Forbidden();
        $rows = $this->entities->getRDBRepository('EliListingLookup')->order('checkedAt', 'DESC')->limit(0, 30)->find();
        $result = [];
        foreach ($rows as $row) {
            $result[] = ['propertyId' => $row->get('propertyId'), 'at' => $row->get('checkedAt'),
                'outcomes' => json_decode($row->get('outcomes') ?? '[]', true) ?: []];
        }
        return ['rows' => $result];
    }

    public function observe(string $id, array $report, User $actor): array
    {
        $outcome = $report['status'] ?? '';
        if (!in_array($outcome, self::OUTCOMES, true)) throw new BadRequest('Invalid lookup outcome.');
        return $this->entities->getTransactionManager()->run(function () use ($id, $report, $outcome, $actor): array {
            [$row, $property] = $this->locked($id);
            if ($row->get('refreshPending') || ($row->get('refreshDueAt') && $row->get('refreshDueAt') > self::after(0))) {
                return ['pending' => (bool) $row->get('refreshPending')];
            }
            $source = $this->source($row);
            $data = $this->data($row, $source);
            $address = LoopNetData::address($property);
            if ($source['address'] !== $address) throw new Conflict('The property address changed.');
            if ($outcome === 'match') {
                $sample = (array) ($report['observation'] ?? []);
                LoopNetData::assertAddress($sample, $address);
                $market = $sample['market'] ?? null;
                if (($sample['source'] ?? null) !== $source['source'] || !is_string($market) || !isset(self::STATUSES[$market])) {
                    throw new BadRequest('The observation does not match the watched URL.');
                }
                $next = ['market' => $market, 'specs' => $market === 'active' ?
                    LoopNetData::marketSpecs((array) ($sample['specs'] ?? [])) : []];
                $proposed = $this->different($data['baseline'], $next);
                $diff = [];
                foreach ($proposed as $field => $value) {
                    $old = $property->get($field);
                    if (!$this->same($old, $value)) $diff[$field] = ['old' => $old, 'new' => $value];
                }
                if ($diff) {
                    $data['change'] = ['diff' => $diff, 'observed' => $next, 'checkedAt' => self::after(0)];
                } else {
                    $data['baseline'] = $this->merge($data['baseline'], $next);
                }
            }
            $this->record($property->getId(), [['domain' => LoopNetData::domain($source['source']), 'status' => $outcome]], $actor);
            $this->save($row, $data, self::after(7));
            return ['pending' => isset($data['change'])];
        });
    }

    public function pending(): array
    {
        $pending = [];
        foreach ($this->entities->getRDBRepository(self::PROPOSAL)->where(['refreshPending' => true])->find() as $row) {
            $property = $this->entities->getEntityById(self::PROPERTY, $row->get('propertyId'));
            if (!$property || !$this->acl->checkEntityEdit($property)) continue;
            $pending[] = ['id' => $row->getId(), 'name' => implode(', ', array_filter(LoopNetData::address($property)))];
        }
        return $pending;
    }

    public function review(string $id): array
    {
        $row = $this->entities->getEntityById(self::PROPOSAL, $id);
        $property = $row ? $this->entities->getEntityById(self::PROPERTY, $row->get('propertyId')) : null;
        if (!$property || !$row->get('refreshPending') || !$this->acl->checkEntityEdit($property)) throw new NotFound();
        $source = $this->source($row);
        $data = $this->data($row, $source)['change'];
        $fields = [];
        foreach ($data['diff'] as $field => $values) {
            if (!$this->acl->checkField(self::PROPERTY, $field)) throw new Forbidden();
            $fields[] = ['label' => self::FIELDS[$field]] + $values;
        }
        return ['id' => $id, 'source' => $source['source'], 'address' => $source['address'], 'checkedAt' => $data['checkedAt'],
            'market' => $data['observed']['market'], 'fields' => $fields];
    }

    public function decide(string $id, bool $approve): array
    {
        return $this->entities->getTransactionManager()->run(function () use ($id, $approve): array {
            [$row, $property] = $this->locked($id);
            if (!$this->acl->checkEntityEdit($property)) throw new Forbidden();
            $source = $this->source($row);
            $data = $this->data($row, $source);
            $change = $data['change'] ?? throw new Conflict('The refresh was already reviewed.');
            if ($approve) {
                if (LoopNetData::address($property) !== $source['address']) throw new Conflict('The property address changed.');
                $changes = [];
                foreach ($change['diff'] as $key => $values) {
                    if (!isset(self::FIELDS[$key]) || !$this->acl->checkField(self::PROPERTY, $key, 'edit')) throw new Forbidden();
                    if (!$this->same($property->get($key), $values['old'])) throw new Conflict('CRM values changed since this review was staged.');
                    $changes[$key] = $values['new'];
                }
                $market = $change['observed']['market'];
                $label = $market === 'active' ? 'Listing refresh' : '* Listing refresh — verify before use';
                $property->set($changes + ['eliLoopNetEvidence' => trim((string) $property->get('eliLoopNetEvidence') .
                    "\n\n$label · $market · Observed " . $change['checkedAt'] . " UTC\n" . $source['source'])]);
                $this->entities->saveEntity($property, ['silent' => true]);
                $data['baseline'] = $this->merge($data['baseline'], $change['observed']);
            }
            $data['lastDecision'] = ['action' => $approve ? 'Approved' : 'Rejected', 'actor' => $this->user->getId(),
                'at' => self::after(0), 'change' => $change];
            unset($data['change']);
            $after = self::after($approve ? 7 : 30);
            $this->save($row, $data, $after);
            return ['status' => $data['lastDecision']['action'], 'nextCheck' => $after];
        });
    }

    private function different(array $prior, array $next): array
    {
        $result = [];
        if ($prior['market'] !== $next['market']) $result['status'] = self::STATUSES[$next['market']];
        foreach ($next['specs'] as $key => $value) {
            if (!$this->same($prior['specs'][$key] ?? null, $value)) $result[$key] = $value;
        }
        if (isset($result['eliAskingRent']) || isset($result['eliRentBasis'])) {
            $result += array_intersect_key($next['specs'], ['eliAskingRent' => true, 'eliRentBasis' => true]);
        }
        if (isset($result['eliSalePerSf']) xor isset($result['eliSaleTotal'])) {
            $result['eliSaleBasis'] = isset($result['eliSalePerSf']) ? 'USD/SF' : 'USD total';
        }
        return $result;
    }

    private function same(mixed $left, mixed $right): bool
    {
        return $left === $right || (is_numeric($left) && is_numeric($right) && (float) $left === (float) $right);
    }

    private function merge(array $prior, array $next): array
    {
        return ['market' => $next['market'], 'specs' => $next['specs'] + $prior['specs']];
    }

    private function locked(string $id): array
    {
        $initial = $this->entities->getEntityById(self::PROPOSAL, $id) ?? throw new NotFound();
        $property = $this->entities->getRDBRepository(self::PROPERTY)->forUpdate()
            ->where(['id' => $initial->get('propertyId')])->findOne() ?? throw new NotFound();
        $row = $this->entities->getRDBRepository(self::PROPOSAL)->forUpdate()
            ->where(['id' => $id, 'status' => 'Approved'])->findOne() ?? throw new NotFound();
        return [$row, $property];
    }

    private function source(Entity $row): array
    {
        return json_decode($row->get('payload'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function data(Entity $row, array $source): array
    {
        return json_decode($row->get('refreshData') ?: '{}', true, flags: JSON_THROW_ON_ERROR) +
            ['baseline' => ['market' => $source['market'] ?? ($source['kind'] === 'listing' ? 'active' : 'off-market'),
                'specs' => $source['marketSpecs'] ?? LoopNetData::marketSpecs($source['specs'])]];
    }

    private function save(Entity $row, array $data, string $after): void
    {
        $row->set(['refreshData' => json_encode($data, JSON_THROW_ON_ERROR),
            'refreshPending' => isset($data['change']), 'refreshDueAt' => $after]);
        $this->entities->saveEntity($row, ['silent' => true]);
    }

    private function joseph(User $user): bool
    {
        $name = trim((string) getenv('ELI_GOOGLE_JOSEPH_USERNAME'));
        return $name !== '' && $user->isAdmin() && $user->isActive() && $user->get('userName') === $name;
    }

    private static function after(int $days): string
    {
        return gmdate('Y-m-d H:i:s', strtotime("+$days days"));
    }
}
