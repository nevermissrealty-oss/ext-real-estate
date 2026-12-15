<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\GoogleSignIn;

use Espo\Core\ApplicationState;
use Espo\Core\Authentication\Oidc\ConfigDataProvider;
use Espo\Core\ORM\EntityManagerProxy;
use Espo\Core\Utils\Config;

final class OidcConfig extends ConfigDataProvider
{
    public function __construct(Config $config, ApplicationState $application, EntityManagerProxy $entities,
        private Policy $policy)
    {
        parent::__construct($config, $application, $entities);
    }

    public function getClientId(): ?string
    {
        return $this->policy->state()['available'] ? $this->policy->credential('ELI_GOOGLE_CLIENT_ID') : null;
    }

    public function getClientSecret(): ?string
    {
        return $this->policy->state()['available'] ? $this->policy->credential('ELI_GOOGLE_CLIENT_SECRET') : null;
    }

    public function getAuthorizationEndpoint(): ?string
    {
        return $this->endpoint('/authorize', 'https://accounts.google.com/o/oauth2/v2/auth');
    }

    public function getTokenEndpoint(): ?string
    {
        return $this->endpoint('/token', 'https://oauth2.googleapis.com/token');
    }

    public function getJwksEndpoint(): ?string
    {
        return $this->endpoint('/jwks', 'https://www.googleapis.com/oauth2/v3/certs');
    }

    public function getUserInfoEndpoint(): ?string { return null; }
    public function getLogoutUrl(): ?string { return null; }
    public function getGroupClaim(): ?string { return null; }
    public function getUsernameClaim(): ?string { return null; }
    public function getAuthorizationMaxAge(): ?int { return null; }
    public function getAuthorizationPrompt(): string { return 'select_account'; }
    public function getScopes(): array { return ['email', 'profile']; }
    public function getJwtSignatureAlgorithmList(): array { return ['RS256']; }
    public function useAuthorizationPkce(): bool { return true; }
    public function fallback(): bool { return true; }
    public function allowRegularUserFallback(): bool { return false; }
    public function createUser(): bool { return false; }
    public function sync(): bool { return false; }
    public function syncTeams(): bool { return false; }

    private function endpoint(string $path, string $google): ?string
    {
        $state = $this->policy->state();
        if (!$state['available']) return null;
        return $state['fixture'] ? Policy::LOOPBACK_PROVIDER . $path : $google;
    }
}
