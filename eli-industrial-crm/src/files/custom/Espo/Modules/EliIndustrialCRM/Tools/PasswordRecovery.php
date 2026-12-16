<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\User;
use Espo\Tools\UserSecurity\Password\RecoveryService;

/**
 * Forgot-password email reset via Brevo system mail.
 * Lifts the Phase 1 dry-run transport only for the single recovery send,
 * same scoped pattern as AccountAccess\Delivery. All other outbound
 * (Approval Queue drafts, client mail) remains blocked.
 */
final class PasswordRecovery extends RecoveryService
{
    public function request(string $emailAddress, string $userName, ?string $url): bool
    {
        DryRunTransportFactory::$systemMailAllowed = true;
        try {
            return parent::request($emailAddress, $userName, $url);
        } finally {
            DryRunTransportFactory::$systemMailAllowed = false;
        }
    }

    public function createAndSendRequestForExistingUser(User $user, ?string $url = null): PasswordChangeRequest
    {
        DryRunTransportFactory::$systemMailAllowed = true;
        try {
            return parent::createAndSendRequestForExistingUser($user, $url);
        } finally {
            DryRunTransportFactory::$systemMailAllowed = false;
        }
    }
}
