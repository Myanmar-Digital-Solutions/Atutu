' Launches Laravel Reverb without a console window. Point the Windows Task
' Scheduler entry ("Atutu Reverb") at this file, not at php.exe directly:
' when the action is php.exe, Task Scheduler attaches it to whichever console
' launched the task and the server dies with a 0xC000013A (STATUS_CONTROL_C_EXIT)
' as soon as that console closes. wscript.exe owns no such console.
'
' Host and port come from reverb-service.ps1, which reads them from .env, so the
' listener cannot drift away from what the API tells clients to dial. Reverb
' reads REVERB_TLS_* in .env for its own TLS, so no reverse proxy is needed.
Dim host_, port_
host_ = "0.0.0.0"
port_ = "8080"
If WScript.Arguments.Count > 0 Then host_ = WScript.Arguments(0)
If WScript.Arguments.Count > 1 Then port_ = WScript.Arguments(1)

Dim wmi, proc
Set wmi = GetObject("winmgmts:\\.\root\cimv2")
For Each proc In wmi.ExecQuery("SELECT CommandLine FROM Win32_Process WHERE Name = 'php.exe'")
    If Not IsNull(proc.CommandLine) Then
        If InStr(proc.CommandLine, "artisan reverb:start") > 0 Then WScript.Quit 0
    End If
Next
Dim code
code = CreateObject("WScript.Shell").Run("""C:\xampp\php\php.exe"" C:\xampp\htdocs\Atutu\artisan reverb:start --host=" & host_ & " --port=" & port_, 0, True)
WScript.Quit code
