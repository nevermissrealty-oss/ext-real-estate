<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Entities\User;
use Espo\Modules\EliIndustrialCRM\Tools\LeaseExpirationBoard as Board;
use Espo\Modules\EliIndustrialCRM\Tools\LeaseExpirationImport;

final class LeaseExpirationBoard implements Action
{
    public function __construct(private Board $board, private LeaseExpirationImport $import, private User $user) {}

    public function process(Request $request): Response
    {
        if (!$this->user->isRegular() && !$this->user->isAdmin()) throw new Forbidden();
        $input = (array) $request->getParsedBody();
        $result = strtoupper($request->getMethod()) === 'GET'
            ? $this->board->list() + ['canImport' => $this->import->allowed(), 'batches' => $this->import->batches()]
            : match ($input['action'] ?? '') {
                'acknowledge' => $this->board->acknowledge($input['id'] ?? null),
                'run' => $this->board->run(),
                'preview' => $this->import->preview($input),
                'apply' => $this->import->apply($input),
                'undo' => $this->import->undo($input),
                default => throw new BadRequest('Choose a lease expiration action.'),
            };
        $response = ResponseComposer::json($result);
        $response->setHeader('Cache-Control', 'no-store');
        return $response;
    }
}
