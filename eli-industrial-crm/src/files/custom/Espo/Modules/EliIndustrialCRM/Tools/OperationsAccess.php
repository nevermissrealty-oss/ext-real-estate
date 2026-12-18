<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\ORM\EntityManager;

final class OperationsAccess
{
    public function __construct(private User $user, private Config $config, private EntityManager $entities) {}

    public function allowed(): bool
    {
        if ($this->user->isAdmin()) return true;
        if (!$this->user->isRegular()) return false;
        if ($this->user->getId() === $this->config->get('eliApproverId')) return true;

        $role = $this->config->get('eliOperationsReviewerRoleId');
        return is_string($role) && $role !== '' &&
            (bool) $this->entities->getRDBRepository('User')->getRelation($this->user, 'roles')
                ->where(['id' => $role])->findOne();
    }

    public function requireAccess(): void
    {
        if (!$this->allowed()) throw new Forbidden('Reports and alerts require the configured workspace role.');
    }
}
