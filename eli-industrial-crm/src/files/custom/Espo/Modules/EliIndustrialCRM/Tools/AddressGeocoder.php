<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

interface AddressGeocoder
{
    /** @param array<string, array{street:string, city:string, state:string, zip:string}> $addresses */
    public function locate(array $addresses): array;
}
