<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM;

use Espo\Core\Binding\Binder;
use Espo\Core\Binding\BindingProcessor;
use Espo\Core\Mail\Sender\TransportPreparatorFactory;
use Espo\Modules\EliIndustrialCRM\Tools\DryRunTransportFactory;

final class Binding implements BindingProcessor
{
    public function process(Binder $binder): void
    {
        $binder->bindImplementation(TransportPreparatorFactory::class, DryRunTransportFactory::class);
    }
}
