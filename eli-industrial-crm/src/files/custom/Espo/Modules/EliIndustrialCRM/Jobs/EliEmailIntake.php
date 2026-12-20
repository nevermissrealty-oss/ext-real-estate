<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Jobs;

use Espo\Core\Job\JobDataLess;
use Espo\Core\Utils\Config;
use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeFetch;
use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeParse;
use Espo\ORM\EntityManager;

final class EliEmailIntake implements JobDataLess
{
    public function __construct(private Config $config, private EntityManager $entities,
        private EmailIntakeFetch $fetch, private EmailIntakeParse $parse) {}

    public function run(): void
    {
        if (getenv('ELI_EMAIL_INTAKE_ENABLED') !== '1' || getenv('ELI_PRIVATE_FIXTURE') === '1' ||
            preg_match('/^eli_fixture(?:_|$)/i', (string) $this->config->get('database.dbname')) ||
            parse_url((string) $this->config->get('siteUrl'), PHP_URL_SCHEME) !== 'https') return;
        $user = $this->entities->getEntityById('User', (string) $this->config->get('eliApproverId'));
        if (!$user || !$user->isActive() || (!$user->isRegular() && !$user->isAdmin())) return;

        $pdo = $this->entities->getPDO();
        $lock = "CONCAT('eli-intake:', DATABASE())";
        if ((int) $pdo->query("SELECT GET_LOCK($lock, 0)")->fetchColumn() !== 1) return;
        try {
            $now = gmdate('Y-m-d H:i:s');
            if ($this->fetch->poll($user, $now) !== null) $this->parse->run($user, $now);
        } finally {
            $pdo->query("SELECT RELEASE_LOCK($lock)");
        }
    }
}
