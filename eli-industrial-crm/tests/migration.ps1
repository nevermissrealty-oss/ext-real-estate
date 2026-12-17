param([int] $Port = 8315)

$ErrorActionPreference = 'Stop'
if (!$env:ELI_FIXTURE_PASSWORD -or !$env:ELI_APPROVER_PASSWORD) {
    throw 'Set synthetic admin and approver passwords.'
}
$root = "http://127.0.0.1:$Port/api/v1"

function Call([string] $path, $data, [switch] $Approver, [int] $Expected = 200) {
    $login = if ($Approver) { "eli.fixture:$env:ELI_APPROVER_PASSWORD" } else { "admin:$env:ELI_FIXTURE_PASSWORD" }
    $authorization = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($login))
    $options = @{Uri="$root/$path"; Headers=@{'Espo-Authorization'=$authorization}; UseBasicParsing=$true}
    if ($null -ne $data) {
        $options.Method = 'POST'
        $options.Body = [Text.Encoding]::UTF8.GetBytes((ConvertTo-Json $data -Depth 10 -Compress))
        $options.ContentType = 'application/json; charset=utf-8'
    }
    try { $response = Invoke-WebRequest @options }
    catch {
        if ($_.Exception.Response -and [int]$_.Exception.Response.StatusCode -eq $Expected) { return }
        $reason = if ($_.Exception.Response) { $_.Exception.Response.Headers['X-Status-Reason'] }
        throw "$path failed: $($_.Exception.Message) $reason"
    }
    if ([int]$response.StatusCode -ne $Expected) { throw "${path}: unexpected status" }
    ConvertFrom-Json $response.Content
}

foreach ($source in @('ghl', 'salesforce')) {
    $key = [guid]::NewGuid().ToString('N')
    $beginning = if ($source -eq 'ghl') { 'Contact ID,First Name,Last Name,Email,Company ID' } else { 'Id,FirstName,LastName,Email,AccountId' }
    $payload = @{
        source = $source; namespace = $key
        files = @(
            @{kind='contacts'; csv="$beginning`nC1,Synthetic,Tester,$key@example.invalid,A1"}
            @{kind='properties'; csv="Id,Property Name,Asking Price,Clear_Height__c`nP1,$key Warehouse,150,28"}
            @{kind='companies'; csv="Id,Name`nA1,$key Example Company"}
            @{kind='opportunities'; csv="Id,Name,AccountId,ContactId,PropertyId,Pipeline,StageName`nO1,$key Demo Deal,A1,C1,P1,Tenant & Buyer Representation,Requirements qualified`nO2,Missing Property,A1,C1,INVALID,Tenant & Buyer Representation,Requirements qualified"}
        )
    }
    Call 'EliWorkspace/import-preview' $payload -Approver -Expected 403
    $preview = Call 'EliWorkspace/import-preview' $payload
    if ($preview.counts.opportunities.create -ne 1 -or $preview.counts.opportunities.review -ne 1 -or
        $preview.counts.contacts.create -ne 1 -or $preview.counts.companies.create -ne 1) {
        throw "$source preview counts are wrong"
    }
    $property = $preview.rows | Where-Object {$_.kind -eq 'properties'}
    if (!$property.warnings.Count -or $property.values.eliSaleTotal -or $property.values.eliClearHeight -ne 28) {
        throw "$source property quote or clear height mapping is wrong"
    }
    Call 'EliWorkspace/import-apply' $payload -Expected 403
    $payload.synthetic = $true
    $payload.previewToken = '0' * 64
    Call 'EliWorkspace/import-apply' $payload -Expected 409
    $earlierBatches = @(Call 'EliWorkspace/import-batches' $null | ForEach-Object {$_.id})
    $payload.previewToken = $preview.previewToken
    $applied = Call 'EliWorkspace/import-apply' $payload
    if ($applied.opportunities.create -ne 1) { throw "$source apply counts are wrong" }
    Call 'EliWorkspace/import-apply' $payload -Expected 409
    $replay = Call 'EliWorkspace/import-preview' $payload
    if ($replay.counts.contacts.skip -ne 1 -or $replay.counts.opportunities.skip -ne 1) { throw "$source replay produced duplicates" }
    foreach ($row in ($replay.rows | Where-Object {$_.existing})) {
        $entity = Call "$($row.scope)/$($row.existing)" $null
        if (!$entity.id) { throw "$source persisted record could not be read" }
        if ($row.kind -eq 'opportunities') {
            $company = $replay.rows | Where-Object {$_.kind -eq 'companies'}
            $propertyRow = $replay.rows | Where-Object {$_.kind -eq 'properties'}
            $contact = $replay.rows | Where-Object {$_.kind -eq 'contacts'}
            if ($entity.accountId -ne $company.existing -or $entity.propertyId -ne $propertyRow.existing -or
                $entity.contactsIds -notcontains $contact.existing) {
                throw "$source opportunity links were not preserved"
            }
        }
    }
    $newBatches = @(Call 'EliWorkspace/import-batches' $null | Where-Object {$earlierBatches -notcontains $_.id})
    if ($newBatches.Count -ne 1) {
        throw "$source expected exactly one new synthetic batch; found $($newBatches.Count). Use an isolated fixture without concurrent imports."
    }
    $batch = $newBatches[0]
    # Read the JSON property explicitly: a PowerShell array's Count is its length,
    # not the count property of its member batches.
    $recordCount = $batch.PSObject.Properties['count'].Value
    if (!$batch.id -or $recordCount -ne 4) {
        throw "$source synthetic batch history is wrong: expected 4 created records, got $recordCount"
    }
    Call 'EliWorkspace/import-undo' @{id=$batch.id; confirmation='invalid'} -Expected 403
    $null = Call 'EliWorkspace/import-undo' @{id=$batch.id; confirmation='UNDO FAKE IMPORT'}
    $undone = Call 'EliWorkspace/import-preview' $payload
    if ($undone.counts.contacts.create -ne 1 -or $undone.counts.opportunities.create -ne 1) {
        throw "$source undo did not release the batch source links"
    }
    foreach ($row in ($replay.rows | Where-Object {$_.existing})) {
        Call "$($row.scope)/$($row.existing)" $null -Expected 404
    }
    Write-Output "$source synthetic preview, approval, persistence, replay, and scoped undo passed."
}
