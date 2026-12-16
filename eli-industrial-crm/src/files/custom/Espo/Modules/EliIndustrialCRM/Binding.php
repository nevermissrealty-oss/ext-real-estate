<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM;

use Espo\Core\Authentication\ConfigDataProvider as AuthConfig;
use Espo\Core\Authentication\Oidc\BackchannelLogout;
use Espo\Core\Authentication\Oidc\ConfigDataProvider;
use Espo\Core\Authentication\Oidc\KeysProvider;
use Espo\Core\Authentication\Oidc\Login;
use Espo\Core\Authentication\Oidc\UserProvider;
use Espo\Core\Utils\Log;
use Espo\Modules\EliIndustrialCRM\GoogleSignIn\AuthenticationConfig;
use Espo\Modules\EliIndustrialCRM\GoogleSignIn\ExistingUser;
use Espo\Modules\EliIndustrialCRM\GoogleSignIn\OidcConfig;
use Espo\Modules\EliIndustrialCRM\GoogleSignIn\OidcLog;
use Espo\Core\Binding\Binder;
use Espo\Core\Binding\BindingProcessor;
use Espo\Core\Mail\Sender\TransportPreparatorFactory;
use Espo\Modules\EliIndustrialCRM\Tools\DryRunTransportFactory;
use Espo\Modules\EliIndustrialCRM\Tools\PasswordRecovery;
use Espo\Tools\UserSecurity\Password\RecoveryService;
use Espo\Modules\EliIndustrialCRM\Tools\AssistProvider;
use Espo\Modules\EliIndustrialCRM\Tools\GeminiProvider;
use Espo\Modules\EliIndustrialCRM\Tools\AddressGeocoder;
use Espo\Modules\EliIndustrialCRM\Tools\CensusGeocoder;

final class Binding implements BindingProcessor
{
    public function process(Binder $binder): void
    {
        $binder->bindImplementation(AuthConfig::class, AuthenticationConfig::class);
        $binder->bindImplementation(ConfigDataProvider::class, OidcConfig::class);
        $binder->for(Login::class)->bindImplementation(UserProvider::class, ExistingUser::class);
        foreach ([Login::class, KeysProvider::class, BackchannelLogout::class] as $class) {
            $binder->for($class)->bindImplementation(Log::class, OidcLog::class);
        }
        $binder->bindImplementation(AssistProvider::class, GeminiProvider::class);
        $binder->bindImplementation(AddressGeocoder::class, CensusGeocoder::class);
        $binder->bindImplementation(TransportPreparatorFactory::class, DryRunTransportFactory::class);
        $binder->bindImplementation(RecoveryService::class, PasswordRecovery::class);
    }
}
