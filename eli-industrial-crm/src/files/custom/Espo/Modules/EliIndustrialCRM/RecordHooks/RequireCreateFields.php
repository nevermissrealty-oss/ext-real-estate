<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\RecordHooks;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\Hook\CreateHook;
use Espo\ORM\Entity;

final class RequireCreateFields implements CreateHook
{
    public function process(Entity $entity, CreateParams $params): void
    {
        [$name, $dealType, $allowed] = match ($entity->getEntityType()) {
            'RealEstateProperty' => ['name', 'eliOffering', ['Sale', 'Lease', 'Both', 'Unknown']],
            'RealEstateRequest' => ['name', 'eliTransaction', ['Buy', 'Lease', 'Unknown']],
            'Account' => ['name', null, []],
            'Contact' => ['lastName', null, []],
        };
        if (trim((string) $entity->get($name)) === '') {
            throw new BadRequest($name === 'lastName' ? 'Enter the contact’s last name.' : 'Enter a name.');
        }
        if ($dealType && !in_array($entity->get($dealType), $allowed, true)) {
            throw new BadRequest('Choose a deal type.');
        }
        if ($entity->getEntityType() === 'RealEstateRequest') {
            $entity->set('type', match ($entity->get('eliTransaction')) {
                'Buy' => 'Sale',
                'Lease' => 'Rent',
                default => 'Unknown',
            });
        }
    }
}
