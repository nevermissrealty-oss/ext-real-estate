<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Exceptions\BadRequest;

final class ImportMapping
{
    public const TYPES = [
        'companies' => 'Account', 'contacts' => 'Contact', 'leads' => 'Lead', 'properties' => 'RealEstateProperty',
        'requirements' => 'RealEstateRequest', 'listings' => 'EliListing',
        'opportunities' => 'Opportunity', 'tasks' => 'Task', 'notes' => 'EliNote',
    ];

    public const LINKS = [
        'companies' => [], 'contacts' => ['accountRef' => ['companies', 'accountId']], 'leads' => [],
        'properties' => ['accountRef' => ['companies', 'accountId']],
        'requirements' => ['contactRef' => ['contacts', 'contactId'], 'accountRef' => ['companies', 'eliCompanyId']],
        'listings' => ['propertyRef' => ['properties', 'propertyId'], 'contactRef' => ['contacts', 'partyId'],
            'accountRef' => ['companies', 'companyId']],
        'opportunities' => ['propertyRef' => ['properties', 'propertyId'], 'contactRef' => ['contacts', '@contact'],
            'accountRef' => ['companies', 'accountId'], 'requirementRef' => ['requirements', 'requestId'],
            'listingRef' => ['listings', 'eliListingId']],
        'tasks' => ['propertyRef' => ['properties', 'parentId']],
        'notes' => ['propertyRef' => ['properties', 'propertyId']],
    ];

    private const FIELDS = [
        'companies' => ['name' => 'Company Name|Account Name', 'website' => 'Website', 'phoneNumber' => 'Phone'],
        'contacts' => ['firstName' => 'First Name', 'lastName' => 'Last Name', 'emailAddress' => 'Email|Email Address', 'phoneNumber' => 'Phone|MobilePhone'],
        'leads' => ['firstName' => 'First Name', 'lastName' => 'Last Name', 'emailAddress' => 'Email|Email Address', 'phoneNumber' => 'Phone|MobilePhone'],
        'properties' => ['name' => 'Property Name', 'addressStreet' => 'Address|Street', 'addressCity' => 'Town|City',
            'addressState' => 'State', 'addressPostalCode' => 'ZIP|Postal Code', 'eliCounty' => 'County',
            'eliAvailableSf' => 'Available SF', 'eliBuildingSf' => 'Building SF|Total Building SF',
            'officeSf' => 'Office SF', 'warehouseSf' => 'Warehouse SF',
            'eliClearHeight' => 'Clear Height|Ceiling Height', 'eliDocks' => 'Docks|Loading Docks',
            'eliDriveIns' => 'Drive Ins', 'eliOffering' => 'Offering|Transaction Type', 'status' => 'Property Status|Availability|Status',
            'eliDivisibility' => 'Divisibility', 'eliDivisibleMin' => 'Divisible Min', 'eliDivisibleMax' => 'Divisible Max',
            'eliSaleQuote' => 'Sale Price|Asking Price', 'eliSaleTotal' => 'Sale Price Total',
            'eliSalePerSf' => 'Sale Price Per SF|Sale $/SF', 'eliSaleBasis' => 'Sale Price Basis',
            'eliAskingRent' => 'Asking Rent', 'eliRentBasis' => 'Rent Basis', 'eliSprinkler' => 'Sprinkler',
            'eliPowerAmps' => 'Power Amps', 'eliOfficePercent' => 'Office Percent', 'eliParking' => 'Parking',
            'eliTrailerParking' => 'Trailer Parking', 'eliYard' => 'Yard', 'eliRail' => 'Rail'],
        'requirements' => ['name' => 'Requirement Name', 'eliTransaction' => 'Transaction Type|Buy Or Lease',
            'eliMinSf' => 'Min SF|Minimum SF', 'eliMaxSf' => 'Max SF|Maximum SF', 'eliTowns' => 'Towns|Areas',
            'eliClearHeight' => 'Clear Height', 'eliDocks' => 'Docks', 'eliDriveIns' => 'Drive Ins',
            'eliBudgetNotes' => 'Budget Notes|Budget'],
        'listings' => ['name' => 'Listing Name', 'channel' => 'Channel'],
        'opportunities' => ['name' => 'Opportunity Name', 'amount' => 'Amount|Opportunity Value|Monetary Value',
            'closeDate' => 'Close Date', 'eliPipeline' => 'Pipeline|Pipeline Name', 'eliStage' => 'Stage Name|Stage|Pipeline Stage'],
        'tasks' => ['name' => 'Subject|Title|Task Name', 'description' => 'Description', 'dateEndDate' => 'Activity Date|Due Date'],
        'notes' => ['name' => 'Title|Subject', 'body' => 'Body|Note|Content|Text'],
    ];

    private const REFS = [
        'accountRef' => 'Account ID|Company ID', 'contactRef' => 'Contact ID|Primary Contact ID',
        'propertyRef' => 'Property ID|Parent ID', 'requirementRef' => 'Requirement ID', 'listingRef' => 'Listing ID',
    ];

    public function fields(string $kind, string $source): array
    {
        if (!isset(self::TYPES[$kind])) {
            throw new BadRequest('Unsupported export record type.');
        }
        if ($source === 'spreadsheet') {
            $refs = self::REFS;
            foreach ($refs as $field => $aliases) {
                $refs[$field] = str_replace(' ID', ' Name', $aliases);
            }
            return self::FIELDS[$kind] + array_intersect_key($refs, self::LINKS[$kind]);
        }
        $id = match ($kind) {
            'companies' => 'Account ID|Company ID', 'contacts' => 'Contact ID',
            'properties' => 'Property ID', 'requirements' => 'Requirement ID', 'listings' => 'Listing ID',
            'opportunities' => 'Opportunity ID', 'tasks' => 'Task ID', 'notes' => 'Note ID',
        };
        return ['externalId' => $source === 'salesforce' ? 'Id|Record ID|' . $id : 'ID|Record ID|' . $id]
            + self::FIELDS[$kind] + array_intersect_key(self::REFS, self::LINKS[$kind]);
    }

    public function suggest(string $kind, string $source, array $headers): array
    {
        $fields = $this->fields($kind, $source);
        $mapping = [];
        $used = [];
        foreach ($fields as $target => $aliases) {
            $names = array_map($this->normalize(...), explode('|', "$target|$aliases"));
            foreach ($headers as $header) {
                if (!isset($used[$header]) && in_array($this->normalize($header), $names, true)) {
                    $mapping[$target] = $header;
                    $used[$header] = true;
                    break;
                }
            }
        }
        return $mapping;
    }

    private function normalize(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(preg_replace('/__c$/i', '', $value)));
    }
}
