<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Hooks\RealEstateProperty;

use Espo\Modules\EliIndustrialCRM\Tools\PropertyLocation;
use Espo\ORM\Entity;

final class Geocode
{
    public function __construct(private PropertyLocation $location) {}

    public function beforeSave(Entity $entity, array $options): void
    {
        if (empty($options[PropertyLocation::SAVE_OPTION])) {
            $this->location->updateOnSave($entity);
        }
    }
}
