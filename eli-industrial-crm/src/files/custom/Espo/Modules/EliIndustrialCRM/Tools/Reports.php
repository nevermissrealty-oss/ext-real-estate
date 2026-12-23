<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\ORM\Entity;

final class Reports
{
    public function __construct(
        private Records $records,
        private Matching $matching,
        private Matcher $matcher,
        private Acl $acl,
    ) {}

    public function run(string $name, string $id): array
    {
        return match ($name) {
            'property' => $this->property($id),
            'shortlist' => $this->shortlist($id),
            'landlord' => $this->landlord($id),
            'missing' => $this->missing(),
            'pipeline' => $this->deals(false),
            'commission' => $this->deals(true),
            default => throw new BadRequest('Unknown report.'),
        };
    }

    private function property(string $id): array
    {
        $splits = array_intersect_key(PropertyArea::PARTS, array_flip(PropertyArea::readableFields($this->acl)));
        $fields = [
            'name' => 'Property', 'addressStreet' => 'Street', 'addressCity' => 'Town',
            'addressState' => 'State', 'addressPostalCode' => 'ZIP', 'eliCounty' => 'County',
            'eliAvailableSf' => 'Available SF', 'eliBuildingSf' => 'Total Building SF', ...$splits, 'eliOffering' => 'Offering',
            'eliDivisibility' => 'Divisibility', 'eliDivisibleMin' => 'Minimum divisible SF', 'eliDivisibleMax' => 'Maximum divisible SF',
            'eliAskingRent' => 'Asking rent', 'eliRentBasis' => 'Rent basis', 'eliTaxCam' => 'Tax/CAM',
            'eliTaxCamBasis' => 'Tax/CAM basis', 'eliSaleTotal' => 'Sale total USD', 'eliSalePerSf' => 'Sale USD/SF',
        ];
        foreach (Matcher::SPECS as $field => [$label]) {
            $fields[$field] = $label;
        }
        $aclFields = array_map(static fn ($field) => str_starts_with($field, 'address') ? 'address' : $field, array_keys($fields));
        $this->records->requireFields('RealEstateProperty', $aclFields);
        $property = $this->records->read('RealEstateProperty', $id);
        $rows = [];
        foreach ($fields as $field => $label) {
            $value = self::value($property, $field);
            if (is_numeric($value)) {
                $value = match ($field) {
                    'eliAvailableSf', 'eliBuildingSf', 'officeSf', 'warehouseSf',
                    'eliDivisibleMin', 'eliDivisibleMax' => number_format((float) $value) . ' SF',
                    'eliAskingRent' => self::money($value, $property->get('eliRentBasis')),
                    'eliTaxCam' => self::money($value, $property->get('eliTaxCamBasis')),
                    'eliSaleTotal' => self::money($value, 'USD total'),
                    'eliSalePerSf' => self::money($value, 'USD/SF'),
                    default => isset(Matcher::SPECS[$field]) ?
                        number_format((float) $value, floor((float) $value) === (float) $value ? 0 : 2) . Matcher::SPECS[$field][1] : $value,
                };
            }
            if (!in_array(mb_strtolower(trim((string) $value)), ['', 'missing', 'not entered', 'none', '-', '—'], true) &&
                !str_contains((string) $value, 'basis not entered')) {
                $rows[] = [$label, $value];
            }
        }
        return ['title' => 'Client property spec sheet', 'columns' => ['Specification', 'Value'], 'rows' => $rows,
            'hasMissing' => false];
    }

    private function shortlist(string $id): array
    {
        $result = $this->matching->find($id);
        $rows = array_map(static fn ($match) => [
            $match['name'], implode(' ', $match['passed']), implode(' ', $match['warnings']),
        ], $result['matches']);
        return ['title' => 'Requirement shortlist', 'columns' => ['Property', 'Why it fits', 'Review notes'],
            'rows' => $rows, 'note' => implode(' ', $result['missingCriteria'])];
    }

    private function landlord(string $id): array
    {
        $listing = $this->records->read('EliListing', $id);
        $property = $this->records->read('RealEstateProperty', $listing->get('propertyId'));
        $this->records->requireFields('EliListing', ['name', 'status']);
        $this->records->requireFields('RealEstateProperty', ['name']);
        $this->records->requireFields('Meeting', ['name', 'status', 'dateStart', 'parent']);
        $rows = [['Listing', $listing->get('name'), $listing->get('status')], ['Property', $property->get('name'), '']];
        foreach ($this->records->visible('Meeting') as $meeting) {
            if ($meeting->get('eliShowing') && $meeting->get('parentType') === 'RealEstateProperty' &&
                $meeting->get('parentId') === $property->getId()) {
                $rows[] = ['Showing', $meeting->get('dateStart'), $meeting->get('status')];
            }
        }
        return ['title' => 'Landlord activity report', 'columns' => ['Activity', 'Reference', 'Status'], 'rows' => $rows];
    }

    private function missing(): array
    {
        $rows = [];
        $links = [];
        foreach (['RealEstateProperty' => 'Property', 'RealEstateRequest' => 'Requirement'] as $scope => $label) {
            if (!$this->acl->checkScope($scope, 'read') || !$this->acl->checkField($scope, 'name')) {
                continue;
            }
            foreach ($this->records->visible($scope) as $entity) {
                $values = (array) $entity->getValueMap();
                $missing = $scope === 'RealEstateProperty' ? Matcher::missingPropertyFields($values) :
                    $this->matcher->missingCriteriaFields($values);
                foreach ($missing as $field => $message) {
                    $aclField = str_starts_with($field, 'address') ? 'address' : $field;
                    if (!$this->acl->checkField($scope, $aclField)) {
                        continue;
                    }
                    $rows[] = [$label, $entity->get('name'), $message];
                    $links[] = $this->acl->checkEntityEdit($entity) && $this->acl->checkField($scope, $aclField, 'edit')
                        ? "#$scope/edit/" . $entity->getId() . "/field=$field" : "#$scope/view/" . $entity->getId();
                }
            }
        }
        return ['title' => 'Missing-data report', 'columns' => ['Type', 'Record', 'Review needed'], 'rows' => $rows, 'links' => $links];
    }

    private function deals(bool $commission): array
    {
        $fields = ['name' => 'Opportunity', 'eliPipeline' => 'Pipeline', 'eliStage' => 'Stage'];
        if ($commission) {
            $fields += ['eliCommissionAmount' => 'Amount', 'eliCommissionRate' => 'Rate', 'eliCommissionBasis' => 'Basis',
                'eliCommissionTerm' => 'Term', 'eliCommissionSide' => 'Side'];
        }
        $this->records->requireFields('Opportunity', array_keys($fields));
        $rows = [];
        $total = 0.0;
        $unknown = 0;
        foreach ($this->records->visible('Opportunity') as $deal) {
            if (!$deal->get('eliPipeline')) {
                continue;
            }
            $rows[] = array_map(static function ($field) use ($deal) {
                $value = self::value($deal, $field);
                return $field === 'eliCommissionAmount' && is_numeric($value) ? self::money($value, 'USD total') : $value;
            }, array_keys($fields));
            if ($commission) {
                $amount = $deal->get('eliCommissionAmount');
                $total += (float) $amount;
                $unknown += (int) ($amount === null);
            }
        }
        return ['title' => $commission ? 'Internal commission report' : 'Pipeline report', 'columns' => array_values($fields),
            'rows' => $rows, 'note' => $commission ? sprintf('Known amount total: %.2f USD. Not entered: %d.', $total, $unknown) : ''];
    }

    private static function money(int|float|string $value, ?string $basis): string
    {
        return '$' . number_format((float) $value, 2) . match ($basis) {
            'USD/SF/year' => '/SF/yr', 'USD/month' => '/mo', 'USD/year' => '/yr',
            'USD/SF' => '/SF', 'USD total' => '', default => ' (basis not entered)',
        };
    }

    private static function value(Entity $entity, string $field): mixed
    {
        $value = $entity->get($field);
        return $value === null || $value === '' ? 'Not entered' : $value;
    }
}
