<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Entities\User;

final class MeetingAccess
{
    public const FIELD_TYPES = ['Canvass', 'Site Tour'];

    public function __construct(private User $user, private Config $config) {}

    public function allowed(): bool
    {
        $joseph = trim((string) (getenv('ELI_IMPORT_ADMIN_USERNAME') ?: getenv('ELI_GOOGLE_JOSEPH_USERNAME')));
        return ($this->user->isAdmin() && $joseph !== '' && $this->user->get('userName') === $joseph) ||
            ($this->user->isRegular() && $this->user->getId() && $this->user->getId() === $this->config->get('eliApproverId'));
    }

    public function requireApprover(): void
    {
        if (!$this->allowed()) throw new Forbidden('Only the configured approver or designated administrator can manage meeting properties and notes.');
    }
}
