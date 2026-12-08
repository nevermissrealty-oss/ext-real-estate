param([int] $Port = 8317)

$ErrorActionPreference = 'Stop'
$base = "http://127.0.0.1:$Port/api/v1"
function Call([string] $route, $inputData = $null, [int] $expected = 200, [switch] $Broker) {
    $login = if ($Broker) { "broker.fixture:$env:ELI_BROKER_PASSWORD" } else { "eli.fixture:$env:ELI_APPROVER_PASSWORD" }
    $auth = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($login))
    $parameters = @{Uri="$base/$route"; Headers=@{'Espo-Authorization'=$auth}; UseBasicParsing=$true}
    if ($null -ne $inputData) {
        $parameters.Method = 'POST'
        $parameters.ContentType = 'application/json; charset=utf-8'
        $parameters.Body = [Text.Encoding]::UTF8.GetBytes((ConvertTo-Json $inputData -Compress))
    }
    try { $response = Invoke-WebRequest @parameters }
    catch {
        if ($_.Exception.Response -and [int] $_.Exception.Response.StatusCode -eq $expected) { return }
        $reason = if ($_.Exception.Response) { $_.Exception.Response.Headers['X-Status-Reason'] }
        throw "$route returned $($_.Exception.Message) $reason"
    }
    if ([int] $response.StatusCode -ne $expected) { throw "Unexpected status for $route" }
    $result = ConvertFrom-Json $response.Content
    if ($result -is [array]) { foreach ($value in $result) { $value } }
    else { $result }
}

$requirements = @(Call 'EliWorkspace/choices?scope=RealEstateRequest')
$requirement = $requirements | Where-Object {$_.name -eq 'FAKE Requirement 1'} | Select-Object -First 1
if (!$requirement) { throw 'Load the existing FAKE fixtures before running this test.' }
$matches = Call 'EliWorkspace/assistant-ask' @{kind='matches'; requirementId=$requirement.id}
if (!$matches.total) { throw 'Expected at least one eligible property.' }
$property = $matches.matches | Select-Object -First 1
$explanation = Call 'EliWorkspace/assistant-ask' @{kind='explain'; requirementId=$requirement.id; propertyId=$property.id}
if ($explanation.total -ne 1 -or !$explanation.matches[0].passed) { throw 'Matching explanation missing.' }

$title = 'FAKE assistant follow-up ' + [guid]::NewGuid().ToString('N')
$task = @{kind='task'; propertyId=$property.id; title=$title; due='2027-01-15'; requestId=[guid]::NewGuid().ToString()}
$before = Call 'EliWorkspace/assistant-ask' @{kind='tasks'}
$plan = Call 'EliWorkspace/assistant-preview' $task
$during = Call 'EliWorkspace/assistant-ask' @{kind='tasks'}
if ($during.total -ne $before.total) { throw 'Preview created a task.' }
Call 'EliWorkspace/assistant-apply' $task 409
Call 'EliWorkspace/assistant-apply' ($task + @{token=$plan.token; expires=$plan.expires + 1}) 409
$approved = $task + @{token=$plan.token; expires=$plan.expires}
$target = Call 'EliWorkspace/assistant-apply' $approved
$retry = Call 'EliWorkspace/assistant-apply' $approved
if (!$retry.replayed -or $target.id -ne $retry.id) { throw 'Assistant action retry created a duplicate.' }
$saved = Call "Task/$($target.id)"
if ($saved.name -ne $title -or $saved.parentId -ne $property.id) { throw 'Task did not persist correctly.' }
Call "Task/$($target.id)" $null 403 -Broker

$shortlist = @{kind='shortlist'; requirementId=$requirement.id; recipient='assistant@example.invalid'; requestId=[guid]::NewGuid().ToString()}
Call 'EliWorkspace/assistant-preview' $shortlist 403 -Broker
$draftPreview = Call 'EliWorkspace/assistant-preview' $shortlist
$result = Call 'EliWorkspace/assistant-apply' ($shortlist + @{token=$draftPreview.token; expires=$draftPreview.expires})
$draft = @(Call 'EliWorkspace/queue') | Where-Object {$_.id -eq $result.id}
if (!$draft -or $draft.status -ne 'Pending review') { throw 'The shortlist was not queued for approval.' }
$decision = Call 'EliWorkspace/decision' @{id=$draft.id; decision='Approve'; revision=$draft.revision}
if ($decision.status -ne 'Approved (dry run)') { throw 'Expected no-send approval result.' }
Write-Output 'Read-only answers, confirmed task, retry, private access, and no-send shortlist passed.'
