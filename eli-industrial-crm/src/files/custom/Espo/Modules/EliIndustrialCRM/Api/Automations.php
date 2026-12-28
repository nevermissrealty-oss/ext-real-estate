<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Entities\User;
use Espo\Modules\EliIndustrialCRM\Tools\AutomationState;

final class Automations implements Action
{
    public function __construct(private User $user, private AutomationState $state) {}

    public function process(Request $request): Response
    {
        $joseph = trim((string) getenv('ELI_GOOGLE_JOSEPH_USERNAME'));
        if (!$this->user->isAdmin() || !$this->user->isActive() || $joseph === '' ||
            $this->user->get('userName') !== $joseph) {
            throw new Forbidden('Automations is restricted to Joseph.');
        }
        $operation = $request->getRouteParam('operation');
        $status = 200;
        if (strtoupper($request->getMethod()) === 'GET') {
            $data = match ($operation) {
                'access' => ['allowed' => true],
                'page' => $this->state->page(),
                'audit' => $this->state->audit((int) $request->getQueryParam('before')),
                default => throw new NotFound(),
            };
        } else {
            [$status, $data] = $this->state->change($this->user->getId(), (string) $operation,
                (array) $request->getParsedBody());
        }
        $response = ResponseComposer::json($data);
        $response->setStatus($status, $status === 200 ? null : $data['message']);
        $response->setHeader('Cache-Control', 'no-store');
        return $response;
    }
}
