Option Explicit

Dim url
url = Session.Property("LOGIN_URL")
If url = "" Then
    url = "https://remoteaccesor.tomekf1846.pl"
End If

Dim shell
On Error Resume Next
Set shell = CreateObject("WScript.Shell")
If Err.Number <> 0 Then
    Session.Message &H04000000, "Nie można otworzyć przeglądarki. Kod błędu: " & Err.Description
    Err.Clear
Else
    shell.Run url, 1, False
End If
On Error GoTo 0