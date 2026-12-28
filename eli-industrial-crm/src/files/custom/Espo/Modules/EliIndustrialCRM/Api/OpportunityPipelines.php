<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Api;

use Espo\Core\Acl;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Modules\EliIndustrialCRM\Tools\DealStage;
use Espo\Modules\EliIndustrialCRM\Tools\Records;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class OpportunityPipelines implements Action
{
    private const SCOPE = 'Opportunity';

    public function __construct(private Records $records, private Acl $acl, private EntityManager $entities) {}

    public function process(Request $request): Response
    {
        if (!$this->acl->checkScope(self::SCOPE, 'read') || !$this->acl->checkField(self::SCOPE, 'eliPipeline') ||
            !$this->acl->checkField(self::SCOPE, 'eliStage') || !$this->acl->checkField(self::SCOPE, 'name')) {
            throw new Forbidden();
        }
        $result = strtoupper($request->getMethod()) === 'GET' ? $this->board() : $this->move((array) $request->getParsedBody());
        $response = ResponseComposer::json($result);
        $response->setHeader('Cache-Control', 'no-store');
        return $response;
    }

    private function board(): array
    {
        $deals = $review = [];
        $related = [];
        $amount = $this->acl->checkField(self::SCOPE, 'amount');
        $nextStep = $this->acl->checkField(self::SCOPE, 'eliNextStep');
        $closeDate = $this->acl->checkField(self::SCOPE, 'closeDate');
        $propertyLink = $this->acl->checkField(self::SCOPE, 'property');
        $contactLink = $this->acl->checkField(self::SCOPE, 'contact');
        $contactList = $this->acl->checkField(self::SCOPE, 'contacts');
        $propertyName = $this->acl->checkField('RealEstateProperty', 'name');
        $contactName = $this->acl->checkField('Contact', 'name');
        $available = $this->acl->checkField('RealEstateProperty', 'eliAvailableSf');
        $building = $this->acl->checkField('RealEstateProperty', 'eliBuildingSf');
        $editStage = $this->acl->checkField(self::SCOPE, 'eliStage', 'edit');
        foreach ($this->records->visible(self::SCOPE) as $deal) {
            $pipeline = $deal->get('eliPipeline');
            $stage = $deal->get('eliStage');
            $valid = DealStage::valid($pipeline, $stage);
            $property = $propertyLink ? $this->linkedForCard('RealEstateProperty', $deal->get('propertyId'), $related) : null;
            $contact = $contactLink ? $this->linkedForCard('Contact', $deal->get('contactId'), $related) : null;
            if (!$contact && $contactList && $contactName && $this->acl->checkScope('Contact', 'read')) {
                $contacts = $this->entities->getRDBRepository(self::SCOPE)->getRelation($deal, 'contacts')->find();
                $readable = [];
                foreach ($contacts as $candidate) {
                    if ($this->acl->checkEntityRead($candidate)) $readable[] = $candidate;
                    if (count($readable) > 1) break;
                }
                if (count($readable) === 1) $contact = $readable[0];
            }
            $availableSf = $available ? $property?->get('eliAvailableSf') : null;
            $row = ['id' => $deal->getId(), 'name' => $deal->get('name'),
                'pipeline' => $pipeline, 'stage' => $stage, 'amount' => $amount ? $deal->get('amount') : null,
                'currency' => $amount ? $deal->get('amountCurrency') : null,
                'nextStep' => $nextStep ? $deal->get('eliNextStep') : null,
                'closeDate' => $closeDate ? $deal->get('closeDate') : null,
                'property' => $propertyName ? $property?->get('name') : null,
                'availableSf' => $availableSf,
                'buildingSf' => $building && $availableSf === null ? $property?->get('eliBuildingSf') : null,
                'contact' => $contactName ? $contact?->get('name') : null,
                'canMove' => $valid && $stage !== DealStage::WON && $editStage &&
                    $this->acl->checkEntityEdit($deal)];
            if ($valid) $deals[] = $row; else $review[] = $row;
        }
        return ['deals' => $deals, 'review' => $review,
            'canCreate' => $this->acl->checkScope(self::SCOPE, 'create') &&
                $this->acl->checkField(self::SCOPE, 'eliPipeline', 'edit') && $editStage];
    }

    private function linkedForCard(string $scope, ?string $id, array &$cache): ?Entity
    {
        if (!$id || !$this->acl->checkScope($scope, 'read')) return null;
        if (!array_key_exists($id, $cache[$scope] ?? [])) {
            $record = $this->entities->getEntityById($scope, $id);
            $cache[$scope][$id] = $record && $this->acl->checkEntityRead($record) ? $record : null;
        }
        return $cache[$scope][$id];
    }

    private function move(array $input): array
    {
        $id = $input['id'] ?? null;
        $pipeline = $input['pipeline'] ?? null;
        $from = $input['from'] ?? null;
        $stage = $input['stage'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id) ||
            !DealStage::valid($pipeline, $from) || !DealStage::canMoveOpportunity($pipeline, $from, $stage)) {
            throw new BadRequest('Choose an allowed move from the current stage in this pipeline.');
        }
        if (!$this->acl->checkField(self::SCOPE, 'eliStage', 'edit')) throw new Forbidden();
        return $this->entities->getTransactionManager()->run(function () use ($id, $pipeline, $from, $stage): array {
            $deal = $this->entities->getRDBRepository(self::SCOPE)->forUpdate()->where(['id' => $id])->findOne();
            if (!$deal || !$this->acl->checkEntityRead($deal)) throw new NotFound();
            if (!$this->acl->checkEntityEdit($deal)) throw new Forbidden();
            if ($deal->get('eliPipeline') !== $pipeline || $deal->get('eliStage') !== $from) {
                throw new Conflict('The opportunity changed. Refresh the board and try again.');
            }
            $deal->set('eliStage', $stage);
            $this->entities->saveEntity($deal);
            return ['stage' => $stage];
        });
    }
}
