<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Api;

use Espo\Core\Acl;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\Forbidden;
use Espo\Modules\EliIndustrialCRM\GoogleSignIn\Policy;

final class GoogleSignInStatus implements Action
{
    public function __construct(private Policy $policy, private Acl $acl) {}

    public function process(Request $request): Response
    {
        $data = $this->policy->state();
        if ($request->getRouteParam('visibility') === 'admin') {
            if (!$this->acl->checkAdmin()) throw new Forbidden();
        } else {
            $data = ['available' => $data['available'], 'reason' => $data['reason']];
        }
        $response = ResponseComposer::json($data);
        $response->setHeader('Cache-Control', 'no-store');

        return $response;
    }
}
