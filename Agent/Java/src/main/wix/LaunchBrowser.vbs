Option Explicit

Dim target
target = Session.Property("WIXSHELLEXECTARGET")
If target = "" Then
    target = Session.Property("LOGIN_URL")
End If
If target = "" Then
    target = "https://remoteaccesor.tomekf1846.pl"
End If

Dim shell
On Error Resume Next
Set shell = CreateObject("WScript.Shell")
If Err.Number <> 0 Then
    Session.Message &H04000000, "Nie można otworzyć przeglądarki. Kod błędu: " & Err.Description
    Err.Clear
Else
    shell.Run target, 1, False
End If
On Error GoTo 0