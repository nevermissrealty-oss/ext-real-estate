<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use InvalidArgumentException;

final class Matching
{
    public const CONVERSION_SAVE_OPTION = 'eliMatcherConversion';

    public function __construct(
        private Records $records,
        private Matcher $matcher,
        private EntityManager $entities,
        private Acl $acl,
        private Fixtures $fixtures,
        private CreateContext $context,
    ) {}

    public function find(string $id): array
    {
        $requirement = $this->records->read('RealEstateRequest', $id);
        $this->checkFields();
        $criteria = (array) $requirement->getValueMap();
        $missing = $this->missingCriteria($criteria);
        $result = ['matches' => [], 'rejected' => [], 'missingCriteria' => $missing,
            'locationNote' => MatchLocation::parse($criteria['eliTowns'] ?? null)['review'],
            'requirementName' => $this->acl->checkField('RealEstateRequest', 'name') ? $requirement->get('name') : null];
        if ($missing) {
            return $result;
        }

        $today = gmdate('Y-m-d');
        foreach ($this->visiblePropertyValues(PropertyArea::readableFields($this->acl)) as $property) {
            $match = $this->matcher->evaluate($criteria, $property, $today);
            $area = PropertyArea::summary($property);
            if ($area !== null) $match['buildingArea'] = $area;
            $result[$match['eligible'] ? 'matches' : 'rejected'][] = $match;
        }
        return $this->rank($result);
    }

    public function findRequirements(string $id): array
    {
        $property = $this->records->read('RealEstateProperty', $id);
        $this->checkFields();
        $this->records->requireFields('RealEstateRequest', ['name', 'status']);
        $values = $this->propertyValues($property);
        $result = ['matches' => [], 'rejected' => [], 'missingCriteria' => [],
            'propertyName' => $this->acl->checkField('RealEstateProperty', 'name') ? $property->get('name') : null];
        $today = gmdate('Y-m-d');
        foreach ($this->records->visible('RealEstateRequest') as $requirement) {
            // Only terminal requirements are excluded; blank status is still open (Hark item 11).
            if (in_array($requirement->get('status'), ['Completed', 'Canceled', 'Lost'], true)) continue;
            $match = $this->matcher->evaluate((array) $requirement->getValueMap(), $values, $today);
            $match['id'] = $requirement->getId();
            $match['name'] = $requirement->get('name');
            $result[$match['eligible'] ? 'matches' : 'rejected'][] = $match;
        }
        return $this->rank($result);
    }

    private function rank(array $result): array
    {
        usort($result['matches'], $this->matcher->compare(...));
        foreach ($result['matches'] as $index => &$match) {
            $match['rank'] = $index + 1;
        }
        unset($match);
        foreach ($result['rejected'] as &$row) {
            $row['nearMiss'] = !$row['failed'] && (bool) $row['missing'];
        }
        unset($row);
        return $result;
    }

    public function conversionDefaults(string $requestId, string $propertyId): array
    {
        $request = $this->records->read('RealEstateRequest', $requestId);
        $property = $this->records->read('RealEstateProperty', $propertyId);
        return $this->conversionContext($request, $property);
    }

    private function conversionContext(Entity $request, Entity $property): array
    {
        if (!$this->acl->checkScope('Opportunity', 'create') || !$this->acl->checkEntityEdit($request)) {
            throw new Forbidden();
        }
        $this->checkFields();
        $existing = $this->entities->getRDBRepository('Opportunity')
            ->where(['requestId' => $request->getId(), 'propertyId' => $property->getId()])->limit(0, 2)->find();
        if (count($existing) > 1) throw new Conflict('More than one opportunity already links this requirement and property.');
        foreach ($existing as $deal) {
            if (!$this->acl->checkEntityRead($deal)) throw new Conflict('This requirement and property already have an opportunity.');
            return ['id' => $deal->getId(), 'replayed' => true];
        }
        $criteria = (array) $request->getValueMap();
        $this->missingCriteria($criteria);
        if (!$this->matcher->evaluate($criteria, $this->propertyValues($property), gmdate('Y-m-d'))['eligible']) {
            throw new BadRequest('This property no longer satisfies the requirement.');
        }
        $values = $this->context->opportunity($request, $property);
        $values['eliStage'] = DealStage::MATCHING;
        foreach (['name', 'request', 'property', 'eliPipeline', 'eliStage', 'assignedUser', 'teams',
            ...(isset($values['accountId']) ? ['account'] : []), ...(isset($values['contactId']) ? ['contacts'] : [])] as $field) {
            if (!$this->acl->checkField('Opportunity', $field, 'edit')) throw new Forbidden();
        }
        $needsParty = !isset($values['accountId']) && !isset($values['contactId']);
        return ['attributes' => $values, 'needsParty' => $needsParty,
            'partyOptions' => $needsParty ? $this->context->partyOptions($request) : []];
    }

    public function convert(string $requestId, string $propertyId, mixed $name = null, mixed $party = null): array
    {
        if ($party !== null && !is_object($party)) throw new BadRequest('Choose a contact or company to link.');
        return $this->entities->getTransactionManager()->run(function () use ($requestId, $propertyId, $name, $party): array {
            $request = $this->locked('RealEstateRequest', $requestId);
            $property = $this->locked('RealEstateProperty', $propertyId);
            $context = $this->conversionContext($request, $property);
            if (isset($context['id'])) return $context;
            if ($context['needsParty']) {
                $this->context->linkRequirementParty($request, $party);
                $context = $this->conversionContext($request, $property);
            } elseif ($party !== null) {
                throw new Conflict('This requirement was linked while the form was open. Reopen the opportunity form.');
            }
            $key = "$requestId:$propertyId";
            $prior = $this->entities->getRDBRepository('EliConversion')->where(['conversionKey' => $key])->findOne();
            if ($prior) {
                throw new Conflict('A previous conversion already exists. Review it before creating another opportunity.');
            }
            $values = $context['attributes'];
            $name ??= $values['name'];
            if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 255) {
                throw new BadRequest('Enter an opportunity name of at most 255 characters.');
            }
            [$owner, $team] = $this->context->assignment();
            $deal = $this->records->save('Opportunity', [
                'name' => trim($name), 'requestId' => $requestId, 'propertyId' => $propertyId,
                'accountId' => $values['accountId'] ?? null, 'contactId' => $values['contactId'] ?? null,
                'contactsIds' => $values['contactsIds'] ?? [],
                'eliPipeline' => $values['eliPipeline'], 'eliStage' => $values['eliStage'],
            ], $owner, $team, [self::CONVERSION_SAVE_OPTION => true]);
            $conversion = $this->records->save('EliConversion', [
                'name' => 'Match conversion', 'conversionKey' => $key, 'propertyId' => $propertyId,
                'requirementId' => $requestId, 'opportunityId' => $deal->getId(),
            ], $owner, $team);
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
            // Only terminal requirements are excluded; blank status is still open (Hark item 11).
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

    private function visiblePropertyValues(array $areaFields = []): iterable
    {
        $fields = [...Matcher::PROPERTY_FIELDS, ...array_keys(Matcher::SPECS), 'addressStreet', 'addressState', 'eliCounty', 'createdAt', ...$areaFields];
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
