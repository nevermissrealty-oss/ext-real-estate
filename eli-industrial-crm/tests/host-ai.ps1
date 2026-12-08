param([int] $Port = 8317)

$ErrorActionPreference = 'Stop'
$runtime = Join-Path $env:LOCALAPPDATA 'Temp\opencode\eli-runtime'
$password = Get-Content (Join-Path $runtime 'approver-password') -Raw
$headers = @{
    'Espo-Authorization' = [Convert]::ToBase64String(
        [Text.Encoding]::UTF8.GetBytes("eli.fixture:$password")
    )
}
$base = "http://127.0.0.1:$Port/api/v1/EliWorkspace"

function Invoke-Workspace([string] $Operation, [hashtable] $Payload) {
    Invoke-RestMethod "$base/$Operation" -Method Post -Headers $headers `
        -ContentType 'application/json; charset=utf-8' `
        -Body ([Text.Encoding]::UTF8.GetBytes((ConvertTo-Json $Payload -Depth 8 -Compress))) -TimeoutSec 120
}

$tags = Invoke-RestMethod 'http://127.0.0.1:11434/api/tags' -TimeoutSec 5
if ($tags.models.name -notcontains 'qwen2.5:7b') { throw 'FAIL: qwen2.5:7b is missing from the host.' }
Write-Output 'PASS: host Ollama reports qwen2.5:7b.'

$firstQuestion = 'Show me properties in Eli Demo Town'
$secondQuestion = 'Summarize those results'
$records = Invoke-Workspace 'assistant-ask' @{kind='search'; query=$firstQuestion}
if (!$records.total -or @($records.records | Where-Object { $_.scope -ne 'RealEstateProperty' -or $_.name -notlike 'FAKE *' }).Count) {
    throw 'FAIL: search did not return synthetic property records.'
}
$names = @($records.records | ForEach-Object { "$($_.name) - $($_.label)" })
$evidence = "$($records.total) CRM results`n" + ($names -join "`n")
$first = Invoke-Workspace 'assistant-ai' @{mode='chat'; question=$firstQuestion; evidence=$evidence; history=@()}
if (!$first.content -or $first.content -notmatch '(?i)warehouse|property|properties') { throw 'FAIL: the first answer was empty or unrelated.' }
Write-Output "PASS: $firstQuestion ($($records.total) verified CRM records)."
Write-Output $first.content

$history = @(@{role='user';content=$firstQuestion}, @{role='assistant';content=$first.content.Substring(0,[Math]::Min(2000,$first.content.Length))})
$second = Invoke-Workspace 'assistant-ai' @{mode='chat'; question=$secondQuestion; evidence=$evidence; history=$history}
if (!$second.content -or $second.content -notmatch '(?i)warehouse|property|properties') { throw 'FAIL: follow-up did not summarize the property results.' }
Write-Output "PASS: $secondQuestion (same CRM evidence and conversation history)."
Write-Output $second.content
