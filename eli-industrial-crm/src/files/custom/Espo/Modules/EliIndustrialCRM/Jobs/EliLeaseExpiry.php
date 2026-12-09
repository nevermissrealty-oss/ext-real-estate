<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Jobs;

use Espo\Core\Job\JobDataLess;
use Espo\Modules\EliIndustrialCRM\Tools\LeaseExpiry;

final class EliLeaseExpiry implements JobDataLess
{
    public function __construct(private LeaseExpiry $expiry) {}

    public function run(): void
    {
        $this->expiry->run();
    }
}
