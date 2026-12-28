<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\Forbidden;
use Espo\ORM\EntityManager;

final class Inventory
{
    private const SCOPE = 'RealEstateProperty';

    private const FIELDS = [
        'name', 'addressStreet', 'addressCity', 'addressState', 'addressPostalCode', 'eliCounty',
        'status', 'eliOffering', 'eliAvailableSf', 'eliClearHeight', 'eliDocks', 'eliInteriorDocks', 'eliDriveIns',
        'eliBuildingSf', 'officeSf', 'warehouseSf',
        'eliAskingRent', 'eliRentBasis', 'eliLeaseTerms', 'eliSaleTotal', 'eliSaleBasis',
        'eliAvailableOn', 'eliLatitude', 'eliLongitude', 'eliGeocodeStatus', 'eliCallBroker', 'description',
    ];

    public function __construct(
        private Records $records,
        private Acl $acl,
        private PropertyLocation $location,
        private EntityManager $entities,
    ) {}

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
        $attributes = $canReadImages && $canReadSource ? [...$fields, 'eliSource'] : $fields;
        foreach ($this->records->visible(self::SCOPE, $attributes) as $property) {
            $row = ['id' => $property->getId()];
            foreach ($fields as $field) {
                $value = $property->get($field);
                if ($value !== null) $row[$field] = $value;
            }
            if ($canReadImages) {
                $row['fixturePhoto'] = $canReadSource && $property->get('eliSource') === 'FAKE fixture';
            }
            $rows[] = $row;
        }

        if ($canReadImages) {
            $photos = $this->firstPhotos(array_column($rows, 'id'));
            foreach ($rows as &$row) {
                if (isset($photos[$row['id']])) $row['photoId'] = $photos[$row['id']];
            }
            unset($row);
        }

        return ['properties' => $rows, 'canCreate' => $this->acl->checkScope(self::SCOPE, 'create'), 'canGeocode' => $this->location->canBackfill()];
    }

    private function firstPhotos(array $propertyIds): array
    {
        $photos = [];
        foreach (array_chunk($propertyIds, 500) as $ids) {
            // Match Espo's attachment-multiple relation and ordering, limited to visible properties.
            $attachments = $this->entities->getRDBRepository('Attachment')
                ->select(['id', 'parentId', 'createdAt', 'name'])
                ->where(['parentType' => self::SCOPE, 'parentId' => $ids])
                ->where(['OR' => [['field' => null], ['field' => 'images']]])
                ->order('createdAt')->order('name')->find();
            foreach ($attachments as $attachment) {
                $photos[$attachment->get('parentId')] ??= $attachment->getId();
            }
        }
        return $photos;
    }
}
