<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Hooks\Common;

use Espo\Core\Exceptions\BadRequest;
use Espo\Entities\User;
use Espo\Modules\EliIndustrialCRM\Tools\DealStage;
use Espo\Modules\EliIndustrialCRM\Tools\Matcher;
use Espo\ORM\Entity;
use InvalidArgumentException;

final class IndustrialRecords
{
    public static int $order = 12;

    private const OWNED = [
        'Account', 'Contact', 'Opportunity', 'Task', 'Meeting', 'RealEstateProperty', 'RealEstateRequest',
        'EliListing', 'EliLease', 'EliNote',
    ];

    public function __construct(private Matcher $matcher, private User $user) {}

    public function beforeSave(Entity $entity): void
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
        if ($type === 'RealEstateRequest') {
            if (!$entity->get('propertyType') || $entity->get('propertyType') === 'Apartment') {
                $entity->set('propertyType', 'Warehouse');
            }
            $entity->set('type', match ($entity->get('eliTransaction')) {
                'Lease' => 'Rent',
                'Buy' => 'Sale',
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
        if ($type === 'Opportunity') {
            $pipeline = $entity->get('eliPipeline');
            $stage = $entity->get('eliStage');
            $pipelineChanged = $entity->isAttributeChanged('eliPipeline');
            $stageChanged = $entity->isAttributeChanged('eliStage');
            if (!$entity->isNew() && !$pipelineChanged && !$stageChanged) {
                if ($entity->isAttributeChanged('stage')) {
                    throw new BadRequest('Use the stage from the selected representation pipeline.');
                }
                return;
            }
            if (!DealStage::valid($pipeline, $stage) ||
                (!$entity->isNew() && $pipelineChanged && !$stageChanged && $entity->get('eliStagePipeline') !== $pipeline)) {
                throw new BadRequest('Choose a pipeline and one of its stages together.');
            }
            $entity->set('stage', DealStage::stock($stage));
        }
    }
}
