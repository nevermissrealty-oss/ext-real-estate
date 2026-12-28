<?php

declare(strict_types=1);

use Espo\Modules\EliIndustrialCRM\Tools\DealStage;
use Espo\Modules\EliIndustrialCRM\Classes\Select\EliLease\PrimaryFilters\Current;
use Espo\Modules\EliIndustrialCRM\Classes\Select\EliListing\PrimaryFilters\Lease;
use Espo\Modules\EliIndustrialCRM\Classes\Select\EliListing\PrimaryFilters\Sale;
use Espo\Modules\EliIndustrialCRM\Classes\Select\Task\PrimaryFilters\MyDue;

require_once __DIR__ . '/src/files/custom/Espo/Modules/EliIndustrialCRM/Tools/DealStage.php';

$path = 'files/custom/Espo/Modules/EliIndustrialCRM/Resources';
$files = [];
$write = static function (string $name, array $data) use (&$files, $path): void {
    $files["$path/$name.json"] = $data;
};

$enum = static fn (string ...$options): array => ['type' => 'enum', 'options' => ['', ...$options], 'default' => null,
    'view' => 'eli-industrial-crm:views/fields/nullable-enum'];
$dealType = static fn (string ...$options): array => array_replace($enum(...[...$options, 'Unknown']),
    ['view' => 'eli-industrial-crm:views/fields/deal-type']);
$number = static fn (string $type = 'int'): array => ['type' => $type, 'min' => 0, 'notNull' => false,
    'view' => "eli-industrial-crm:views/fields/nullable-$type"];
$coordinate = ['layoutDetailDisabled' => true, 'layoutListDisabled' => true, 'layoutMassUpdateDisabled' => true,
    'layoutFiltersDisabled' => true, 'view' => 'eli-industrial-crm:views/fields/map-coordinate'];
$text = ['type' => 'text'];
$string = ['type' => 'varchar', 'maxLength' => 255];
$date = ['type' => 'date'];
$dateTime = ['type' => 'datetime'];
$link = static fn (string $entity): array => ['type' => 'link', 'entity' => $entity];
$yesNo = $enum('Yes', 'No');
$matchCount = ['type' => 'int', 'notStorable' => true, 'readOnly' => true, 'notSortable' => true, 'orderDisabled' => true,
    'view' => 'eli-industrial-crm:views/fields/match-count'];
$completeness = ['type' => 'varchar', 'notStorable' => true, 'readOnly' => true, 'notSortable' => true, 'orderDisabled' => true,
    'view' => 'eli-industrial-crm:views/fields/contact-completeness'];
$specs = [
    'eliClearHeight' => $number('float'),
    'eliDocks' => $number(),
    'eliDriveIns' => $number(),
    'eliSprinkler' => $yesNo,
    'eliPowerAmps' => $number(),
    'eliOfficePercent' => $number('float') + ['max' => 100],
    'eliParking' => $number(),
    'eliTrailerParking' => $number(),
    'eliYard' => $yesNo,
    'eliRail' => $yesNo,
];
$existing = [
    'RealEstateProperty' => [
        'eliMatchCount' => $matchCount,
        'eliPriceDisplay' => ['type' => 'varchar', 'notStorable' => true, 'readOnly' => true,
            'notSortable' => true, 'view' => 'eli-industrial-crm:views/fields/property-list-summary'],
        'eliTownDisplay' => ['type' => 'varchar', 'notStorable' => true, 'readOnly' => true,
            'notSortable' => true, 'view' => 'eli-industrial-crm:views/fields/property-list-summary'],
        'eliCounty' => $string,
        'eliAvailability' => $enum('Available', 'Under offer', 'Unavailable', 'Verify'),
        'eliOffering' => $dealType('Sale', 'Lease', 'Both'),
        'eliAvailableSf' => $number(),
        'eliInteriorDocks' => $number(),
        'eliBuildingSf' => array_replace($number(), ['view' => 'eli-industrial-crm:views/fields/building-sf']),
        'officeSf' => $number() + ['max' => 2147483647],
        'warehouseSf' => $number() + ['max' => 2147483647],
        'eliDivisibility' => $enum('Divisible', 'Whole', 'Verify'),
        'eliDivisibleMin' => $number(),
        'eliDivisibleMax' => $number(),
        ...$specs,
        'eliAvailableOn' => $date,
        'eliLatitude' => ['type' => 'float', 'min' => -90, 'max' => 90, 'notNull' => false, ...$coordinate],
        'eliLongitude' => ['type' => 'float', 'min' => -180, 'max' => 180, 'notNull' => false, ...$coordinate],
        'eliLeaseTerms' => $enum('NNN', 'Gross', 'Modified Gross'),
        'eliGeocodeStatus' => $string + ['readOnly' => true, 'view' => 'eli-industrial-crm:views/fields/geocode-status'],
        'eliGeocodeSource' => $string + ['readOnly' => true, 'view' => 'eli-industrial-crm:views/fields/geocode-source'],
        'eliGeocodedAt' => $dateTime + ['readOnly' => true],
        'eliCallBroker' => ['type' => 'bool', 'default' => false],
        'eliAskingRent' => $number('float'),
        'eliRentBasis' => $enum('USD/SF/year', 'USD/month', 'USD/year'),
        'eliTaxCam' => $number('float'),
        'eliTaxCamBasis' => $enum('USD/SF/year', 'USD/month', 'USD/year'),
        'eliSaleTotal' => $number('float'),
        'eliSalePerSf' => $number('float'),
        'eliSaleQuote' => $string,
        'eliSaleBasis' => $enum('USD total', 'USD/SF', 'Unverified'),
        'eliListingExpires' => $date,
        'eliSource' => $string,
        'eliLoopNetId' => $string,
        'eliLoopNetEvidence' => $text + ['readOnly' => true],
        'eliMissingData' => $text + ['readOnly' => true],
    ],
    'RealEstateRequest' => [
        'eliMatchCount' => $matchCount,
        'eliTransaction' => $dealType('Buy', 'Lease'),
        'eliCompany' => $link('Account') + ['createButton' => true],
        'eliMinSf' => $number(),
        'eliMaxSf' => $number(),
        'eliTowns' => $string + ['default' => 'All'],
        ...$specs,
        'eliPreferences' => ['type' => 'multiEnum', 'options' => array_keys($specs)],
        'eliBudget' => $number('float'),
        'eliBudgetBasis' => $enum('USD total', 'USD/SF', 'USD/SF/year', 'USD/month', 'USD/year'),
        'eliBudgetHard' => ['type' => 'bool', 'default' => false],
        'eliBudgetNotes' => $text,
        'eliTiming' => $date,
        'eliMissingCriteria' => $text + ['readOnly' => true],
    ],
    'Opportunity' => [
        'eliPipeline' => ['type' => 'enum', 'options' => ['', ...array_keys(DealStage::PIPELINES)], 'default' => DealStage::TENANT,
            'required' => true, 'inlineEditDisabled' => true],
        'eliStage' => ['type' => 'enum', 'options' => DealStage::opportunityStages(), 'default' => DealStage::NEW, 'view' => 'eli-industrial-crm:views/fields/pipeline-stage',
            'inlineEditDisabled' => true, 'audited' => true],
        'eliListing' => $link('EliListing'),
        'eliCommissionAmount' => $number('float'),
        'eliCommissionRate' => $number('float'),
        'eliCommissionBasis' => $string,
        'eliCommissionTerm' => $string,
        'eliCommissionSide' => $string,
        'eliNextStep' => $string + ['view' => 'eli-industrial-crm:views/fields/deal-next-step'],
    ],
    'Meeting' => [
        'eliShowing' => ['type' => 'bool', 'default' => false],
        'eliMeetingType' => ['type' => 'enum', 'options' => ['General', 'Canvass', 'Site Tour'], 'default' => 'General'],
        'eliProperties' => ['type' => 'linkMultiple', 'readOnly' => true],
        'eliFieldArea' => $string, 'eliFieldPartner' => $string,
        'eliOutcome' => $text,
        'eliRequirement' => $link('RealEstateRequest'),
        'eliOpportunity' => $link('Opportunity'),
    ],
    'Account' => [
        'eliRole' => $enum('Landlord', 'Tenant', 'Prospect', 'Broker'),
        'eliPropertyCount' => $matchCount,
        'eliPrimaryContactCount' => $matchCount,
        'eliContactCompleteness' => $completeness,
    ],
    'Contact' => ['eliRole' => $enum('Landlord', 'Tenant', 'Prospect', 'Broker'), 'eliContactCompleteness' => $completeness],
];
$custom = [
    'EliListing' => [
        'property' => $link('RealEstateProperty') + ['required' => true],
        'party' => $link('Contact'),
        'company' => $link('Account'),
        'startsOn' => $date,
        'endsOn' => $date,
        'status' => $enum('Draft', 'Active', 'Expired', 'Closed') + ['required' => true],
        'channel' => $string,
    ],
    'EliLease' => [
        'property' => $link('RealEstateProperty') + ['required' => true],
        'name' => $string + ['required' => false, 'readOnly' => true],
        'tenantLegalName' => $string + ['required' => true],
        'tenantContactName' => $string,
        'tenantContactEmail' => $string,
        'endsOn' => $date,
        'tenant' => $link('Account'),
        'opportunity' => $link('Opportunity'),
        'leasedSf' => $number(),
        'startsOn' => $date,
        'assignedUser' => $link('User') + ['required' => false],
        'teams' => ['type' => 'linkMultiple', 'required' => false],
    ],
    'EliQuickActivity' => [
        'loggedOn' => $date + ['required' => true],
        'contact' => $link('Contact'),
        'client' => $link('Contact'),
        'property' => $link('RealEstateProperty') + ['view' => 'eli-industrial-crm:views/fields/log-property'],
        'communicationType' => $enum('Showing', 'Email', 'Call', 'Text', 'Note', 'Field Canvass', 'Site Tour', 'Meeting Note'),
        'eliMeeting' => $link('Meeting'), 'eliMeetingPhotos' => ['type' => 'attachmentMultiple', 'readOnly' => true],
        'interestStatus' => $enum('Interested', 'Not Interested', 'Under Consideration'),
        'opportunity' => $link('Opportunity'),
        'requirement' => $link('RealEstateRequest'),
        'eliLoggedAt' => ['type' => 'int', 'utility' => true, 'readOnly' => true, 'layoutDetailDisabled' => true],
        'company' => $link('Account'),
        'followUpOn' => $date,
        'originalWording' => $text + ['readOnly' => true],
        'quickLogEffects' => $text + ['utility' => true, 'readOnly' => true, 'layoutDetailDisabled' => true, 'layoutListDisabled' => true],
        'notes' => $text,
        'submissionKey' => $string + ['readOnly' => true, 'layoutDetailDisabled' => true, 'layoutListDisabled' => true],
    ],
    'EliNote' => [
        'contact' => $link('Contact'),
        'property' => $link('RealEstateProperty'),
        'opportunity' => $link('Opportunity'),
        'body' => $text + ['required' => true],
        'name' => $string,
        'assignedUser' => $link('User'),
        'teams' => ['type' => 'linkMultiple'],
    ],
];
$internal = [
    'EliMeetingNote' => [
        'submissionKey' => $string, 'meeting' => $link('Meeting'), 'property' => $link('RealEstateProperty'),
        'activity' => $link('EliQuickActivity'), 'task' => $link('Task'), 'photoIds' => ['type' => 'array'],
        'outcome' => $string, 'newProperty' => ['type' => 'bool'], 'occupancy' => $string, 'condition' => $string,
        'signPhone' => $string, 'notedAt' => $dateTime, 'body' => $text, 'revision' => $number(),
    ],
    'EliAlertAcknowledgement' => ['ackKey' => $string, 'recordId' => $string, 'actor' => $link('User'),
        'actorName' => $string, 'acknowledgedAt' => $dateTime],
    'EliAccessRequest' => [
        'emailAddress' => $string, 'requestedUsername' => $string, 'companyRole' => $string,
        'requestNote' => $text, 'pendingPasswordHash' => $string, 'verificationDigest' => $string,
        'status' => $string, 'requestedAt' => ['type' => 'int'], 'verifiedAt' => ['type' => 'int'],
        'reviewedAt' => ['type' => 'int'], 'expiresAt' => ['type' => 'int'],
        'approvedUserId' => $string, 'reviewedById' => $string, 'chosenRoleId' => $string, 'chosenTeamId' => $string,
    ],
    'EliAccessAttempt' => [
        'ipHash' => $string, 'operation' => $string, 'registeredAt' => ['type' => 'int'], 'expiresAt' => ['type' => 'int'],
    ],
    'EliInquiry' => [
        'submissionKey' => $string, 'payloadHash' => $string, 'listing' => $link('EliListing'),
        'property' => $link('RealEstateProperty'), 'contact' => $link('Contact'),
        'requirement' => $link('RealEstateRequest'),
        'recipient' => $string, 'message' => $text,
    ],
    'EliWorkflowRun' => ['inquiry' => $link('EliInquiry'), 'flow' => $string],
    'EliConnectorFixture' => ['connectionKey' => $string, 'active' => ['type' => 'bool']],
    'EliIntakeMessage' => [
        'sourceKey' => $string, 'inboxKey' => $string, 'messageId' => $text, 'sender' => $string, 'subject' => $string,
        'body' => $text + ['dbType' => 'mediumtext'], 'attachments' => ['type' => 'jsonArray'],
        'fetchedAt' => $dateTime, 'parsedAt' => $dateTime, 'parseAttemptAt' => $dateTime,
        'parseSkipReason' => $string,
    ],
    'EliIntakeCheckpoint' => [
        'pollKey' => $string, 'cursor' => $text, 'windowSince' => $string, 'windowStartedAt' => $dateTime,
    ],
    'EliLoopNetProposal' => [
        'property' => $link('RealEstateProperty'), 'status' => $string, 'payload' => $text + ['dbType' => 'mediumtext'],
        'stagedBy' => $link('User'), 'stagedAt' => $dateTime, 'decidedBy' => $link('User'), 'decidedAt' => $dateTime,
        'applied' => ['type' => 'jsonArray'],
        'refreshDueAt' => $dateTime, 'refreshPending' => ['type' => 'bool', 'default' => false],
        'refreshData' => $text + ['dbType' => 'mediumtext'],
    ],
    'EliListingRefreshDevice' => [
        'deviceKey' => $string, 'tokenDigest' => $string, 'owner' => $link('User'), 'expiresAt' => $dateTime,
    ],
    'EliListingLookup' => [
        'property' => $link('RealEstateProperty'), 'checkedBy' => $link('User'), 'checkedAt' => $dateTime, 'outcomes' => $text + ['dbType' => 'longtext'],
    ],
    'EliIntakeAllowlist' => [
        'stateKey' => $string, 'senders' => ['type' => 'jsonArray'],
        'auditLog' => $text + ['dbType' => 'mediumtext'],
    ],
    'EliIntakeItem' => [
        'itemKey' => $string, 'source' => $link('EliIntakeMessage'), 'sourceMessageId' => $text, 'sender' => $string,
        'fields' => ['type' => 'jsonObject'], 'confidence' => $string, 'ambiguities' => ['type' => 'jsonArray'],
        'matchedProperty' => $link('RealEstateProperty'), 'dedupeState' => $string,
        'status' => ['type' => 'enum', 'options' => ['Pending', 'Expired', 'Rejected', 'Approved'], 'default' => 'Pending'],
        'expiresAt' => $dateTime, 'revision' => $number(), 'decidedAt' => $dateTime, 'decisionBy' => $link('User'),
        'approvedProperty' => $link('RealEstateProperty'), 'approvedContact' => $link('Contact'),
        'approvedRequirement' => $link('RealEstateRequest'), 'propertyTask' => $link('Task'), 'shortlistTask' => $link('Task'),
    ],
    'EliApprovalDraft' => [
        'connectorAction' => $string, 'connectorRequester' => $link('User'),
        'connectorRecordType' => $string, 'connectorRecordId' => $string,
        'connectorReference' => $text, 'connectorMailKey' => $string,
        'connectorMailAt' => $dateTime,
        'run' => $link('EliWorkflowRun'), 'inquiry' => $link('EliInquiry'),
        'requirement' => $link('RealEstateRequest'),
        'lease' => $link('EliLease'),
        'shortlistPropertyIds' => ['type' => 'array'],
        'recipient' => $string, 'subject' => $string, 'body' => $text, 'status' => $string,
        'revision' => $number(), 'decisionBy' => $link('User'), 'decidedAt' => $dateTime,
    ],
    'EliRecordMailBlob' => [
        'draft' => $link('EliApprovalDraft'), 'fileKey' => $string, 'content' => $text + ['dbType' => 'mediumtext'],
    ],
    'EliDraftRevision' => [
        'draft' => $link('EliApprovalDraft'), 'runKey' => $string, 'revision' => $number(),
        'subject' => $string, 'body' => $text, 'event' => $string, 'actor' => $link('User'), 'eventAt' => $dateTime,
    ],
    'EliConversion' => [
        'conversionKey' => $string, 'property' => $link('RealEstateProperty'),
        'requirement' => $link('RealEstateRequest'), 'opportunity' => $link('Opportunity'),
    ],
    'EliFixture' => ['recordType' => $string, 'recordId' => $string, 'fixtureKey' => $string,
        'importBatchId' => $string],
    'EliLeaseImportBatch' => ['changes' => $text, 'importedAt' => $dateTime],
    'EliImportBatch' => ['recordCount' => $number(), 'sourceLabel' => $string, 'importedAt' => $dateTime],
    'EliSpreadsheetBatch' => [
        'recordKind' => $string, 'sheetName' => $string, 'fileDigest' => $string, 'confirmationKey' => $string,
        'importedAt' => $dateTime, 'undoneAt' => $dateTime, 'undoneBy' => $string,
        'resultJson' => $text + ['dbType' => 'mediumtext'],
    ],
    'EliSpreadsheetEntry' => [
        'batchKey' => $string, 'recordScope' => $string, 'recordKey' => $string, 'lineNumber' => $number(),
        'beforeImage' => $text + ['dbType' => 'mediumtext'], 'postDigest' => $string,
    ],
    'EliImportLink' => ['sourceKey' => $string, 'targetId' => $string, 'targetType' => $string],
    'EliAssistUsage' => ['provider' => $string, 'model' => $string, 'startedAt' => $dateTime,
        'inputTokens' => $number(), 'outputTokens' => $number(), 'latencyMs' => $number(),
        'estimatedCost' => $number('float'), 'outcome' => $string],
    'EliAssistShortlist' => ['requirement' => $link('RealEstateRequest'), 'propertyIds' => ['type' => 'array']],
    'EliAssistantAction' => ['actionKey' => $string, 'targetId' => $string, 'targetType' => $string,
        'targets' => ['type' => 'array']],
];
$unique = [
    'EliMeetingNote' => 'submissionKey',
    'EliAlertAcknowledgement' => 'ackKey',
    'EliConnectorFixture' => 'connectionKey',
    'EliIntakeMessage' => 'sourceKey', 'EliIntakeItem' => 'itemKey', 'EliIntakeCheckpoint' => 'pollKey',
    'EliIntakeAllowlist' => 'stateKey', 'EliListingRefreshDevice' => 'deviceKey',
    'EliInquiry' => 'submissionKey', 'EliWorkflowRun' => 'inquiryId', 'EliApprovalDraft' => 'runId',
    'EliRecordMailBlob' => 'fileKey', 'EliDraftRevision' => 'runKey', 'EliConversion' => 'conversionKey', 'EliFixture' => 'fixtureKey',
    'EliImportLink' => 'sourceKey', 'EliSpreadsheetBatch' => 'confirmationKey',
    'EliAssistantAction' => 'actionKey', 'EliQuickActivity' => 'submissionKey',
];

foreach ($existing + $custom + $internal as $scope => $fields) {
    $isPublicRecord = isset($custom[$scope]);
    $isInternal = isset($internal[$scope]);
    $labels = [];
    $links = [];

    if ($isPublicRecord || $isInternal) {
        $fields += [
            'name' => ['type' => 'varchar', 'required' => true],
            'assignedUser' => $link('User') + ['required' => true],
            'teams' => ['type' => 'linkMultiple', 'required' => true],
        ];
        $links['teams'] = ['type' => 'hasMany', 'entity' => 'Team', 'relationName' => 'entityTeam', 'layoutRelationshipsDisabled' => true];
    }
    foreach ($fields as $name => $field) {
        $labels[$name] = preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', ucfirst(preg_replace('/^eli/', '', $name)));
        if ($field['type'] === 'link') {
            $links[$name] = ['type' => 'belongsTo', 'entity' => $field['entity']];
        }
    }
    if ($scope === 'Opportunity') {
        $links['eliShowings'] = ['type' => 'hasMany', 'entity' => 'Meeting', 'foreign' => 'eliOpportunity'];
        $labels['eliShowings'] = 'Showings';
    }
    if ($scope === 'RealEstateRequest') {
        $fields['contact'] = ['createButton' => true, 'view' => 'eli-industrial-crm:views/fields/requirement-contact'];
        $links['eliCompany']['foreign'] = 'eliRequirements';
        $links['eliShowings'] = ['type' => 'hasMany', 'entity' => 'Meeting', 'foreign' => 'eliRequirement'];
        $labels['eliShowings'] = 'Showings';
    }
    if ($scope === 'Account') {
        $links['eliRequirements'] = ['type' => 'hasMany', 'entity' => 'RealEstateRequest', 'foreign' => 'eliCompany'];
    }
    if ($scope === 'Meeting') {
        $links['eliOpportunity']['foreign'] = 'eliShowings';
        $links['eliRequirement']['foreign'] = 'eliShowings';
        $links['eliProperties'] = ['type' => 'hasMany', 'entity' => 'RealEstateProperty',
            'relationName' => 'eliMeetingProperty', 'foreign' => 'eliMeetings'];
    }
    if ($scope === 'RealEstateProperty') {
        $links['eliMeetings'] = ['type' => 'hasMany', 'entity' => 'Meeting',
            'relationName' => 'eliMeetingProperty', 'foreign' => 'eliProperties'];
        $links['eliListings'] = ['type' => 'hasMany', 'entity' => 'EliListing', 'foreign' => 'property'];
        $links['eliLeases'] = ['type' => 'hasMany', 'entity' => 'EliLease', 'foreign' => 'property'];
        $labels = ['eliPriceDisplay' => 'Price / basis', 'eliTownDisplay' => 'Town',
            'eliAvailableSf' => 'Available SF', 'eliClearHeight' => 'Clear height', 'eliDriveIns' => 'Drive-ins'] + $labels;
    }
    if (in_array($scope, ['Contact', 'RealEstateProperty', 'Opportunity', 'RealEstateRequest'], true)) {
        $links['eliQuickActivities'] = ['type' => 'hasMany', 'entity' => 'EliQuickActivity',
            'foreign' => match ($scope) {'Contact' => 'contact', 'Opportunity' => 'opportunity', 'RealEstateRequest' => 'requirement', default => 'property'}];
    }
    if (in_array($scope, ['Contact', 'RealEstateProperty', 'Opportunity'], true)) {
        $links['eliWorkingNotes'] = ['type' => 'hasMany', 'entity' => 'EliNote',
            'foreign' => match ($scope) {'Contact' => 'contact', 'Opportunity' => 'opportunity', default => 'property'}];
    }
    if ($scope === 'EliNote') {
        $links['contact']['foreign'] = $links['property']['foreign'] = $links['opportunity']['foreign'] = 'eliWorkingNotes';
    }
    if ($scope === 'EliQuickActivity') {
        $links['requirement']['foreign'] = $links['opportunity']['foreign'] = $links['contact']['foreign'] = $links['property']['foreign'] = 'eliQuickActivities';
    }
    if ($scope === 'EliListing' || $scope === 'EliLease') {
        $links['property']['foreign'] = $scope === 'EliListing' ? 'eliListings' : 'eliLeases';
    }
    $definition = ['fields' => $fields];
    if ($links) {
        $definition['links'] = $links;
    }
    if (isset($unique[$scope])) {
        $definition['indexes']['eliUnique'] = ['columns' => [$unique[$scope]], 'unique' => true];
    }
    if ($scope === 'EliMeetingNote') {
        $definition['indexes']['eliMeetingNote'] = ['columns' => ['meetingId', 'propertyId', 'deleted']];
    }
    if ($scope === 'RealEstateProperty' || $scope === 'RealEstateRequest') {
        $definition['fields']['type'] = ['default' => $scope === 'RealEstateProperty' ? 'Warehouse' : null];
        $definition['fields'][$scope === 'RealEstateProperty' ? 'requestType' : 'propertyType'] = ['default' => null];
    }
    if ($scope === 'EliApprovalDraft') {
        $definition['indexes']['eliLeaseUnique'] = ['columns' => ['leaseId'], 'unique' => true];
        $definition['indexes']['eliRecordMailKey'] = ['columns' => ['connectorMailKey'], 'unique' => true];
    }
    if ($scope === 'RealEstateProperty') {
        $definition['fields']['eliIntakeListingId'] = $string + [
            'readOnly' => true, 'layoutDetailDisabled' => true, 'layoutListDisabled' => true,
            'layoutMassUpdateDisabled' => true, 'layoutFiltersDisabled' => true,
        ];
        $definition['indexes']['eliIntakeListing'] = ['columns' => ['eliIntakeListingId']];
    }
    if ($scope === 'EliIntakeItem') {
        $definition['indexes']['eliIntakeExpiry'] = ['columns' => ['status', 'expiresAt']];
        $definition['indexes']['eliIntakeApprovedProperty'] = ['columns' => ['approvedPropertyId', 'status']];
        $definition['indexes']['eliIntakeSenderDecision'] = ['columns' => ['sender', 'status', 'deleted']];
    }
    if ($scope === 'EliIntakeMessage') {
        $definition['indexes']['eliIntakeParse'] = ['columns' => ['inboxKey', 'parsedAt', 'fetchedAt']];
    }
    if ($scope === 'EliLoopNetProposal') {
        $definition['indexes']['eliLoopNetPending'] = ['columns' => ['status', 'propertyId', 'deleted']];
        $definition['indexes']['eliListingRefreshDue'] = ['columns' => ['refreshPending', 'refreshDueAt', 'deleted']];
    }
    if ($scope === 'Task') {
        $definition['fields']['parent'] = ['entityList' => ['__APPEND__', 'RealEstateProperty', 'RealEstateRequest']];
    }
    if ($scope === 'EliLease') {
        $definition['collection'] = ['orderBy' => 'endsOn', 'order' => 'asc'];
    }
    $write("metadata/entityDefs/$scope", $definition);
    $translation = ['fields' => $labels];
    if (isset($links['eliWorkingNotes'])) $translation['links']['eliWorkingNotes'] = 'Working notes';
    if ($isPublicRecord) {
        $recordLabel = ['EliListing' => 'Listing', 'EliLease' => 'Lease', 'EliNote' => 'Working Note', 'EliQuickActivity' => 'Logged Activity'][$scope];
        $translation['labels'] = ["Create $scope" => "Create $recordLabel"];
    }
    if ($scope === 'EliListing') {
        $translation['presetFilters'] = ['sale' => 'Sale', 'lease' => 'Lease'];
    }
    if ($scope === 'EliLease') {
        $translation['labels']['Create EliLease'] = 'Record lease';
        $translation['fields']['tenant'] = 'Current tenant';
        $translation['fields']['tenantLegalName'] = 'Tenant name';
        $translation['fields']['endsOn'] = 'Lease expiration';
        $translation['fields']['startsOn'] = 'Lease start';
        $translation['presetFilters'] = ['current' => 'Current leases'];
    }
    if ($scope === 'RealEstateRequest') {
        $translation['labels']['Create RealEstateRequest'] = 'Create Requirement';
        $translation['options']['eliPreferences'] = array_intersect_key($labels, $specs);
    }
    if ($scope === 'Account') {
        $translation['labels']['Create Account'] = 'Create Company';
        $translation['fields']['billingAddressCity'] = 'Town';
        $translation['fields']['eliPrimaryContactCount'] = 'Contacts';
        $translation['links']['eliRequirements'] = 'Requirements';
        $translation['tabs']['Account'] = 'Company';
    }
    if (in_array($scope, ['Contact', 'RealEstateProperty', 'Opportunity', 'Meeting'], true)) {
        $translation['fields']['account'] = 'Company';
        $translation['links']['account'] = 'Company';
    }
    if ($scope === 'Opportunity') {
        $translation['links']['eliShowings'] = 'Showings';
        $translation['options']['eliStage'] = DealStage::LABELS;
    }
    if ($scope === 'RealEstateRequest') {
        $translation['fields']['eliBudgetHard'] = 'Stay within budget';
        $translation['fields']['eliMissingCriteria'] = 'What’s missing';
    }
    if ($scope === 'RealEstateProperty') {
        $translation['fields']['eliBuildingSf'] = 'Total Building SF';
        $translation['fields']['officeSf'] = 'Office SF';
        $translation['fields']['warehouseSf'] = 'Warehouse SF';
        $translation['fields']['eliSalePerSf'] = 'Sale per SF';
        $translation['fields']['eliOffering'] = 'Deal Type';
        $translation['fields']['eliAvailableOn'] = 'Availability date';
        $translation['fields']['eliLeaseTerms'] = 'Lease terms';
        $translation['fields']['eliGeocodeStatus'] = 'Map location status';
        $translation['fields']['eliGeocodeSource'] = 'Coordinate source';
        $translation['fields']['eliGeocodedAt'] = 'Coordinates recorded';
        $translation['fields']['eliCallBroker'] = 'Call Broker for price';
        $translation['presetFilters'] = ['forSale' => 'For Sale', 'forLease' => 'For Lease', 'leased' => 'Lease Expiration'];
        $translation['links']['eliListings'] = 'Listings';
        $translation['links']['eliLeases'] = 'Leases';
    }
    if (in_array($scope, ['Contact', 'RealEstateProperty', 'Opportunity', 'RealEstateRequest'], true)) {
        $translation['links']['eliQuickActivities'] = 'Quick-log activity';
    }
    if ($scope === 'EliQuickActivity') {
        $translation['fields']['loggedOn'] = 'Date';
        $translation['fields']['client'] = 'Client';
    }
    $write("i18n/en_US/$scope", $translation);
    if ($isPublicRecord || $isInternal) {
        $write("metadata/scopes/$scope", $isPublicRecord ? [
            'entity' => true, 'object' => true, 'acl' => true, 'module' => 'EliIndustrialCRM',
            'type' => 'Base', 'layouts' => true, 'tab' => $scope !== 'EliQuickActivity',
        ] : ['entity' => true, 'module' => 'EliIndustrialCRM']);
    }
    if (!$isInternal) {
        $names = array_values(array_diff(array_keys($fields), ['submissionKey', 'eliLatitude', 'eliLongitude']));
        if (!$isPublicRecord) {
            $base = match ($scope) {
                'RealEstateProperty' => ['name', 'address', 'type', 'status', 'images', 'account', 'contacts', 'assignedUser', 'teams'],
                'RealEstateRequest' => ['name', 'contact', 'status', 'assignedUser', 'teams'],
                'Opportunity' => ['name', 'account', 'contacts', 'closeDate', 'amount', 'property', 'request', 'assignedUser', 'teams'],
                'Meeting' => ['name', 'dateStart', 'dateEnd', 'status', 'parent', 'contacts', 'assignedUser', 'teams'],
                'Account' => ['name', 'phoneNumber', 'emailAddress', 'billingAddress', 'website', 'description', 'assignedUser', 'teams'],
                'Contact' => ['name', 'account', 'title', 'phoneNumber', 'emailAddress', 'address', 'description', 'assignedUser', 'teams'],
            };
            $names = array_merge($base, $names);
        }
        $groups = match ($scope) {
            'RealEstateProperty' => [
                'Overview' => ['name', 'address', 'type', 'eliOffering', 'status', 'eliMatchCount'],
                'People' => ['account', 'contacts'],
                'Industrial specifications' => ['eliAvailableSf', 'eliBuildingSf', 'officeSf', 'warehouseSf', 'eliDivisibility', 'eliDivisibleMin',
                    'eliDivisibleMax', ...array_keys($specs), 'eliInteriorDocks', 'eliLoopNetEvidence'],
                'Pricing and terms' => ['eliAskingRent', 'eliRentBasis', 'eliSaleTotal', 'eliSalePerSf', 'eliSaleQuote',
                    'eliSaleBasis', 'eliTaxCam', 'eliTaxCamBasis', 'eliListingExpires', 'eliAvailableOn', 'eliLeaseTerms', 'eliCallBroker'],
                'Geocoding' => ['eliGeocodeStatus', 'eliGeocodeSource', 'eliGeocodedAt'],
            ],
            'RealEstateRequest' => [
                'Overview' => ['eliCompany', 'contact', 'name', 'eliTransaction', 'propertyType', 'status', 'eliMatchCount'],
                'Matching criteria' => ['eliTowns', 'eliMinSf', 'eliMaxSf', ...array_keys($specs),
                    'eliPreferences', 'eliBudget', 'eliBudgetBasis', 'eliBudgetHard', 'eliBudgetNotes', 'eliTiming'],
            ],
            'Opportunity' => ['Pipeline' => ['eliPipeline', 'eliStage']],
            default => [],
        };
        $excluded = ['eliPriceDisplay', 'eliTownDisplay', 'eliAvailability', 'eliStagePipeline'];
        // Assignment fields are already shown in the standard sidebar.
        if (in_array($scope, ['RealEstateProperty', 'Opportunity'], true)) {
            $excluded = [...$excluded, 'assignedUser', 'teams'];
        }
        $remaining = array_diff($names, $excluded, ...array_values($groups));
        if ($remaining) {
            $groups[$groups ? 'Record information' : 'Overview'] = array_values($remaining);
        }
        $panels = [];
        foreach ($groups as $label => $groupFields) {
            $cells = array_map(static fn (string $name): array => ['name' => $name], $groupFields);
            $panels[] = ['label' => $label, 'rows' => array_chunk($cells, 2)];
        }
        $write("layouts/$scope/detail", $panels);
        if ($scope === 'Opportunity') {
            $panels[] = ['label' => 'Assignment', 'rows' => [[['name' => 'assignedUser']]]];
        }
        if (in_array($scope, ['RealEstateProperty', 'RealEstateRequest', 'Opportunity', 'EliLease'], true)) {
            $write("layouts/$scope/detailSmall", $panels);
        }
        if ($scope === 'EliNote') {
            $write('layouts/EliNote/detailSmall', [['label' => 'Overview', 'rows' => [
                [['name' => 'body']],
                [['name' => 'opportunity'], ['name' => 'property']],
                [['name' => 'contact'], ['name' => 'name']],
            ]]]);
        }
        if ($isPublicRecord) {
            $write("metadata/clientDefs/$scope", ['controller' => 'controllers/record']);
            $write("layouts/$scope/list", [['name' => 'name', 'link' => true], ['name' => 'property'], ['name' => 'assignedUser']]);
        }
    }
}

foreach ([
    'RealEstateProperty' => ['name', 'eliAvailableSf', 'eliBuildingSf', 'officeSf', 'warehouseSf', 'eliClearHeight', 'eliDocks', 'eliDriveIns', 'eliOffering',
        'eliPriceDisplay', 'eliTownDisplay', 'status', 'eliMatchCount'],
    'RealEstateRequest' => ['name', 'eliTransaction', 'eliMinSf', 'eliMaxSf', 'eliTowns', 'status', 'eliMatchCount'],
    'Opportunity' => ['name', 'eliPipeline', 'eliStage', 'amount', 'eliCommissionAmount', 'closeDate', 'eliNextStep', 'property', 'request'],
    'Account' => ['name', 'eliRole', 'phoneNumber', 'emailAddress', 'billingAddressCity'],
    'Contact' => ['name', 'account', 'phoneNumber', 'emailAddress', 'eliRole'],
    'EliLease' => ['name', 'property', 'tenantLegalName', 'tenantContactName', 'endsOn'],
] as $scope => $fields) {
    $list = array_map(static fn ($field) =>
        $field === 'name' ? ['name' => 'name', 'link' => true, 'width' => 24] : ['name' => $field], $fields);
    $write("layouts/$scope/list", $list);
    if (in_array($scope, ['Account', 'Contact', 'RealEstateRequest'], true)) {
        $write("layouts/$scope/listSmall", $list);
    }
}
$layoutLocation = [];
$write('layouts/RealEstateProperty/filters', [
    ...json_decode(file_get_contents(dirname(__DIR__) . '/src/files/custom/Espo/Modules/RealEstate/Resources/layouts/RealEstateProperty/filters.json'),
        true, flags: JSON_THROW_ON_ERROR),
    'eliBuildingSf', 'officeSf', 'warehouseSf',
]);
$layoutLocation['RealEstateProperty']['filters'] = ['module' => 'EliIndustrialCRM'];
foreach (['RealEstateProperty', 'RealEstateRequest', 'Opportunity', 'Meeting', 'Account', 'Contact'] as $scope) {
    foreach (['detail', 'detailSmall', 'list', 'listSmall'] as $layout) {
        if (isset($files["$path/layouts/$scope/$layout.json"])) {
            $layoutLocation[$scope][$layout] = ['module' => 'EliIndustrialCRM'];
        }
    }
}
$write('layouts/Opportunity/kanban', [
    ['name' => 'name', 'link' => true],
    ['name' => 'amount'],
    ['name' => 'eliCommissionAmount'],
    ['name' => 'closeDate'],
    ['name' => 'eliNextStep'],
    ['name' => 'property', 'link' => true],
]);
$write('layouts/Opportunity/relationships', ['documents', 'eliShowings', 'eliQuickActivities', 'eliWorkingNotes']);
$write('layouts/RealEstateRequest/relationships', ['eliQuickActivities', 'opportunities']);
$layoutLocation['RealEstateRequest']['relationships'] = ['module' => 'EliIndustrialCRM'];
foreach (['RealEstateRequest', 'RealEstateProperty'] as $streamScope) {
    $write('metadata/scopes/' . $streamScope, ['stream' => true]);
}
$write('layouts/RealEstateProperty/relationships', ['eliQuickActivities', 'eliWorkingNotes', 'eliListings', 'eliLeases', 'opportunities', 'documents']);
$layoutLocation['Opportunity']['kanban'] = ['module' => 'EliIndustrialCRM'];
$layoutLocation['Opportunity']['relationships'] = ['module' => 'EliIndustrialCRM'];
$layoutLocation['RealEstateProperty']['relationships'] = ['module' => 'EliIndustrialCRM'];
$write('layouts/Contact/relationships', ['eliQuickActivities', 'eliWorkingNotes', 'opportunities', 'requestsPrimary', 'targetLists']);
$write('layouts/Account/relationships', ['contacts', 'opportunities', 'eliRequirements', 'cases', 'documents', 'targetLists']);
$layoutLocation['Account']['relationships'] = ['module' => 'EliIndustrialCRM'];
$write('layouts/Account/bottomPanelsDetail', [
    '_tabBreak_0' => ['index' => 0, 'tabBreak' => true, 'tabLabel' => '$Account'],
    'contacts' => ['index' => 1],
    'opportunities' => ['index' => 2],
    'eliRequirements' => ['index' => 3],
    'documents' => ['index' => 4],
    '_tabBreak_1' => ['index' => 5, 'tabBreak' => true, 'tabLabel' => '$Stream'],
    'stream' => ['index' => 6, 'sticked' => false],
    '_tabBreak_2' => ['index' => 7, 'tabBreak' => true, 'tabLabel' => '$Support'],
    'cases' => ['index' => 8],
]);
$layoutLocation['Account']['bottomPanelsDetail'] = ['module' => 'EliIndustrialCRM'];
$quickList = [
    ['name' => 'name', 'link' => true], ['name' => 'loggedOn'], ['name' => 'contact'],
    ['name' => 'property'], ['name' => 'interestStatus'],
];
$write('layouts/EliQuickActivity/detail', [
    ['label' => 'Activity', 'rows' => [
        [['name' => 'loggedOn'], ['name' => 'communicationType']],
        [['name' => 'contact'], ['name' => 'company']],
        [['name' => 'client']],
        [['name' => 'property'], ['name' => 'opportunity']],
        [['name' => 'interestStatus'], ['name' => 'followUpOn']],
        [['name' => 'eliMeeting'], ['name' => 'eliMeetingPhotos']],
        [['name' => 'requirement']],
        [['name' => 'originalWording', 'fullWidth' => true]],
        [['name' => 'notes', 'fullWidth' => true]],
    ]],
]);
$write('layouts/EliQuickActivity/list', $quickList);
$write('layouts/EliQuickActivity/listSmall', $quickList);
$layoutLocation['Contact']['relationships'] = ['module' => 'EliIndustrialCRM'];
$write('layouts/Lead/detail', [
    ['label' => 'Overview', 'rows' => [
        [['name' => 'name'], ['name' => 'accountName']],
        [['name' => 'emailAddress'], ['name' => 'phoneNumber']],
        [['name' => 'title'], ['name' => 'website']],
        [['name' => 'address'], false],
    ]],
    ['label' => 'Details', 'rows' => [
        [['name' => 'eliStage'], ['name' => 'status']],
        [['name' => 'source'], ['name' => 'industry']],
        [['name' => 'opportunityAmount'], ['name' => 'campaign']],
        [['name' => 'description', 'fullWidth' => true]],
    ]],
]);
$write('layouts/Lead/list', [
    ['name' => 'name', 'link' => true], ['name' => 'eliStage', 'width' => 17], ['name' => 'status', 'width' => 15],
    ['name' => 'emailAddress', 'notSortable' => true, 'width' => 20],
    ['name' => 'phoneNumber', 'notSortable' => true, 'width' => 20, 'hidden' => true],
    ['name' => 'source', 'notSortable' => true, 'width' => 15, 'hidden' => true],
    ['name' => 'assignedUser', 'width' => 18], ['name' => 'createdAt', 'width' => 13],
]);
$write('layouts/Lead/filters', ['eliStage', 'assignedUser', 'teams', 'createdAt', 'createdBy', 'modifiedAt',
    'streamUpdatedAt', 'address', 'accountName', 'campaign', 'emailAddress', 'phoneNumber', 'status', 'source',
    'opportunityAmountConverted', 'industry', 'targetLists', 'createdAccount']);
foreach (['detail', 'list', 'filters'] as $layout) {
    $layoutLocation['Lead'][$layout] = ['module' => 'EliIndustrialCRM'];
}
$write('layouts/Meeting/filters', ['eliMeetingType', 'assignedUser', 'teams', 'createdAt', 'createdBy', 'modifiedAt',
    'account', 'dateStart', 'status', 'parent', 'users', 'contacts', 'leads']);
$write('layouts/Meeting/list', [
    ['name' => 'name', 'link' => true], ['name' => 'eliMeetingType', 'width' => 13], ['name' => 'parent', 'width' => 20],
    ['name' => 'status', 'width' => 13], ['name' => 'dateStart', 'width' => 15], ['name' => 'assignedUser', 'width' => 15],
]);
foreach (['list', 'filters'] as $layout) {
    $layoutLocation['Meeting'][$layout] = ['module' => 'EliIndustrialCRM'];
}
$layoutLocation['EliNote']['detailSmall'] = ['module' => 'EliIndustrialCRM'];
$write('metadata/app/layouts', $layoutLocation);
$quickPanel = ['create' => false, 'select' => false,
    'rowActionsView' => 'views/record/row-actions/empty'];
$activityPanels = static function (bool $nativeReferences): array {
    $panels = [];
    foreach (['activities' => 'Activities', 'history' => 'History', 'tasks' => 'Tasks'] as $name => $label) {
        $panel = ['name' => $name, 'label' => $label];
        if ($nativeReferences) {
            $panel['reference'] = $name;
        } elseif ($name !== 'tasks') {
            $panel['aclScope'] = 'Activities';
        }
        $panel['view'] = $name === 'tasks' ? 'eli-industrial-crm:views/panels/refresh-tasks'
            : 'eli-industrial-crm:views/panels/quick-log-' . $name;
        $panels[] = $panel;
    }
    return $panels;
};
$write('metadata/selectDefs/Contact', [
    'textFilterUseContainsAttributeList' => ['__APPEND__', 'phoneNumber'],
    'textFilterClassName' => 'Espo\\Modules\\EliIndustrialCRM\\Classes\\Select\\Contact\\TextFilter',
]);
foreach (['Account', 'Contact', 'Lead'] as $phoneScope) {
    $key = "$path/metadata/entityDefs/$phoneScope.json";
    $write("metadata/entityDefs/$phoneScope", array_replace_recursive($files[$key] ?? [], [
        'fields' => ['phoneNumber' => ['view' => 'eli-industrial-crm:views/fields/phone']],
    ]));
}
$write('metadata/entityDefs/Lead', array_replace_recursive($files["$path/metadata/entityDefs/Lead.json"], [
    'fields' => ['eliStage' => ['type' => 'enum', 'options' => DealStage::STAGES, 'default' => DealStage::NEW,
        'view' => 'eli-industrial-crm:views/fields/pipeline-stage', 'inlineEditDisabled' => true]],
]));
$taskDef = $files["$path/metadata/entityDefs/Task.json"] ?? [];
$taskDef['fields']['parent']['entityList'] = ['__APPEND__', 'RealEstateProperty'];
$taskDef['fields']['eliFieldMeeting'] = $link('Meeting');
$taskDef['links']['eliFieldMeeting'] = ['type' => 'belongsTo', 'entity' => 'Meeting'];
$taskDef['indexes']['eliFieldMeetingProperty'] = ['columns' => ['eliFieldMeetingId', 'parentId', 'deleted']];
$write('metadata/entityDefs/Task', $taskDef);
$write('i18n/en_US/Lead', ['fields' => ['eliStage' => 'Lead stage'], 'options' => ['eliStage' => DealStage::LABELS]]);
$write('metadata/scopes/Contact', ['duplicateCheckFieldList' => ['__APPEND__', 'phoneNumber']]);
$relatedCreate = 'eli-industrial-crm:handlers/create-context';
$write('metadata/clientDefs/Contact', ['recordViews' => ['detail' => 'eli-industrial-crm:views/contact-detail'],
    'streamPanelView' => 'eli-industrial-crm:views/linked-note-stream',
    'relationshipPanels' => ['eliQuickActivities' => $quickPanel,
    'eliWorkingNotes' => ['layout' => [['name' => 'name', 'link' => true], ['name' => 'body']]],
    'opportunities' => ['link' => 'opportunities', 'createHandler' => $relatedCreate],
    'requestsPrimary' => ['link' => 'requestsPrimary', 'createHandler' => $relatedCreate, 'select' => false]],
    'sidePanels' => ['detail' => $activityPanels(true)]]);
$contactLabels = $files["$path/i18n/en_US/Contact.json"];
$contactLabels['links']['requestsPrimary'] = 'Requirements';
$write('i18n/en_US/Contact', $contactLabels);
$write('metadata/clientDefs/Account', [
    'recordViews' => ['detail' => 'eli-industrial-crm:views/company-detail'],
    'relationshipPanels' => [
    'opportunities' => ['createHandler' => $relatedCreate],
    'eliRequirements' => ['link' => 'eliRequirements', 'select' => false, 'createHandler' => $relatedCreate],
]]);
$write('metadata/clientDefs/Home', ['controller' => 'eli-industrial-crm:controllers/opening']);
$write('metadata/scopes/EliQuickLog', ['tab' => true, 'module' => 'EliIndustrialCRM']);
$write('metadata/clientDefs/EliQuickLog', ['controller' => 'eli-industrial-crm:controllers/opening', 'iconClass' => 'fas fa-pen']);

$write('metadata/scopes/Opportunity', ['statusField' => 'eliStage', 'kanbanStatusIgnoreList' => []]);
$opportunity = $files["$path/metadata/entityDefs/Opportunity.json"];
$opportunity['fields']['name']['required'] = true;
$opportunity['fields']['amount'] = ['view' => 'eli-industrial-crm:views/fields/opportunity-amount', 'required' => false];
$opportunity['fields']['stage'] = [
    'options' => array_map([DealStage::class, 'stock'], DealStage::opportunityStages()),
    'default' => DealStage::NEW,
    'layoutFiltersDisabled' => true,
    'probabilityMap' => [DealStage::UNQUALIFIED => 0, DealStage::NEW => 10, DealStage::QUALIFIED => 20,
        DealStage::MATCHING => 20, DealStage::SUBMITTED => 50, DealStage::TOUR_COMPLETED => 50,
        DealStage::LISTING_AGREEMENT => 80, 'Closed Won' => 100, 'Closed Lost' => 0],
];
$write('metadata/entityDefs/Opportunity', $opportunity);
$files["$path/i18n/en_US/Opportunity.json"]['options']['stage']['Closed Lost'] = DealStage::LOST;
$files["$path/i18n/en_US/Opportunity.json"]['options']['stage'] += DealStage::LABELS;
$write('metadata/clientDefs/Opportunity', [
    'controller' => 'eli-industrial-crm:controllers/opportunity-pipelines',
    'progressBar' => false,
    'recordViews' => ['detail' => 'eli-industrial-crm:views/opportunity-detail'],
    'sidePanels' => ['detail' => array_replace_recursive($activityPanels(true), [
        0 => ['view' => 'eli-industrial-crm:views/panels/opportunity-quick-log-activities'],
        1 => ['view' => 'eli-industrial-crm:views/panels/opportunity-history'],
    ])],
    'eliPipelines' => DealStage::PIPELINES,
    'eliStageTransitions' => DealStage::opportunityTransitions(),
    'eliClosedStages' => DealStage::CLOSED,
    'relationshipPanels' => ['eliQuickActivities' => $quickPanel,
        'eliWorkingNotes' => ['layout' => [['name' => 'name', 'link' => true], ['name' => 'body']],
            'createAttributeMap' => ['propertyId' => 'propertyId', 'propertyName' => 'propertyName']],
        'eliShowings' => ['create' => false, 'select' => false,
        'rowActionsView' => 'views/record/row-actions/empty']],
]);
$write('metadata/dashlets/EliToday', [
    'view' => 'eli-industrial-crm:views/today',
    'options' => ['defaults' => ['title' => 'Today queue']],
    'accessDataList' => [['inPortalDisabled' => true]],
]);
$write('metadata/app/defaultDashboardLayouts', [
    'Standard' => [['name' => 'Today', 'layout' => [
        ['id' => 'eli-today', 'name' => 'EliToday', 'x' => 0, 'y' => 0, 'width' => 4, 'height' => 6],
    ]]],
]);

$write('metadata/scopes/EliConnectors', ['module' => 'EliIndustrialCRM']);
$write('metadata/clientDefs/EliConnectors', ['controller' => 'eli-industrial-crm:controllers/connectors']);
$write('i18n/en_US/EliConnectors', ['labels' => ['Connectors' => 'Connectors']]);
$write('metadata/scopes/EliSpreadsheetImport', ['module' => 'EliIndustrialCRM']);
$write('metadata/clientDefs/EliSpreadsheetImport', ['controller' => 'eli-industrial-crm:controllers/spreadsheet-import']);
$write('i18n/en_US/EliSpreadsheetImport', ['labels' => ['Import spreadsheet' => 'Import spreadsheet']]);
$write('metadata/app/clientNavbar', ['items' => ['globalSearch' => [
    'view' => 'eli-industrial-crm:views/global-search',
]], 'menuItems' => ['eliConnectors' => [
    'order' => 2, 'groupIndex' => 1, 'link' => '#EliConnectors',
    'labelTranslation' => 'EliConnectors.labels.Connectors', 'iconClass' => 'fas fa-plug',
    'accessDataList' => [['inPortalDisabled' => true]],
], 'eliAccountRequests' => [
    'order' => 3, 'groupIndex' => 1, 'link' => '#EliAccountRequests',
    'labelTranslation' => 'EliAccountRequests.labels.Account requests', 'iconClass' => 'fas fa-user-check',
    'accessDataList' => [['isAdminOnly' => true, 'inPortalDisabled' => true]],
], 'eliSpreadsheetImport' => [
    'order' => 4, 'groupIndex' => 1, 'link' => '#EliSpreadsheetImport',
    'labelTranslation' => 'EliSpreadsheetImport.labels.Import spreadsheet', 'iconClass' => 'fas fa-file-import',
    'accessDataList' => [['inPortalDisabled' => true]],
]]]);
$write('metadata/scopes/EliAccountRequests', ['module' => 'EliIndustrialCRM']);
$write('metadata/clientDefs/EliAccountRequests', ['controller' => 'eli-industrial-crm:controllers/account-requests']);
$write('i18n/en_US/EliAccountRequests', ['labels' => ['Account requests' => 'Account requests']]);
$write('metadata/scopes/EliWorkspace', ['tab' => true, 'module' => 'EliIndustrialCRM']);
$write('metadata/scopes/EliAssistant', ['tab' => true, 'module' => 'EliIndustrialCRM']);
$write('metadata/scopes/EliAssistActionPage', ['module' => 'EliIndustrialCRM']);
$write('metadata/clientDefs/App', [
    'navbarView' => 'eli-industrial-crm:views/navbar',
    'loginView' => 'eli-industrial-crm:views/account-login',
]);
$write('metadata/authenticationMethods/Oidc', [
    'implementationClassName' => 'Espo\\Modules\\EliIndustrialCRM\\GoogleSignIn\\GoogleLogin',
    'login' => ['fallback' => true],
]);
$write('metadata/clientDefs/EliAssistActionPage', [
    'controller' => 'eli-industrial-crm:controllers/workspace',
    'iconClass' => 'fas fa-magic',
]);
$write('metadata/app/jsLibs', ['eli-leaflet' => [
    'path' => 'client/custom/modules/eli-industrial-crm/res/leaflet/leaflet.js',
    'exportsTo' => 'window', 'exportsAs' => 'L',
]]);
$write('metadata/app/client', [
    'cssList' => ['__APPEND__', 'client/custom/modules/eli-industrial-crm/res/branding.css',
        'client/custom/modules/eli-industrial-crm/res/inventory.css',
        'client/custom/modules/eli-industrial-crm/res/account-access.css',
        'client/custom/modules/eli-industrial-crm/res/lease-expiration.css',
        'client/custom/modules/eli-industrial-crm/res/opportunity-pipelines.css',
        'client/custom/modules/eli-industrial-crm/res/connectors.css',
        'client/custom/modules/eli-industrial-crm/res/quick-log.css',
        'client/custom/modules/eli-industrial-crm/res/leaflet/leaflet.css'],
    'favicon' => 'client/custom/modules/eli-industrial-crm/res/eli-192.png',
    'faviconAlternate' => 'client/custom/modules/eli-industrial-crm/res/eli-192.png',
]);
$write('metadata/entityDefs/RealEstateProperty', array_replace_recursive(
    $files["$path/metadata/entityDefs/RealEstateProperty.json"],
    [
        'collection' => ['textFilterFields' => ['name', 'addressStreet', 'addressCity']],
        'fields' => [
            'name' => ['readOnly' => false, 'view' => 'views/fields/varchar'],
            'status' => [
                'options' => ['Available', 'Leased', 'Sold', 'Off Market'],
                'default' => 'Available',
                'style' => ['Available' => 'success', 'Leased' => 'info', 'Sold' => 'info', 'Off Market' => 'muted'],
            ],
            'eliAvailability' => ['filterDisabled' => true, 'layoutListDisabled' => true, 'layoutDetailDisabled' => true],
        ],
    ]
));
$write('metadata/entityDefs/RealEstateRequest', array_replace_recursive(
    $files["$path/metadata/entityDefs/RealEstateRequest.json"],
    ['fields' => ['propertyType' => ['default' => 'Warehouse'],
        'name' => ['readOnly' => false, 'view' => 'views/fields/varchar'],
        'type' => ['options' => ['Rent', 'Sale', 'Unknown']]]]
));
$write('metadata/clientDefs/EliWorkspace', ['controller' => 'eli-industrial-crm:controllers/workspace']);
foreach (['Workspace', 'Company'] as $alias) {
    $write("metadata/clientDefs/$alias", ['controller' => 'eli-industrial-crm:controllers/workspace-alias']);
}
$write('metadata/clientDefs/EliAssistant', [
    'controller' => 'eli-industrial-crm:controllers/workspace',
    'iconClass' => 'fas fa-magic',
]);
foreach (['EliReports' => 'fas fa-chart-bar', 'EliShowings' => 'fas fa-calendar-check'] as $scope => $icon) {
    $write("metadata/scopes/$scope", ['tab' => true, 'module' => 'EliIndustrialCRM']);
    $write("metadata/clientDefs/$scope", ['controller' => 'eli-industrial-crm:controllers/workspace', 'iconClass' => $icon]);
}
foreach (['Lead', 'Meeting', 'Call', 'Case', 'KnowledgeBaseArticle', 'Email', 'EliListing', 'EliLease', 'EliNote'] as $scope) {
    $defs = ['viewSetupHandlers' => ['record/list' => ['__APPEND__', 'eli-industrial-crm:handlers/empty-list']]];
    if (isset($custom[$scope])) {
        $defs['controller'] = 'controllers/record';
    }
    if (in_array($scope, ['EliListing', 'EliLease'], true)) {
        $defs['viewSetupHandlers']['list'] = ['__APPEND__', 'eli-industrial-crm:handlers/property-navigation'];
    }
    if ($scope === 'EliListing') {
        $defs['filterList'] = ['sale', 'lease'];
    }
    if ($scope === 'EliLease') {
        $defs['controller'] = 'eli-industrial-crm:controllers/leases';
        $defs['filterList'] = ['current'];
    }
    if ($scope === 'Email') {
        $defs['views'] = ['list' => 'eli-industrial-crm:views/demo-email-list'];
    }
    if (in_array($scope, ['Meeting', 'Call'], true)) {
        $defs['views']['detail'] = 'eli-industrial-crm:views/demo-activity-detail';
        $defs['modalViews']['detail'] = 'eli-industrial-crm:views/demo-activity-modal';
    }
    if ($scope === 'Meeting') {
        $defs['views']['list'] = 'eli-industrial-crm:views/meeting-list';
        foreach (['eliFieldArea', 'eliFieldPartner'] as $field) {
            $defs['dynamicLogic']['fields'][$field]['visible'] = ['conditionGroup' => [
                ['type' => 'in', 'attribute' => 'eliMeetingType', 'value' => ['Canvass', 'Site Tour']],
            ]];
        }
    }
    $write("metadata/clientDefs/$scope", $defs);
}
$write('metadata/selectDefs/RealEstateProperty', ['primaryFilterClassNameMap' => [
    'forSale' => \Espo\Modules\EliIndustrialCRM\Classes\Select\RealEstateProperty\PrimaryFilters\ForSale::class,
    'forLease' => \Espo\Modules\EliIndustrialCRM\Classes\Select\RealEstateProperty\PrimaryFilters\ForLease::class,
    'leased' => \Espo\Modules\EliIndustrialCRM\Classes\Select\RealEstateProperty\PrimaryFilters\Leased::class,
]]);
$write('metadata/selectDefs/EliListing', ['primaryFilterClassNameMap' => [
    'sale' => Sale::class, 'lease' => Lease::class,
]]);
$write('metadata/app/scheduledJobs', [
    'EliLeaseExpiry' => ['scheduling' => '0 8 * * *', 'isDefault' => false],
    'EliEmailIntake' => ['scheduling' => '*/15 * * * *', 'isDefault' => false],
    'EliEmailIntakeExpire' => ['scheduling' => '*/15 * * * *', 'isDefault' => true],
]);
$write('metadata/selectDefs/EliLease', ['primaryFilterClassNameMap' => ['current' => Current::class]]);
$write('metadata/selectDefs/Task', ['primaryFilterClassNameMap' => ['eliMyDue' => MyDue::class]]);
$write('metadata/clientDefs/Task', ['filterList' => ['__APPEND__', 'eliMyDue']]);
$write('i18n/en_US/Task', ['presetFilters' => ['eliMyDue' => 'My tasks due or overdue']]);
$write('metadata/clientDefs/Calendar', ['calendarView' => 'eli-industrial-crm:views/demo-calendar']);
$write('i18n/en_US/Global', [
    'scopeNames' => ['EliWorkspace' => 'Workspace', 'EliAssistant' => 'Bussel Assist', 'EliAssistActionPage' => 'Let AI Do It', 'RealEstateRequest' => 'Requirement',
        'EliListing' => 'Listing', 'EliLease' => 'Lease', 'EliNote' => 'Working Note', 'Account' => 'Company',
        'EliReports' => 'Reports', 'EliShowings' => 'Showings', 'EliQuickLog' => 'Quick Log',
        'EliQuickActivity' => 'Logged Activity'],
    'scopeNamesPlural' => ['EliWorkspace' => 'Workspace', 'EliAssistant' => 'Bussel Assist', 'EliAssistActionPage' => 'Let AI Do It', 'RealEstateRequest' => 'Requirements',
        'EliListing' => 'Listings', 'EliLease' => 'Leases', 'EliNote' => 'Working Notes', 'Account' => 'Companies',
        'EliReports' => 'Reports', 'EliShowings' => 'Showings', 'EliQuickLog' => 'Quick Log',
        'EliQuickActivity' => 'Logged Activity'],
]);

foreach (['RealEstateProperty', 'RealEstateRequest'] as $scope) {
    $write("metadata/clientDefs/$scope", [
        'controller' => $scope === 'RealEstateProperty' ? 'eli-industrial-crm:controllers/inventory' : 'controllers/record',
        'views' => ['detail' => $scope === 'RealEstateProperty' ? 'eli-industrial-crm:views/property-detail' : 'views/detail', 'edit' => 'eli-industrial-crm:views/industrial-edit',
            'list' => 'eli-industrial-crm:views/industrial-list'],
        'recordViews' => ['detail' => 'eli-industrial-crm:views/industrial-detail'] +
            ($scope === 'RealEstateProperty' ? ['list' => 'eli-industrial-crm:views/property-list'] : []),
        'filterList' => $scope === 'RealEstateProperty' ? [] : ['actual', 'completed'],
        'viewSetupHandlers' => $scope === 'RealEstateProperty'
            ? ['list' => ['__APPEND__', 'eli-industrial-crm:handlers/property-navigation']] : [],
        'sidePanels' => ['detail' => $activityPanels(false)],
        'relationshipPanels' => ['eliQuickActivities' => $quickPanel, 'opportunities' => ['createHandler' => $relatedCreate]] +
            ($scope === 'RealEstateProperty' ? ['eliWorkingNotes' => ['layout' => [['name' => 'name', 'link' => true], ['name' => 'body']]]] : []),
        ...($scope === 'RealEstateProperty' ? ['streamPanelView' => 'eli-industrial-crm:views/linked-note-stream'] : []),
        'dynamicHandler' => null,
        // Item 11: replace (not append) stock bottom panels. Espo DataUtil::merge returns an
        // override array without __APPEND__ as-is, so [] removes the stock Matching panel
        // entirely; a merely hidden panel still instantiates and refetches the blocked stock
        // endpoint on main-record heading refresh (the Dec 23 red toast on 21 Constitution Ave).
        'bottomPanels' => ['detail' => []],
    ]);
}

foreach (['Account', 'Contact', 'Lead', 'RealEstateProperty', 'RealEstateRequest', 'Opportunity', 'Task', 'Meeting',
    'Call', 'Email', 'EliListing', 'EliLease', 'EliQuickActivity', 'EliNote'] as $scope) {
    $write("metadata/selectDefs/$scope", ($files["$path/metadata/selectDefs/$scope.json"] ?? []) + ['additionalApplierClassNameList' => [
        '__APPEND__', 'Espo\Modules\EliIndustrialCRM\Tools\ExcludeFixtureRecords',
    ]]);
}

foreach (['Lead', 'Contact', 'Account', 'RealEstateRequest', 'EliListing', 'Opportunity', 'Task', 'EliNote'] as $scope) {
    $key = "$path/metadata/clientDefs/$scope.json";
    $defs = $files[$key] ?? [];
    $handlers = $defs['viewSetupHandlers']['list'] ?? ['__APPEND__'];
    $defs['viewSetupHandlers']['list'] = [...$handlers, 'eli-industrial-crm:handlers/lead-import'];
    if (!in_array($scope, ['Lead', 'EliListing'], true)) {
        $defs['viewSetupHandlers']['record/detail'] = ['__APPEND__', 'eli-industrial-crm:handlers/record-link-actions'];
    }
    $files[$key] = $defs;
}
foreach (['RealEstateProperty', 'Meeting'] as $scope) {
    $files["$path/metadata/clientDefs/$scope.json"]['viewSetupHandlers']['record/detail'] =
        ['__APPEND__', 'eli-industrial-crm:handlers/record-link-actions'];
}
foreach (['Contact' => 'meetings', 'RealEstateProperty' => 'eliMeetings',
    'RealEstateRequest' => 'eliShowings', 'Opportunity' => 'eliShowings'] as $scope => $link) {
    $files["$path/metadata/clientDefs/$scope.json"]['relationshipPanels'][$link]['selectHandler'] =
        'eli-industrial-crm:handlers/select-showings';
}

foreach (['RealEstateProperty', 'RealEstateRequest', 'Contact', 'Account'] as $scope) {
    $key = "$path/metadata/recordDefs/$scope.json";
    $defs = $files[$key] ?? [];
    $defs['earlyBeforeCreateHookClassNameList'] = [
        ...($defs['earlyBeforeCreateHookClassNameList'] ?? ['__APPEND__']),
        'Espo\Modules\EliIndustrialCRM\RecordHooks\RequireCreateFields',
    ];
    $files[$key] = $defs;
}
$files["$path/metadata/recordDefs/RealEstateProperty.json"]['duplicateWhereBuilderClassName'] =
    'Espo\Modules\EliIndustrialCRM\Classes\DuplicateWhereBuilders\PropertyAddress';
$files["$path/metadata/recordDefs/Contact.json"]['duplicateWhereBuilderClassName'] =
    'Espo\Modules\EliIndustrialCRM\Classes\DuplicateWhereBuilders\ContactIdentity';
$files["$path/metadata/recordDefs/Opportunity.json"]['duplicateWhereBuilderClassName'] =
    'Espo\Modules\EliIndustrialCRM\Classes\DuplicateWhereBuilders\OpportunityPair';
$files["$path/metadata/clientDefs/Lead.json"]['eliStageTransitions'] = DealStage::TRANSITIONS;
$global = "$path/i18n/en_US/Global.json";
$files[$global]['labels']['No Data'] = 'Nothing here yet';

return $files;
