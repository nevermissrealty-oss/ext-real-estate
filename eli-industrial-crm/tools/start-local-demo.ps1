param([switch] $Restart)

$ErrorActionPreference = 'Stop'
$runtime = Join-Path $env:LOCALAPPDATA 'Temp\opencode\eli-runtime'
$router = Join-Path $PSScriptRoot 'private-router.php'
$php = Join-Path $runtime 'php\php.exe'
$ollama = Join-Path $runtime 'ollama-arm64\ollama.exe'
$db = Get-ChildItem "$runtime\mariadb" -Recurse -Filter 'mariadbd.exe' | Select-Object -First 1
foreach ($path in @($php, $ollama, $db.FullName, "$runtime\fixture-ai.ini", "$runtime\core-source\data\config-internal.php")) {
    if (!$path -or !(Test-Path -LiteralPath $path)) { throw "Missing local fixture component: $path" }
}

function Start-LoopbackProcess([int] $Port, [string] $Executable, [string[]] $Arguments, [string] $Name, [bool] $Replace) {
    $listeners = @(Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue)
    foreach ($listener in $listeners) {
        $process = Get-CimInstance Win32_Process -Filter "ProcessId=$($listener.OwningProcess)"
        if ($listener.LocalAddress -ne '127.0.0.1' -or $process.ExecutablePath -ne $Executable) {
            throw "Port $Port is already in use by something other than the expected loopback $Name process."
        }
    }
    if ($listeners -and !$Replace) { return }
    if ($listeners) { $listeners | Select-Object -ExpandProperty OwningProcess -Unique | Stop-Process }
    Start-Process -FilePath $Executable -ArgumentList $Arguments -WorkingDirectory "$runtime\core-source" `
        -WindowStyle Hidden -RedirectStandardOutput "$runtime\$Name-start-out.log" `
        -RedirectStandardError "$runtime\$Name-start-error.log"
}

Start-LoopbackProcess 33579 $db.FullName @("--datadir=`"$runtime\db`"", '--bind-address=127.0.0.1', '--port=33579') 'mariadb' $false
$env:OLLAMA_HOST = '127.0.0.1:11434'
$env:OLLAMA_MODELS = "$runtime\ollama-models"
$env:OLLAMA_NO_CLOUD = '1'
$env:OLLAMA_VULKAN = '0'
$env:OLLAMA_NUM_PARALLEL = '1'
$env:OLLAMA_CONTEXT_LENGTH = '4096'
$env:OLLAMA_KEEP_ALIVE = '30m'
Start-LoopbackProcess 11434 $ollama @('serve') 'ollama' $Restart.IsPresent

$env:ELI_PRIVATE_FIXTURE = '1'
$env:ELI_LOCAL_AI = '1'
Start-LoopbackProcess 8317 $php @('-c', "`"$runtime\fixture-ai.ini`"", '-S', '127.0.0.1:8317', "`"$router`"") 'crm' $Restart.IsPresent
Write-Output 'Local demo: http://127.0.0.1:8317/ — model endpoint: 127.0.0.1:11434 on the host only.'
