<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\NotFound;
use Espo\Modules\EliIndustrialCRM\Tools\LoopNetEnrichment;
use Espo\Modules\EliIndustrialCRM\Tools\ListingRefresh;

final class LoopNet implements Action
{
    public function __construct(private LoopNetEnrichment $enrichment, private ListingRefresh $refresh) {}

    public function process(Request $request): Response
    {
        $this->enrichment->requireAccess();
        $operation = $request->getRouteParam('operation');
        if (strtoupper($request->getMethod()) === 'GET') {
            $data = match ($operation) {
                'access' => ['allowed' => true],
                'list' => $this->enrichment->list(),
                'review' => $this->enrichment->review($this->id($request->getQueryParam('id'))),
                'refresh-list' => ['pending' => $this->refresh->pending()],
                'refresh-review' => $this->refresh->review($this->id($request->getQueryParam('id'))),
                default => throw new NotFound(),
            };
        } else {
            $input = (array) $request->getParsedBody();
            $data = match ($operation) {
                'stage' => $this->enrichment->stage($this->id($input['id'] ?? null), (array) ($input['candidate'] ?? [])),
                'approve', 'reject' => $this->enrichment->decide($this->id($input['id'] ?? null), $operation === 'approve'),
                'refresh-pair', 'refresh-unpair' => $this->refresh->pair($operation === 'refresh-pair'),
                'lookup-log' => $this->refresh->manualLog($this->id($input['id'] ?? null), (array) ($input['outcomes'] ?? [])),
                'refresh-approve', 'refresh-reject' => $this->refresh->decide($this->id($input['id'] ?? null), $operation === 'refresh-approve'),
                default => throw new NotFound(),
            };
        }
        $response = ResponseComposer::json($data);
        $response->setHeader('Cache-Control', 'no-store');
        return $response;
    }

    private function id(mixed $id): string
    {
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id)) throw new BadRequest('Invalid record ID.');
        return $id;
    }
}
