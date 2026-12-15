<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\GoogleSignIn;

use Espo\Core\Authentication\ConfigDataProvider;
use Espo\Core\Authentication\Logins\Espo;
use Espo\Core\Authentication\Oidc\Login;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\SystemConfig;
use Espo\Core\Utils\Metadata;

final class AuthenticationConfig extends ConfigDataProvider
{
    public function __construct(Config $config, Metadata $metadata, SystemConfig $systemConfig, private Policy $policy)
    {
        parent::__construct($config, $metadata, $systemConfig);
    }

    public function getDefaultAuthenticationMethod(): string
    {
        if ($this->policy->state()['available']) return Login::NAME;
        $method = parent::getDefaultAuthenticationMethod();
        return $method === Login::NAME ? Espo::NAME : $method;
    }
}
