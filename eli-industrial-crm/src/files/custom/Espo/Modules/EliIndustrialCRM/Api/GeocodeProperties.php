<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\Forbidden;
use Espo\Entities\User;
use Espo\Modules\EliIndustrialCRM\Tools\PropertyLocation;

final class GeocodeProperties implements Action
{
    public function __construct(private PropertyLocation $location, private User $user) {}

    public function process(Request $request): Response
    {
        if (!$this->user->isRegular() && !$this->user->isAdmin()) throw new Forbidden();
        $input = (array) $request->getParsedBody();
        $response = ResponseComposer::json($this->location->backfill($input['after'] ?? '', $input['propertyId'] ?? null));
        $response->setHeader('Cache-Control', 'no-store');
        return $response;
    }
}
