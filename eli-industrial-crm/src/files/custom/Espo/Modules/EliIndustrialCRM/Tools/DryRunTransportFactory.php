<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\Sender\TransportPreparator;
use Espo\Core\Mail\Sender\TransportPreparatorFactory;
use Espo\Core\Mail\SmtpParams;

/**
 * Outbound mail stays dry-run by default. The only lift is scoped:
 * AccountAccess\Delivery (account-request verification email) sets
 * $systemMailAllowed for its single send, and only when the server env
 * ELI_SYSTEM_MAIL_ENABLED=1 (set by the one-time Brevo installer).
 * Approval Queue drafts and all other sends remain blocked.
 */
final class DryRunTransportFactory extends TransportPreparatorFactory
{
    public static bool $systemMailAllowed = false;

    public function create(SmtpParams $smtpParams): TransportPreparator
    {
        if (self::$systemMailAllowed && getenv('ELI_SYSTEM_MAIL_ENABLED') === '1') {
            return parent::create($smtpParams);
        }

        throw new SendingError('Outbound delivery is disabled in Eli Industrial CRM Phase 1.');
    }
}
