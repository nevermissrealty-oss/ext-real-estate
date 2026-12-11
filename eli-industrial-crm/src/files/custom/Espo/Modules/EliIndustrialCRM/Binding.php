<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM;

use Espo\Core\Binding\Binder;
use Espo\Core\Binding\BindingProcessor;
use Espo\Core\Mail\Sender\TransportPreparatorFactory;
use Espo\Modules\EliIndustrialCRM\Tools\DryRunTransportFactory;
use Espo\Modules\EliIndustrialCRM\Tools\AssistProvider;
use Espo\Modules\EliIndustrialCRM\Tools\GeminiProvider;
use Espo\Modules\EliIndustrialCRM\Tools\AddressGeocoder;
use Espo\Modules\EliIndustrialCRM\Tools\CensusGeocoder;

final class Binding implements BindingProcessor
{
    public function process(Binder $binder): void
    {
        $binder->bindImplementation(AssistProvider::class, GeminiProvider::class);
        $binder->bindImplementation(AddressGeocoder::class, CensusGeocoder::class);
        $binder->bindImplementation(TransportPreparatorFactory::class, DryRunTransportFactory::class);
    }
}
