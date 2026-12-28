<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\NotFound;
use Espo\Modules\EliIndustrialCRM\Tools\RecordMail;

final class RecordMailAction implements Action
{
    public function __construct(private RecordMail $mail) {}

    public function process(Request $request): Response
    {
        $this->mail->access();
        $operation = $request->getRouteParam('operation');
        if (strtoupper($request->getMethod()) === 'GET') {
            $data = match ($operation) {
                'access' => ['allowed' => true],
                'page' => $this->mail->page($request->getQueryParam('scope'), $request->getQueryParam('id')),
                'attachment' => $this->mail->attachment($request->getQueryParam('id'), $request->getQueryParam('index')),
                default => throw new NotFound(),
            };
        } else {
            $input = (array) $request->getParsedBody();
            $data = match ($operation) {
                'stage' => $this->mail->stage($input),
                'simulate' => $this->mail->simulate($input),
                'connect-sender' => $this->mail->connectSender($input['provider'] ?? null),
                'send' => $this->mail->send($input),
                default => throw new NotFound(),
            };
        }
        $response = ResponseComposer::json($data);
        $response->setHeader('Cache-Control', 'no-store');
        return $response;
    }
}
