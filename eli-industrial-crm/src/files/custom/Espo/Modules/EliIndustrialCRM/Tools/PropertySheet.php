<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\FileStorage\Manager as FileStorage;
use Espo\Core\Utils\Config;
use Espo\ORM\EntityManager;
use Throwable;

/**
 * Builds a client-facing sheet from the property the current user may read.
 * Images are limited to attachments linked to that property and readable by the user.
 */
final class PropertySheet
{
    public function __construct(
        private Records $records,
        private Acl $acl,
        private EntityManager $entities,
        private FileStorage $storage,
        private Config $config,
    ) {}

    public function data(string $id): array
    {
        $this->records->requireFields('RealEstateProperty', ['name']);
        $property = $this->records->read('RealEstateProperty', $id);
        $allowed = fn (string $field): bool => $this->acl->checkField(
            'RealEstateProperty', str_starts_with($field, 'address') ? 'address' : $field
        );
        $get = static fn (string $field) => $allowed($field) ? $property->get($field) : null;
        $present = static fn ($value): bool => $value !== null && $value !== '' && $value !== [] &&
            (!is_string($value) || !in_array(mb_strtolower(trim($value)), ['', 'missing', 'not entered', 'none', '-', '—'], true));
        $number = static fn ($value): string => number_format((float) $value, (float) $value == (int) $value ? 0 : 2);
        $address = implode(', ', array_filter([
            $get('addressStreet'), $get('addressCity'), $get('addressState'), $get('addressPostalCode'),
        ], $present));
        $fields = [
            'eliAvailableSf' => ['Available area', ' SF'],
            'eliBuildingSf' => ['Total Building SF', ' SF'],
            'officeSf' => ['Office SF', ' SF'],
            'warehouseSf' => ['Warehouse SF', ' SF'],
            'eliDivisibility' => ['Divisibility', ''],
            'eliDivisibleMin' => ['Minimum divisible', ' SF'],
            'eliDivisibleMax' => ['Maximum divisible', ' SF'],
            'eliClearHeight' => ['Clear height', ' ft'],
            'eliDocks' => ['Loading docks', ''],
            'eliDriveIns' => ['Drive-ins', ''],
            'eliSprinkler' => ['Sprinkler', ''],
            'eliPowerAmps' => ['Power', ' A'],
            'eliOfficePercent' => ['Office', '%'],
            'eliParking' => ['Parking spaces', ''],
            'eliTrailerParking' => ['Trailer parking spaces', ''],
            'eliYard' => ['Yard', ''],
            'eliRail' => ['Rail', ''],
            'eliOffering' => ['Offering', ''],
            'eliLeaseTerms' => ['Lease terms', ''],
            'eliAvailableOn' => ['Available on', ''],
        ];
        $specs = [];
        foreach ($fields as $field => [$label, $suffix]) {
            $value = $get($field);
            if (!$present($value)) continue;
            $specs[] = [$label, (is_numeric($value) ? $number($value) : (string) $value) . $suffix];
        }
        // A price without its recorded basis is deliberately omitted.
        foreach ([
            ['eliAskingRent', 'eliRentBasis', 'Asking rent'],
            ['eliTaxCam', 'eliTaxCamBasis', 'Tax / CAM'],
            ['eliSaleTotal', 'eliSaleBasis', 'Sale price'],
            ['eliSalePerSf', 'eliSaleBasis', 'Sale price'],
        ] as [$field, $basisField, $label]) {
            $value = $get($field);
            $basis = $get($basisField);
            $suffix = ['USD/SF/year' => '/SF/yr', 'USD/month' => '/mo', 'USD/year' => '/yr',
                'USD/SF' => '/SF', 'USD total' => ' total'][$basis ?? ''] ?? null;
            if (is_numeric($value) && $suffix !== null &&
                ($field !== 'eliSaleTotal' || $basis === 'USD total') &&
                ($field !== 'eliSalePerSf' || $basis === 'USD/SF')) {
                $specs[] = [$label, '$' . number_format((float) $value, 2) . $suffix];
            }
        }

        $photo = null;
        if ($allowed('images')) {
            foreach ($property->getLinkMultipleIdList('images') as $imageId) {
                $attachment = $this->entities->getEntityById('Attachment', $imageId);
                if (!$attachment || !$this->acl->checkEntityRead($attachment)) continue;
                $type = $attachment->get('type');
                $size = $attachment->get('size');
                if (!in_array($type, ['image/jpeg', 'image/png'], true) || !is_numeric($size) || $size <= 0 || $size > 5_000_000) continue;
                try {
                    $contents = $this->storage->getContents($attachment);
                    if (strlen($contents) > 5_000_000) continue;
                    $info = @getimagesizefromstring($contents);
                    if (!$info || ($info['mime'] ?? null) !== $type || $info[0] * $info[1] > 40_000_000) continue;
                    $photo = 'data:' . $type . ';base64,' . base64_encode($contents);
                    break;
                } catch (Throwable) {
                    // A missing attachment must not prevent downloading the rest of the sheet.
                }
            }
        }
        $lat = $get('eliLatitude');
        $lon = $get('eliLongitude');
        $coordinates = PropertyLocation::valid($lat, $lon) ? [(float) $lat, (float) $lon] : null;
        $broker = ['name' => 'Eli Harari', 'phone' => null, 'email' => null];
        $userId = $this->config->get('eliApproverId');
        $user = $userId ? $this->entities->getEntityById('User', $userId) : null;
        if ($user && $this->acl->checkEntityRead($user)) {
            foreach (['phoneNumber' => 'phone', 'emailAddress' => 'email'] as $field => $key) {
                if ($this->acl->checkField('User', $field)) $broker[$key] = $user->get($field);
            }
        }
        return [
            'name' => (string) $property->get('name'), 'address' => $address,
            'specs' => $specs, 'photo' => $photo, 'coordinates' => $coordinates, 'broker' => $broker,
        ];
    }
}
