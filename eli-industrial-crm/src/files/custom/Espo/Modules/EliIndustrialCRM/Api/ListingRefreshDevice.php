<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Modules\EliIndustrialCRM\Tools\ListingRefresh;

final class ListingRefreshDevice implements Action
{
    public function __construct(private ListingRefresh $refresh) {}

    public function process(Request $request): Response
    {
        $owner = $this->refresh->device($request->getHeader('X-Eli-Listing-Token'));
        if (strtoupper($request->getMethod()) === 'GET') {
            $data = $this->refresh->due();
        } else {
            $input = (array) $request->getParsedBody();
            $id = $input['id'] ?? null;
            if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id)) throw new BadRequest('Invalid watch ID.');
            $data = $this->refresh->observe($id, $input, $owner);
        }
        $response = ResponseComposer::json($data);
        $response->setHeader('Cache-Control', 'no-store');
        return $response;
    }
}
