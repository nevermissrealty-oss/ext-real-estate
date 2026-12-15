<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\GoogleSignIn;

use Espo\Core\Authentication\Oidc\UserProvider;
use Espo\Core\Authentication\Oidc\UserProvider\UserInfo;
use Espo\Core\Authentication\Oidc\UserProvider\UserRepository;
use Espo\Entities\User;

final class ExistingUser implements UserProvider
{
    public function __construct(private Policy $policy, private UserRepository $users) {}

    public function get(UserInfo $userInfo): ?User
    {
        $email = $userInfo->get('email');
        $audience = $userInfo->get('aud');
        $client = $this->policy->credential('ELI_GOOGLE_CLIENT_ID');
        $party = $userInfo->get('azp');
        if (!$this->policy->state()['available'] || $userInfo->get('email_verified') !== true ||
            !in_array($userInfo->get('iss'), ['https://accounts.google.com', 'accounts.google.com'], true) ||
            !$client || ($audience !== $client && $audience !== [$client]) || ($party !== null && $party !== $client) ||
            !is_int($userInfo->get('exp')) || !is_string($email)) return null;

        $account = $this->policy->accounts()[strtolower($email)] ?? null;
        if (!$account) return null;
        $user = $this->users->findByUsername($account['username']);

        if (!$user || !$user->isActive() || $user->isSuperAdmin() || $user->isSystem() ||
            !($account['admin'] ? $user->isEffectiveAdmin() : $user->isRegular())) return null;

        return $user;
    }
}
