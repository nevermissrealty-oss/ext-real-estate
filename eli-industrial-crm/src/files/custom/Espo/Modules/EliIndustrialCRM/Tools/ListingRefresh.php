<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class ListingRefresh
{
    private const PROPOSAL = 'EliLoopNetProposal';
    private const PROPERTY = 'RealEstateProperty';
    private const FIELDS = ['status' => 'Market status', 'eliSaleTotal' => 'Sale price (USD)', 'eliSalePerSf' => 'Sale price (USD/SF)',
        'eliSaleBasis' => 'Sale price basis', 'eliAvailableSf' => 'Available SF', 'eliAskingRent' => 'Asking rent', 'eliRentBasis' => 'Rent basis'];

    public function __construct(private EntityManager $entities, private User $user, private Acl $acl) {}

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
                !in_array($host, ['loopnet.com', 'images.loopnet.com', 'images1.loopnet.com', 'images2.loopnet.com',
                    'images3.loopnet.com', 'images4.loopnet.com', ...LoopNetData::BROKERS], true))) continue;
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

}
