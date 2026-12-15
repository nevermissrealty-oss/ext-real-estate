<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\GoogleSignIn;

use Espo\Core\Utils\Log;
use Stringable;

/** Native OIDC transports may include provider responses in diagnostics. */
final class OidcLog extends Log
{
    public function __construct(private Log $target) {}

    public function warning(Stringable|string $message, array $context = []): void
    {
        $this->target->warning('Google OIDC warning.');
    }

    public function error(Stringable|string $message, array $context = []): void
    {
        $this->target->error('Google OIDC request or validation error.');
    }

    public function debug(Stringable|string $message, array $context = []): void {}
}
