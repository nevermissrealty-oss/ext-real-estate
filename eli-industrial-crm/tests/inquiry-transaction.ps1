param(
    [Parameter(Mandatory=$true)] [string] $Maria,
    [Parameter(Mandatory=$true)] [string] $Database,
    [int] $OtherPort = 8316
)

$ErrorActionPreference = 'Stop'
if ($env:ELI_PRIVATE_FIXTURE -ne '1' -or $Database -notmatch '^eli_fixture(?:_[a-z0-9]+)?$' -or !$env:ELI_APPROVER_PASSWORD) {
    throw 'Use a disposable fixture database and synthetic approver credentials.'
}
Add-Type -AssemblyName System.Net.Http
$client = New-Object Net.Http.HttpClient
$auth = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes("eli.fixture:$env:ELI_APPROVER_PASSWORD"))
$client.DefaultRequestHeaders.Add('Espo-Authorization', $auth)

function Sql([string] $query) {
    $result = & $Maria -h 127.0.0.1 -P 33579 -u root -N $Database -e $query
    if ($LASTEXITCODE) { throw "MariaDB fixture assertion failed" }
    $result
}
function Start-Submission([int] $port, $payload) {
    $json = ConvertTo-Json -InputObject $payload -Compress
    $content = [Net.Http.StringContent]::new($json, [Text.Encoding]::UTF8, 'application/json')
    $client.PostAsync("http://127.0.0.1:$port/api/v1/EliWorkspace/inquiry", $content)
}

$list = $client.GetStringAsync('http://127.0.0.1:8315/api/v1/EliWorkspace/choices?scope=EliListing').GetAwaiter().GetResult()
$listing = (ConvertFrom-Json $list) | Where-Object { $_.name -eq 'FAKE Listing 1' } | Select-Object -First 1
if (!$listing) { throw 'Load the FAKE fixtures first.' }
$payload = @{
    listingId = $listing.id
    submissionId = [guid]::NewGuid().ToString()
    recipient = 'concurrent@example.invalid'
    message = 'FAKE parallel inquiry'
}
$a = Start-Submission 8315 $payload
$b = Start-Submission $OtherPort $payload
$responses = @($a.GetAwaiter().GetResult(), $b.GetAwaiter().GetResult())
if ($responses.Where({ !$_.IsSuccessStatusCode }).Count) { throw 'Parallel inquiry submission failed.' }
$docs = @($responses.ForEach({ ConvertFrom-Json ($_.Content.ReadAsStringAsync().GetAwaiter().GetResult()) }))
if ($docs[0].draftId -ne $docs[1].draftId -or $docs[0].runId -ne $docs[1].runId -or
    $docs[0].inquiryId -ne $docs[1].inquiryId -or $docs[0].replayed -eq $docs[1].replayed) {
    throw 'Parallel submits did not produce one run and draft.'
}
$payload.submissionId = [guid]::NewGuid().ToString()
$payload.message = 'FAKE force rollback'
$key = "manual:$($payload.submissionId)"
try {
    Sql "CREATE TRIGGER eli_test_fail_draft BEFORE INSERT ON eli_approval_draft FOR EACH ROW SET NEW.id = IF((SELECT submission_key FROM eli_inquiry WHERE id = NEW.inquiry_id) = '$key', NULL, NEW.id)"
    $response = (Start-Submission 8315 $payload).GetAwaiter().GetResult()
    if ($response.IsSuccessStatusCode) { throw 'Injected draft creation failure did not occur.' }
    if ((Sql "SELECT COUNT(*) FROM eli_inquiry WHERE submission_key = '$key'") -ne '0') {
        throw 'Inquiry persisted after draft creation failed.'
    }
} finally {
    Sql 'DROP TRIGGER IF EXISTS eli_test_fail_draft'
}
$retry = (Start-Submission 8315 $payload).GetAwaiter().GetResult()
if (!$retry.IsSuccessStatusCode) { throw 'A retry after rollback did not succeed.' }
Write-Output 'Parallel replay and partial failure rollback passed.'
