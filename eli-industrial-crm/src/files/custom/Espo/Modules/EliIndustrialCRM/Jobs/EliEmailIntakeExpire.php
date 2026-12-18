<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Jobs;

use Espo\Core\Job\JobDataLess;
use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeStore;

final class EliEmailIntakeExpire implements JobDataLess
{
    public function __construct(private EmailIntakeStore $store) {}

    public function run(): void
    {
        $this->store->expire(gmdate('Y-m-d H:i:s'));
    }
}
