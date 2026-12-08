<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Classes\Select\EliListing\PrimaryFilters;

final class Lease extends PropertyOffering
{
    protected function offering(): string
    {
        return 'Lease';
    }
}
