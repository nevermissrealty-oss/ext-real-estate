param([switch] $KeepFixtures, [int] $Port = 8315)

$ErrorActionPreference = 'Stop'
if (!$KeepFixtures -and $Port -eq 8317) {
    throw 'Use -KeepFixtures on the existing local demo. Full cleanup is for a disposable copy only.'
}
$base = "http://127.0.0.1:$Port/api/v1"

function Assert-Check($condition, [string] $message) {
    if (!$condition) { throw $message }
}

function Request([string] $path, $body = $null, [string] $as = 'eli.fixture', [int] $expected = 200, [string] $method = '') {
    $password = switch ($as) {
        'admin' { $env:ELI_FIXTURE_PASSWORD }
        'broker.fixture' { $env:ELI_BROKER_PASSWORD }
        default { $env:ELI_APPROVER_PASSWORD }
    }
    if (!$password) { throw "Missing local fixture password for $as" }
    $encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes("${as}:$password"))
    $parameters = @{Uri = "$base/$path"; Headers = @{'Espo-Authorization' = $encoded}; UseBasicParsing = $true }
    if ($body -ne $null) {
        $parameters.Method = 'POST'
        $parameters.Body = [Text.Encoding]::UTF8.GetBytes((ConvertTo-Json -InputObject $body -Compress -Depth 8))
        $parameters.ContentType = 'application/json; charset=utf-8'
    }
    if ($method) { $parameters.Method = $method }
    try { $response = Invoke-WebRequest @parameters }
    catch {
        if ($_.Exception.Response -and [int] $_.Exception.Response.StatusCode -eq $expected) { return }
        $reason = if ($_.Exception.Response) { $_.Exception.Response.Headers['X-Status-Reason'] }
        throw "$path failed: $($_.Exception.Message) $reason $($_.ErrorDetails.Message)"
    }
    Assert-Check ([int] $response.StatusCode -eq $expected) "Unexpected status for $path"
    if ($response.Content) {
        $result = ConvertFrom-Json -InputObject $response.Content
        if ($result -is [array]) { foreach ($item in $result) { $item } }
        else { $result }
    }
}

$summary = Request 'EliWorkspace/summary' -as admin
Assert-Check ($summary.dryRun -and !$summary.sms) 'Expected dry-run only'
$before = $summary.fixtureCount
$null = Request 'EliWorkspace/seed' @{} -as admin
Assert-Check (!(Request 'EliWorkspace/seed' @{} -as admin).created) 'Repeat seed created duplicates'
$listings = @(Request 'EliWorkspace/choices?scope=EliListing')
$listing = $listings | Where-Object {$_.name -eq 'FAKE Listing 1'} | Select-Object -First 1
$requirements = @(Request 'EliWorkspace/choices?scope=RealEstateRequest')
$requirement = $requirements | Where-Object {$_.name -eq 'FAKE Requirement 1'} | Select-Object -First 1
$empty = $requirements | Where-Object {$_.name -eq 'FAKE Requirement 3'} | Select-Object -First 1
$props = @(Request 'EliWorkspace/choices?scope=RealEstateProperty' -as 'broker.fixture')
Assert-Check (@($props | Where-Object {$_.name -like 'FAKE Warehouse *'}).Count -eq 20) 'Shared property count must be 20'
Assert-Check (@($requirements | Where-Object {$_.name -like 'FAKE Requirement *'}).Count -eq 5) 'Requirement count must be five'
Assert-Check ($listing.id -and $requirement.id) 'Missing fixture IDs'

$test = @{listingId = $listing.id; submissionId = [guid]::NewGuid().ToString(); recipient = 'demo@example.invalid'; message = 'FAKE request for warehouse availability.'}
$first = Request 'EliWorkspace/inquiry' $test
$again = Request 'EliWorkspace/inquiry' $test
Assert-Check ($again.replayed -and $first.draftId -eq $again.draftId -and $first.runId -eq $again.runId -and $first.inquiryId -eq $again.inquiryId) 'Replay did not preserve intact run'
$test.message = 'different'
Request 'EliWorkspace/inquiry' $test -expected 409
$brokerQueue = @(Request 'EliWorkspace/queue' -as 'broker.fixture')
Assert-Check (!($brokerQueue | Where-Object {$_.id -eq $first.draftId})) 'Another broker could view a private draft'
$adminQueue = @(Request 'EliWorkspace/queue' -as admin)
Assert-Check ($adminQueue | Where-Object {$_.id -eq $first.draftId}) 'Admin could not review the draft'
Request 'EliApprovalDraft' -as 'broker.fixture' -expected 404
$draft = @(Request 'EliWorkspace/queue') | Where-Object {$_.id -eq $first.draftId}
$edit = Request 'EliWorkspace/decision' @{id=$draft.id; revision=$draft.revision; decision='Edit'; subject='FAKE revised'; body='FAKE revised body'}
Assert-Check ($edit.revision -eq 2) 'Edit did not create next revision'
Request 'EliWorkspace/decision' @{id=$draft.id; revision=1; decision='Approve'} -expected 409
$approved = Request 'EliWorkspace/decision' @{id=$draft.id; revision=2; decision='Approve'}
Assert-Check ($approved.status -eq 'Approved (dry run)') 'Decision was not a dry run'
$saved = @(Request 'EliWorkspace/queue') | Where-Object {$_.id -eq $draft.id}
Assert-Check ($saved.status -eq 'Approved (dry run)' -and $saved.body -eq 'FAKE revised body') 'Decision did not persist'

$results = Request "EliWorkspace/matches?id=$($requirement.id)"
Assert-Check (@($results.matches).Count -gt 0) 'Expected an eligible warehouse'
$cheap = $results.rejected | Where-Object {$_.name -eq 'FAKE Warehouse 2'}
$blank = $results.rejected | Where-Object {$_.name -eq 'FAKE Warehouse 3'}
Assert-Check (($cheap.failed -join ' ') -match 'Loading docks') 'Cheap failed property appeared eligible'
Assert-Check (($blank.missing -join ' ') -match 'Clear height') 'Blank required field did not fail'
$none = Request "EliWorkspace/matches?id=$($empty.id)"
Assert-Check ($none.matches.Count -eq 0 -and $none.missingCriteria.Count -gt 0) 'Criteria-less result is wrong'
$choice = $results.matches | Select-Object -First 1
Assert-Check ($choice.passed.Count -gt 0) 'Match reasons missing'
$start = [DateTime]::UtcNow.AddDays(1)
$showing = Request 'EliWorkspace/showing' @{
    propertyId=$choice.id; requirementId=$requirement.id; start=$start.ToString('yyyy-MM-ddTHH:mm:ssZ')
    end=$start.AddHours(1).ToString('yyyy-MM-ddTHH:mm:ssZ'); followUp=$start.AddDays(1).ToString('yyyy-MM-ddTHH:mm:ssZ')
}
Assert-Check ((Request "Meeting/$($showing.showingId)").eliShowing) 'Showing did not persist'
Assert-Check ((Request "Task/$($showing.taskId)").assignedUserId) 'Follow-up task did not persist'
Request "Task/$($showing.taskId)" -as 'broker.fixture' -expected 403
$privateNote = Request 'EliNote' @{
    name='FAKE ownership control'; propertyId=$choice.id; body='FAKE private working note'
    assignedUserId=(Request "Task/$($showing.taskId)").assignedUserId
    teamsIds=(Request "Task/$($showing.taskId)").teamsIds
}
Request "EliNote/$($privateNote.id)" -as 'broker.fixture' -expected 403
$null = Request "EliNote/$($privateNote.id)" -as admin -method DELETE
$deal = Request 'EliWorkspace/convert' @{requirementId=$requirement.id; propertyId=$choice.id}
$retry = Request 'EliWorkspace/convert' @{requirementId=$requirement.id; propertyId=$choice.id}
Assert-Check ($retry.id -eq $deal.id -and $retry.replayed) 'Conversion was not idempotent'
$record = Request "Opportunity/$($deal.id)"
Assert-Check (!$record.eliCommissionAmount -and !$record.eliCommissionRate -and !$record.eliCommissionBasis -and !$record.eliCommissionTerm -and !$record.eliCommissionSide) 'Commission defaulted unexpectedly'
$record = Request "Opportunity/$($deal.id)" @{eliStage='Won'} -method PUT
$property = Request "RealEstateProperty/$($choice.id)"
Assert-Check ($property.status -ne 'Completed' -and $property.eliAvailability -eq 'Available') 'A deal closed the entire building'
Request 'EliWorkspace/report?kind=commission' -as 'broker.fixture' -expected 403
$commission = Request 'EliWorkspace/report?kind=commission'
Assert-Check ($commission.note -match 'Not entered') 'Commission report omitted blanks'
foreach ($report in @('missing', 'pipeline', "shortlist&id=$($requirement.id)", "property&id=$($choice.id)", "landlord&id=$($listing.id)")) {
    Assert-Check ((Request "EliWorkspace/report?kind=$report").title) "Report $report did not render"
}
if (!$KeepFixtures) {
    $unrelated = Request 'Account' @{name=('FAKE unrelated control ' + [guid]::NewGuid().ToString())} -as admin
    $count = (Request 'EliWorkspace/summary' -as admin).fixtureCount
    $external = Request 'EliNote' @{
        name=('FAKE unrelated link ' + [guid]::NewGuid().ToString()); propertyId=$choice.id
        body='FAKE control for the cleanup guard'; assignedUserId=$record.assignedUserId; teamsIds=$record.teamsIds
    }
    $confirmation = @{count=$count; confirmation="DELETE $count FAKE RECORDS"}
    Request 'EliWorkspace/cleanup' $confirmation -as admin -expected 409
    $null = Request "EliNote/$($external.id)" -as admin -method DELETE
    $removed = Request 'EliWorkspace/cleanup' $confirmation -as admin
    Assert-Check ($removed.deleted -gt 0) 'Fixture cleanup removed nothing'
    Assert-Check ((Request "Account/$($unrelated.id)" -as admin).id -eq $unrelated.id) 'Unregistered record was deleted'
    $null = Request "Account/$($unrelated.id)" -as admin -method DELETE
    Assert-Check ((Request 'EliWorkspace/cleanup' @{count=0; confirmation='DELETE 0 FAKE RECORDS'} -as admin).deleted -eq 0) 'Second cleanup not a no-op'
}
Write-Output 'Authenticated Phase 1 smoke checks passed.'
