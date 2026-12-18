$ErrorActionPreference = 'Stop'
$log = 'C:\xampp\htdocs\Atutu\.tmp\reverb-task.log'
function L($m) { Add-Content -Path $log -Value ('{0} {1}' -f (Get-Date -Format 'HH:mm:ss'), $m) }
$name = 'Atutu Reverb'

try {
    L '=== elevated run started ==='
    & 'C:\xampp\htdocs\Atutu\scripts\ops\reverb-service.ps1' -Install
    Start-Sleep -Seconds 10

    $task = Get-ScheduledTask -TaskName $name
    $info = $task | Get-ScheduledTaskInfo
    L ('state={0} last={1} result={2} user={3} logon={4}' -f $info.State, $info.LastRunTime, `
        $info.LastTaskResult, $task.Principal.UserId, $task.Principal.LogonType)
    L ('action=' + $task.Actions[0].Execute + ' ' + $task.Actions[0].Arguments)

    $listener = Get-NetTCPConnection -LocalPort 8080 -State Listen -ErrorAction SilentlyContinue
    if ($listener) { L ('listening 0.0.0.0:8080 pid=' + $listener[0].OwningProcess) } else { L 'NOT listening on 8080' }
    L '=== completed ==='
}
catch {
    L ('FAILED: ' + $_.Exception.Message)
}
exit 0
