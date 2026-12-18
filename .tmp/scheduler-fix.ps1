$ErrorActionPreference = 'Stop'
$log = 'C:\xampp\htdocs\Atutu\.tmp\scheduler-fix.log'
function L($m) { Add-Content -Path $log -Value ('{0} {1}' -f (Get-Date -Format 'HH:mm:ss'), $m) }
$name = 'Atutu Laravel Scheduler'

try {
    L '=== elevated run started ==='

    # Validate everything BEFORE touching the task, so a failure never leaves the box without a schedule.
    foreach ($p in @('C:\xampp\php\php.exe', 'C:\xampp\htdocs\Atutu\artisan', 'C:\xampp\htdocs\Atutu\scripts\schedule-run.vbs', 'C:\Windows\System32\wscript.exe')) {
        if (-not (Test-Path -LiteralPath $p)) { throw "missing prerequisite: $p" }
        L "prerequisite ok: $p"
    }

    # The broken entry ran under a stale SID (Last Result 0x80070534 = ERROR_NO_SUCH_USER),
    # and its repetition had Duration PT10M, so it expired. Resolve the live identity instead.
    $user = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
    L "registering as: $user"

    if (Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue) {
        Unregister-ScheduledTask -TaskName $name -Confirm:$false
        L 'removed stale task'
    }

    $action = New-ScheduledTaskAction -Execute 'C:\Windows\System32\wscript.exe' -Argument 'C:\xampp\htdocs\Atutu\scripts\schedule-run.vbs'
    $trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddSeconds(15) -RepetitionInterval (New-TimeSpan -Minutes 1)
    $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 50)
    $principal = New-ScheduledTaskPrincipal -UserId $user -LogonType Interactive -RunLevel Limited

    Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Settings $settings -Principal $principal | Out-Null
    L 'registered (InteractiveToken, repeats every 1 minute, no stored password)'

    Start-ScheduledTask -TaskName $name
    Start-Sleep -Seconds 30

    $info = Get-ScheduledTask -TaskName $name | Get-ScheduledTaskInfo
    L ('last run={0} result={1} next={2} state={3}' -f $info.LastRunTime, ('0x{0:X8}' -f [int]$info.LastTaskResult), $info.NextRunTime, $info.State)

    $xml = (Get-ScheduledTask -TaskName $name | Export-ScheduledTask)
    foreach ($line in ($xml -split "`n")) {
        if ($line -match 'UserId|LogonType|<Duration>|<Interval>|<Command>') { L ('xml: ' + $line.Trim()) }
    }
    L '=== completed ==='
}
catch {
    L ('FAILED: ' + $_.Exception.Message)
}
exit 0
