<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Hooks\Common;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Entities\User;
use Espo\Modules\EliIndustrialCRM\Tools\DealStage;
use Espo\Modules\EliIndustrialCRM\Tools\Matcher;
use Espo\Modules\EliIndustrialCRM\Tools\Matching;
use Espo\Modules\EliIndustrialCRM\Tools\PropertyArea;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use InvalidArgumentException;

final class IndustrialRecords
{
    public static int $order = 12;

    private const OWNED = [
        'Account', 'Contact', 'Opportunity', 'Task', 'Meeting', 'RealEstateProperty', 'RealEstateRequest',
        'EliListing', 'EliLease', 'EliNote',
    ];

    public function __construct(private Matcher $matcher, private User $user, private Acl $acl, private EntityManager $entities) {}

    public function beforeSave(Entity $entity, array $options): void
    {
        $type = $entity->getEntityType();
        if (in_array($type, self::OWNED, true)) {
            if (!$entity->get('assignedUserId') && ($this->user->isRegular() || $this->user->isAdmin())) {
                $entity->set('assignedUserId', $this->user->getId());
            }
            if (($entity->isNew() || $entity->isAttributeChanged('teamsIds')) &&
                !$entity->get('teamsIds') && $this->user->get('defaultTeamId')) {
                $entity->set('teamsIds', [$this->user->get('defaultTeamId')]);
            }
        }
        if ($type === 'EliNote' && $entity->isNew() && trim((string) $entity->get('name')) === '') {
            $entity->set('name', 'Working note');
        }
        if ($type === 'RealEstateRequest') {
            $this->preventClearingDealType($entity, 'eliTransaction');
            if (!$entity->get('propertyType') || $entity->get('propertyType') === 'Apartment') {
                $entity->set('propertyType', 'Warehouse');
            }
            $entity->set('type', match ($entity->get('eliTransaction')) {
                'Lease' => 'Rent',
                'Buy' => 'Sale',
                'Unknown' => 'Unknown',
                default => null,
            });
            try {
                $missing = $this->matcher->missingCriteria((array) $entity->getValueMap());
            } catch (InvalidArgumentException $exception) {
                throw new BadRequest($exception->getMessage());
            }
            $entity->set('eliMissingCriteria', implode(' ', $missing));
        }
        if ($type === 'RealEstateProperty') {
            $this->preventClearingDealType($entity, 'eliOffering');
            PropertyArea::validate($entity, $this->acl);
            $entity->set('requestType', match ($entity->get('eliOffering')) {
                'Lease' => 'Rent',
                'Sale' => 'Sale',
                default => null,
            });
            $values = (array) $entity->getValueMap();
            if (Matcher::hasAmbiguousQuote($values)) {
                $entity->set(['eliSaleTotal' => null, 'eliSalePerSf' => null]);
            }
            $entity->set('eliMissingData', implode(', ', Matcher::missingPropertyFields($values)));
        }
        if ($type === 'EliListing' && $entity->get('status') === 'Active' &&
            !$entity->get('partyId') && !$entity->get('companyId')) {
            throw new BadRequest('An active listing needs a represented Contact or Company.');
        }
        if ($type === 'EliLease') {
            if ($entity->get('startsOn') && $entity->get('endsOn') < $entity->get('startsOn')) {
                throw new BadRequest('Lease end date precedes start date.');
            }
            if ($entity->get('tenantLegalName')) {
                $entity->set('name', mb_substr($entity->get('tenantLegalName') . ' — Lease', 0, 255));
            }
        }
        if ($type === 'Lead' || $type === 'Opportunity') {
            $opportunity = $type === 'Opportunity';
            // Only the validated matcher conversion passes this server-side save option.
            $pipeline = $entity->get('eliPipeline');
            $initialStage = !$opportunity ? DealStage::NEW : $entity->get('eliStage') ?? DealStage::NEW;
            if ($pipeline === DealStage::LANDLORD && $initialStage === DealStage::NEW) {
                $initialStage = DealStage::LANDLORD_NEW;
            }
            if ($opportunity && ($options[Matching::CONVERSION_SAVE_OPTION] ?? false) === true) {
                $initialStage = $pipeline === DealStage::LANDLORD ? DealStage::LANDLORD_NEW : DealStage::MATCHING;
            }
            $this->leadStage($entity, $opportunity, $initialStage);
        }
    }

    public function afterSave(Entity $entity): void
    {
        if ($entity->getEntityType() === 'RealEstateProperty') {
            PropertyArea::fillBlankTotal($entity, $this->acl, $this->entities);
        }
    }

    private function preventClearingDealType(Entity $entity, string $field): void
    {
        if (!$entity->isNew() && $entity->isAttributeChanged($field) && $entity->getFetched($field) && !$entity->get($field)) {
            throw new BadRequest('Choose a deal type, or choose Unknown.');
        }
    }

    private function leadStage(Entity $entity, bool $opportunity, mixed $initialStage): void
    {
        if ($entity->isNew()) {
            $entity->set('eliStage', $initialStage);
        } elseif ($entity->isAttributeChanged('eliStage')) {
            $from = $entity->getFetched('eliStage');
            $to = $entity->get('eliStage');
            $allowed = $opportunity ?
                DealStage::canMoveOpportunity($entity->get('eliPipeline'), $from, $to) :
                DealStage::canMove($from, $to);
            if (!$allowed) {
                throw new BadRequest('Choose an allowed move from the current stage.');
            }
        } elseif (!$opportunity || !$entity->isAttributeChanged('eliPipeline')) {
            if ($opportunity && $entity->isAttributeChanged('stage')) {
                throw new BadRequest('Use the CRM lead stage to move an opportunity.');
            }
            return;
        }
        if ($opportunity) {
            if (!DealStage::valid($entity->get('eliPipeline'), $entity->get('eliStage'))) {
                throw new BadRequest('Choose a valid pipeline and stage. Historical stages need review.');
            }
            $entity->set('stage', DealStage::stock($entity->get('eliStage')));
        }
    }
}
