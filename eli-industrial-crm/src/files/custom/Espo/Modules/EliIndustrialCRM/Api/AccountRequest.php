<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Api;

use Espo\Core\Acl;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\ApplicationState;
use Espo\Core\Exceptions\Forbidden;
use Espo\Modules\EliIndustrialCRM\AccountAccess\Gate;
use Espo\Modules\EliIndustrialCRM\AccountAccess\Requests;

final class AccountRequest implements Action
{
    public function __construct(private Requests $requests, private Gate $gate, private Acl $acl,
        private ApplicationState $application) {}

    public function process(#[\SensitiveParameter] Request $request): Response
    {
        if ($this->application->isPortal()) throw new Forbidden();
        $path = $request->getUri()->getPath();
        $method = strtoupper($request->getMethod());
        $ip = (string) $request->getServerParam('REMOTE_ADDR');

        if (str_ends_with($path, '/EliAccountReview')) {
            if (!$this->acl->checkAdmin()) throw new Forbidden();
            if ($method === 'GET') return $this->respond($this->requests->queue());
            $this->requests->decide((array) $request->getParsedBody());
            return $this->respond(['updated' => true]);
        }

        if ($method === 'GET') return $this->respond(['available' => $this->requests->available()]);
        if (!$this->requests->available() || $ip === '') throw new Forbidden('Access requests are unavailable.');
        if (str_ends_with($path, '/challenge')) return $this->respond($this->gate->issue($ip));

        $input = (array) $request->getParsedBody();
        if (str_ends_with($path, '/verify')) {
            $this->gate->limitVerification($ip);
            $this->requests->verify($input['token'] ?? null);
            return $this->respond(['verified' => true]);
        }

        $this->gate->consume($ip, $input['challenge'] ?? null, $input['answer'] ?? null);
        $this->requests->submit($input);

        return $this->respond(['accepted' => true]);
    }

    private function respond(array $data): Response
    {
        $response = ResponseComposer::json($data);
        $response->setHeader('Cache-Control', 'no-store');
        return $response;
    }
}
