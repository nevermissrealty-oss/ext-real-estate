<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Jobs;

use Espo\Core\Job\Job;
use Espo\Core\Job\Job\Data;
use Espo\Modules\EliIndustrialCRM\AccountAccess\Requests;

final class DeliverAccountVerification implements Job
{
    public function __construct(private Requests $requests) {}

    public function run(Data $data): void
    {
        $id = $data->get('id');
        if (is_string($id)) $this->requests->deliver($id);
    }
}
