<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\GoogleSignIn;

use Espo\Core\Api\Request;
use Espo\Core\Authentication\Login;
use Espo\Core\Authentication\Login\Data;
use Espo\Core\Authentication\Oidc\Login as NativeLogin;
use Espo\Core\Authentication\Result;
use Espo\Core\Authentication\Result\FailReason;
use Espo\Core\Session\Session;
use Espo\Core\Utils\Log;
use Throwable;

final class GoogleLogin implements Login
{
    public function __construct(private NativeLogin $native, private Policy $policy, private Session $session,
        private Log $log) {}

    public function login(#[\SensitiveParameter] Data $data, Request $request): Result
    {
        if ($data->getUsername() !== '**oidc') return $this->native->login($data, $request);

        if (!$this->policy->state()['available'] || !$this->session->get(NativeLogin::SESSION_KEY_CODE_VERIFIER) ||
            !$request->getHeader('X-Oidc-Authorization-Nonce')) {
            $this->log->warning('Google sign-in denied before exchange.');
            return Result::fail(FailReason::DENIED);
        }

        try {
            $result = $this->native->login($data, $request);
            if ($result->isFail()) $this->log->warning('Google sign-in denied.');
            return $result;
        } catch (Throwable) {
            $this->log->warning('Google sign-in exchange or validation failed.');
            return Result::fail(FailReason::DENIED);
        } finally {
            $this->session->clear(NativeLogin::SESSION_KEY_CODE_VERIFIER);
        }
    }
}
