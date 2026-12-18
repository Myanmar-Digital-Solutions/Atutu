' Launches the Laravel scheduler without a console window. Point the Windows
' Task Scheduler entry (every minute) at this file, not at php.exe directly.
' Skips while a `php artisan schedule:work` loop is already running so the
' schedule never fires twice in the same minute.
Dim wmi, proc
Set wmi = GetObject("winmgmts:\\.\root\cimv2")
For Each proc In wmi.ExecQuery("SELECT CommandLine FROM Win32_Process WHERE Name = 'php.exe'")
    If Not IsNull(proc.CommandLine) Then
        If InStr(proc.CommandLine, "artisan schedule:work") > 0 Then WScript.Quit 0
    End If
Next
Dim code
code = CreateObject("WScript.Shell").Run("""C:\xampp\php\php.exe"" C:\xampp\htdocs\Atutu\artisan schedule:run", 0, True)
WScript.Quit code
