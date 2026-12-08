<?php

class BeforeInstall
{
    public function run($container): void
    {
        if (!class_exists(\Espo\Modules\RealEstate\Entities\RealEstateProperty::class)) {
            throw new \RuntimeException('Install the pinned Real Estate extension first.');
        }

        if (getenv('ELI_PRIVATE_FIXTURE') !== '1') {
            throw new \RuntimeException('Eli Industrial CRM requires a private, outbound-blocked fixture.');
        }
    }
}
