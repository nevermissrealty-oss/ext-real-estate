<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Modules\EliIndustrialCRM\Tools\SpreadsheetImport as Importer;

final class SpreadsheetImport implements Action
{
    public function __construct(private Importer $importer) {}

    public function process(Request $request): Response
    {
        if (strtoupper($request->getMethod()) === 'GET') {
            return ResponseComposer::json($this->importer->history($request->getQueryParam('offset')));
        }
        $input = (array) $request->getParsedBody();
        $result = match ($request->getRouteParam('operation')) {
            'preview' => $this->importer->preview($input),
            'apply' => $this->importer->apply($input),
            'undo' => $this->importer->undo($input),
            default => throw new BadRequest('Choose an import action.'),
        };
        return ResponseComposer::json($result);
    }
}
