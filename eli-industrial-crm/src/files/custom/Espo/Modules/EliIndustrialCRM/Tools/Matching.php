<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use InvalidArgumentException;

final class Matching
{
    public function __construct(
        private Records $records,
        private Matcher $matcher,
        private EntityManager $entities,
        private Acl $acl,
        private Fixtures $fixtures,
    ) {}

    public function find(string $id): array
    {
        $requirement = $this->records->read('RealEstateRequest', $id);
        $this->checkFields();
        $criteria = (array) $requirement->getValueMap();
        $missing = $this->missingCriteria($criteria);
        $result = ['matches' => [], 'rejected' => [], 'missingCriteria' => $missing];
        if ($missing) {
            return $result;
        }

        $today = gmdate('Y-m-d');
        foreach ($this->visiblePropertyValues() as $property) {
            $match = $this->matcher->evaluate($criteria, $property, $today);
            $result[$match['eligible'] ? 'matches' : 'rejected'][] = $match;
        }
        usort($result['matches'], $this->matcher->compare(...));
        foreach ($result['matches'] as $index => &$match) {
            $match['rank'] = $index + 1;
        }
        unset($match);

        return $result;
    }

    public function convert(string $requestId, string $propertyId): array
    {
        if (!$this->acl->checkScope('Opportunity', 'create')) {
            throw new Forbidden();
        }
        $this->checkFields();

        return $this->entities->getTransactionManager()->run(function () use ($requestId, $propertyId): array {
            $request = $this->locked('RealEstateRequest', $requestId);
            $property = $this->locked('RealEstateProperty', $propertyId);
            if (!$this->acl->checkEntityEdit($request)) {
                throw new Forbidden();
            }
            $key = "$requestId:$propertyId";
            $prior = $this->entities->getRDBRepository('EliConversion')->where(['conversionKey' => $key])->findOne();
            if ($prior) {
                $deal = $this->records->read('Opportunity', $prior->get('opportunityId'));
                return ['id' => $deal->getId(), 'replayed' => true];
            }
            $criteria = (array) $request->getValueMap();
            $this->missingCriteria($criteria);
            $match = $this->matcher->evaluate($criteria, $this->propertyValues($property), gmdate('Y-m-d'));
            if (!$match['eligible']) {
                throw new BadRequest('This property no longer satisfies the requirement.');
            }
            $accountId = $request->get('eliCompanyId');
            $contactId = $request->get('contactId');
            if (!$accountId && !$contactId) {
                throw new BadRequest('Link a Contact or Company to the requirement first.');
            }
            if ($accountId) {
                $this->records->read('Account', $accountId);
            }
            if ($contactId) {
                $this->records->read('Contact', $contactId);
            }
            $deal = $this->records->save('Opportunity', [
                'name' => $property->get('name') . ' — ' . $request->get('name'),
                'requestId' => $requestId, 'propertyId' => $propertyId, 'accountId' => $accountId,
                'stage' => 'Qualification', 'eliPipeline' => DealStage::TENANT, 'eliStage' => 'Requirements qualified',
            ]);
            if ($contactId) {
                $this->entities->getRDBRepository('Opportunity')->getRelation($deal, 'contacts')->relateById($contactId);
            }
            $conversion = $this->records->save('EliConversion', [
                'name' => 'Match conversion', 'conversionKey' => $key, 'propertyId' => $propertyId,
                'requirementId' => $requestId, 'opportunityId' => $deal->getId(),
            ]);
            if ($this->fixtures->contains('RealEstateProperty', $propertyId) &&
                $this->fixtures->contains('RealEstateRequest', $requestId)) {
                $this->fixtures->register($deal);
                $this->fixtures->register($conversion);
            }

            return ['id' => $deal->getId(), 'replayed' => false];
        });
    }

    public function counts(): array
    {
        $this->checkFields();
        $counts = ['RealEstateRequest' => [], 'RealEstateProperty' => []];
        foreach ($this->visibleMatches() as [$requirement, $matches]) {
            $counts['RealEstateRequest'][$requirement->getId()] = count($matches);
            foreach ($matches as $propertyId) {
                $counts['RealEstateProperty'][$propertyId] = ($counts['RealEstateProperty'][$propertyId] ?? 0) + 1;
            }
        }
        return $counts;
    }

    public function todayCounts(string $from, string $until): array
    {
        $result = [];
        foreach ($this->visibleMatches([$from, $until]) as [$requirement, $matches]) {
            if ($matches) {
                $result[] = ['id' => $requirement->getId(), 'name' => $requirement->get('name'), 'total' => count($matches)];
            }
        }
        return $result;
    }

    private function visibleMatches(?array $day = null): iterable
    {
        $properties = null;
        $newProperties = [];
        $today = gmdate('Y-m-d');
        foreach ($this->records->visible('RealEstateRequest') as $requirement) {
            if ($properties === null) {
                $properties = iterator_to_array($this->visiblePropertyValues(), false);
                if ($day !== null && $this->acl->checkField('RealEstateProperty', 'createdAt')) {
                    $newProperties = array_filter($properties, fn ($property) => $this->withinDay($property['createdAt'] ?? null, $day));
                }
            }
            $allProperties = $day === null || $this->withinDay($requirement->get('createdAt'), $day);
            $matches = [];
            if (!$allProperties && !$newProperties) {
                yield [$requirement, $matches];
                continue;
            }
            $candidates = $allProperties ? $properties : $newProperties;
            if ($day !== null) $this->checkFields();
            $criteria = (array) $requirement->getValueMap();
            if ($this->missingCriteria($criteria)) {
                yield [$requirement, $matches];
                continue;
            }
            foreach ($candidates as $property) {
                if ($this->matcher->evaluate($criteria, $property, $today)['eligible']) {
                    $matches[] = $property['id'];
                }
            }
            yield [$requirement, $matches];
        }
    }

    private function withinDay(?string $created, array $day): bool
    {
        return $created !== null && $created >= $day[0] && $created < $day[1];
    }

    private function visiblePropertyValues(): iterable
    {
        $fields = [...Matcher::PROPERTY_FIELDS, ...array_keys(Matcher::SPECS), 'addressStreet', 'addressState', 'eliCounty', 'createdAt'];
        foreach ($this->records->visible('RealEstateProperty', $fields) as $property) {
            yield $this->propertyValues($property);
        }
    }

    private function locked(string $type, string $id): Entity
    {
        $entity = $this->entities->getRDBRepository($type)->forUpdate()->where(['id' => $id])->findOne();
        if (!$entity || !$this->acl->checkEntityRead($entity)) {
            throw new NotFound();
        }
        return $entity;
    }

    private function missingCriteria(array $criteria): array
    {
        try {
            return $this->matcher->missingCriteria($criteria);
        } catch (InvalidArgumentException $exception) {
            throw new BadRequest($exception->getMessage());
        }
    }

    private function propertyValues(Entity $property): array
    {
        $values = (array) $property->getValueMap();
        if (!$this->acl->checkField('RealEstateProperty', 'eliCounty')) {
            unset($values['eliCounty']);
        }
        return $values;
    }

    private function checkFields(): void
    {
        $specs = array_keys(Matcher::SPECS);
        $property = array_map(static fn ($field) => $field === 'addressCity' ? 'address' : $field, Matcher::PROPERTY_FIELDS);
        $this->records->requireFields('RealEstateProperty', array_merge($property, $specs));
        $this->records->requireFields('RealEstateRequest', array_merge(Matcher::REQUIREMENT_FIELDS, $specs));
    }
}
