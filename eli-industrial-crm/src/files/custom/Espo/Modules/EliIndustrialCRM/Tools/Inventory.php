<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\Forbidden;

final class Inventory
{
    private const SCOPE = 'RealEstateProperty';

    private const FIELDS = [
        'name', 'addressStreet', 'addressCity', 'addressState', 'addressPostalCode', 'eliCounty',
        'status', 'eliOffering', 'eliAvailableSf', 'eliClearHeight', 'eliDocks', 'eliDriveIns',
        'eliAskingRent', 'eliRentBasis', 'eliLeaseTerms', 'eliSaleTotal', 'eliSaleBasis',
        'eliAvailableOn', 'eliLatitude', 'eliLongitude', 'eliGeocodeStatus', 'eliCallBroker', 'description',
    ];

    public function __construct(private Records $records, private Acl $acl, private PropertyLocation $location) {}

    public function list(): array
    {
        if (!$this->acl->checkScope(self::SCOPE, 'read')) {
            throw new Forbidden();
        }

        $fields = array_filter(self::FIELDS, fn ($field) =>
            $this->acl->checkField(self::SCOPE, str_starts_with($field, 'address') ? 'address' : $field));
        $canReadImages = $this->acl->checkField(self::SCOPE, 'images');
        $canReadSource = $this->acl->checkField(self::SCOPE, 'eliSource');
        $rows = [];
        foreach ($this->records->visible(self::SCOPE) as $property) {
            $row = ['id' => $property->getId()];
            foreach ($fields as $field) {
                $row[$field] = $property->get($field);
            }
            if ($canReadImages) {
                $row['photoId'] = $property->getLinkMultipleIdList('images')[0] ?? null;
                $row['fixturePhoto'] = $canReadSource && $property->get('eliSource') === 'FAKE fixture';
            }
            $rows[] = $row;
        }

        return ['properties' => $rows, 'canCreate' => $this->acl->checkScope(self::SCOPE, 'create'), 'canGeocode' => $this->location->canBackfill()];
    }
}
