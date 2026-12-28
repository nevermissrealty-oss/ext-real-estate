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
    private const BUNDLED_EXTENSION_ID = 'jgndfcfhpkcllkfmmaoljnfepakddhfd';

    public function __construct(private LoopNetEnrichment $enrichment, private ListingRefresh $refresh) {}

    public function process(Request $request): Response
    {
        $this->enrichment->requireAccess();
        $operation = $request->getRouteParam('operation');
        if (strtoupper($request->getMethod()) === 'GET') {
            $data = match ($operation) {
                'access' => $this->connection(),
                'list' => $this->enrichment->list() + ['limit' => ListingRefresh::runLimit(getenv('ELI_ENRICH_RUN_LIMIT'))],
                'lookup-report' => $this->refresh->lookupReport(),
                'review' => $this->enrichment->review($this->id($request->getQueryParam('id'))),
                'refresh-list' => ['pending' => $this->refresh->pending()],
                'refresh-review' => $this->refresh->review($this->id($request->getQueryParam('id'))),
                default => throw new NotFound(),
            };
        } else {
            $input = (array) $request->getParsedBody();
            $data = match ($operation) {
                'stage' => $this->enrichment->stage($this->id($input['id'] ?? null), (array) ($input['candidate'] ?? [])),
                'approve', 'reject' => $this->enrichment->decide($this->id($input['id'] ?? null), $operation === 'approve',
                    array_values(array_filter((array) ($input['fields'] ?? []), 'is_string'))),
                'lookup-start' => $this->refresh->startLookup(array_map($this->id(...), (array) ($input['ids'] ?? []))),
                'lookup-log' => $this->refresh->manualLog($this->id($input['job'] ?? null), (array) ($input['outcomes'] ?? [])),
                default => throw new NotFound(),
            };
        }
        $response = ResponseComposer::json($data);
        $response->setHeader('Cache-Control', 'no-store');
        return $response;
    }

    private function connection(): array
    {
        $id = trim((string) getenv('ELI_ENRICH_EXTENSION_ID'));
        $store = preg_match('/^[a-p]{32}$/D', $id) === 1;
        return ['allowed' => true, 'extensionId' => $store ? $id : self::BUNDLED_EXTENSION_ID,
            'installUrl' => $store ? "https://chromewebstore.google.com/detail/$id" : null];
    }

    private function id(mixed $id): string
    {
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id)) throw new BadRequest('Invalid record ID.');
        return $id;
    }
}
