$ErrorActionPreference = 'Stop'
$log = 'C:\xampp\htdocs\Atutu\.tmp\firewall-fix.log'
function L($m) { Add-Content -Path $log -Value ('{0} {1}' -f (Get-Date -Format 'HH:mm:ss'), $m) }
$rule = 'Atutu dev LAN (Apache + Reverb)'

try {
    L '=== elevated run started ==='
    if (-not (Get-NetFirewallRule -DisplayName $rule -ErrorAction SilentlyContinue)) {
        throw "rule not found: $rule"
    }
    # The box's Wi-Fi address changed three times today (192.168.100.x ->
    # 192.168.1.x -> 10.93.239.x), so keep every private subnet seen rather than
    # widening the rule to Any on a machine that is not behind NAT.
    $subnets = @('10.93.239.0/24', '192.168.1.0/24', '192.168.100.0/24')
    Set-NetFirewallRule -DisplayName $rule -RemoteAddress $subnets
    L ("remote set to " + ($subnets -join ','))

    $r = Get-NetFirewallRule -DisplayName $rule
    $p = $r | Get-NetFirewallPortFilter
    $a = $r | Get-NetFirewallAddressFilter
    L ('enabled=' + $r.Enabled + ' dir=' + $r.Direction + ' action=' + $r.Action +
       ' profile=' + $r.Profile + ' proto=' + ($p.Protocol -join ',') +
       ' ports=' + ($p.LocalPort -join ',') + ' remote=' + ($a.RemoteAddress -join ','))
    L '=== completed ==='
}
catch {
    L ('FAILED: ' + $_.Exception.Message)
}
exit 0
