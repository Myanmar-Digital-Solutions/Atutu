<#
.SYNOPSIS
    Runs Laravel Reverb as a supervised process so call signalling stays up.

.DESCRIPTION
    WebRTC calls signal entirely over the Reverb websocket. If the process is
    not running, /app/config still answers, the call is still created in the
    database, the UI still says "Calling..." and nothing ever rings: every
    broadcast is dropped because BROADCAST_CONNECTION=reverb has no server to
    publish to. Reverb also dies on an unhandled socket error, so a plain
    `php artisan reverb:start` in a terminal is not enough for a device others
    depend on.

    Host and port come from the project .env (REVERB_SERVER_HOST /
    REVERB_SERVER_PORT) so this script cannot drift away from what the API tells
    clients to dial.

.EXAMPLE
    powershell -File scripts/ops/reverb-service.ps1              # run and supervise
    powershell -File scripts/ops/reverb-service.ps1 -Install     # start at logon, supervised
    powershell -File scripts/ops/reverb-service.ps1 -Uninstall   # remove the scheduled task
#>
[CmdletBinding()]
param(
    [switch]$Install,
    [switch]$Uninstall,
    [string]$ProjectRoot,
    [string]$PhpPath,
    [int]$MaxLogBytes = 5MB
)

$ErrorActionPreference = 'Stop'
$TaskName = 'Atutu Reverb'

if (-not $ProjectRoot) {
    $ProjectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
}

function Read-EnvValue {
    param([string]$Name, [string]$Fallback)
    $envFile = Join-Path $ProjectRoot '.env'
    if (-not (Test-Path $envFile)) { return $Fallback }
    $line = Select-String -Path $envFile -Pattern "^\s*$Name\s*=\s*(.*)$" | Select-Object -Last 1
    if (-not $line) { return $Fallback }
    $value = $line.Matches[0].Groups[1].Value.Trim().Trim('"').Trim("'")
    if ($value -eq '' -or $value -eq 'null') { return $Fallback }
    return $value
}

function Write-SupervisorLog {
    param([string]$Message)
    $log = Join-Path $ProjectRoot 'storage\logs\reverb-supervisor.log'
    "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')  $Message" | Out-File -FilePath $log -Append -Encoding utf8
}

if ($Uninstall) {
    if (Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue) {
        Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false
        Write-Output "Removed scheduled task '$TaskName'."
    } else {
        Write-Output "No scheduled task '$TaskName'."
    }
    return
}

$host_ = Read-EnvValue -Name 'REVERB_SERVER_HOST' -Fallback '0.0.0.0'
$port   = [int](Read-EnvValue -Name 'REVERB_SERVER_PORT' -Fallback '8080')

if ($Install) {
    if (-not $PhpPath) {
        $PhpPath = (Get-Command php.exe -ErrorAction SilentlyContinue).Source
        if (-not $PhpPath) { $PhpPath = 'C:\xampp\php\php.exe' }
    }
    # wscript + VBS, never php.exe: a console action dies with 0xC000013A when
    # whatever launched the task closes its console. The wrapper also refuses to
    # stack a second server onto an already-listening port.
    $wrapper = Join-Path $PSScriptRoot 'reverb-run.vbs'
    if (-not (Test-Path $wrapper)) { throw "missing $wrapper" }
    $action = New-ScheduledTaskAction -Execute 'C:\Windows\System32\wscript.exe' `
        -Argument "`"$wrapper`" $host_ $port" -WorkingDirectory $ProjectRoot
    # Only restart when the task is actually not running: RepeatInterval would
    # otherwise stack a second server onto the same port.
    $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries `
        -DontStopIfGoingOnBatteries -StartWhenAvailable -MultipleInstances IgnoreNew `
        -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1) `
        -ExecutionTimeLimit (New-TimeSpan -Seconds 0)
    $trigger = New-ScheduledTaskTrigger -AtLogOn
    # Register under the live account name. A bare $env:USERNAME can be frozen
    # into a SID that later stops resolving, and the task then fails with
    # 0x80070534 (ERROR_NO_SUCH_USER) while looking merely "not running".
    $identity = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
    Register-ScheduledTask -TaskName $TaskName -Action $action -Settings $settings `
        -Trigger $trigger -Description 'Atutu WebRTC signalling server (Laravel Reverb)' `
        -User $identity -RunLevel Limited -Force | Out-Null
    Start-ScheduledTask -TaskName $TaskName
    Write-Output "Registered and started '$TaskName' on ${host_}:$port as $identity."
    Write-Output 'Clients dial REVERB_PUBLIC_URL directly: Reverb serves its own TLS from REVERB_TLS_CERT / REVERB_TLS_KEY, so no Apache /app proxy is involved.'
    return
}

# Foreground supervision: relaunch after a crash, back off so a config error
# cannot spin the CPU.
if (-not $PhpPath) {
    $PhpPath = (Get-Command php.exe -ErrorAction SilentlyContinue).Source
    if (-not $PhpPath) { $PhpPath = 'C:\xampp\php\php.exe' }
}
Push-Location $ProjectRoot
try {
    $backoff = 5
    while ($true) {
        $existing = Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue
        if ($existing) {
            Write-SupervisorLog "port $port already served (PID $($existing[0].OwningProcess)); nothing to start"
            return
        }
        Write-SupervisorLog "starting reverb on ${host_}:$port"
        Write-Output "[$(Get-Date -Format 'HH:mm:ss')] reverb on ${host_}:$port"
        & $PhpPath artisan reverb:start --host=$host_ --port=$port 2>&1 |
            ForEach-Object { "$_" | Out-File -FilePath (Join-Path $ProjectRoot 'storage\logs\reverb.log') -Append -Encoding utf8 }
        $exitCode = $LASTEXITCODE
        Write-SupervisorLog "reverb exited with $exitCode; restarting in $backoff s"
        Start-Sleep -Seconds $backoff
        if ($backoff -lt 60) { $backoff = [Math]::Min(60, $backoff * 2) }

        $logFile = Join-Path $ProjectRoot 'storage\logs\reverb.log'
        if ((Test-Path $logFile) -and ((Get-Item $logFile).Length -gt $MaxLogBytes)) {
            Move-Item -Force $logFile "$logFile.1"
        }
    }
} finally {
    Pop-Location
}
