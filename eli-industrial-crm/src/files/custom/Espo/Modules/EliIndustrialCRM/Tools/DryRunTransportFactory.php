<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\Sender\TransportPreparator;
use Espo\Core\Mail\Sender\TransportPreparatorFactory;
use Espo\Core\Mail\SmtpParams;

final class DryRunTransportFactory extends TransportPreparatorFactory
{
    public function create(SmtpParams $smtpParams): TransportPreparator
    {
        throw new SendingError('Outbound delivery is disabled in Eli Industrial CRM Phase 1.');
    }
}
