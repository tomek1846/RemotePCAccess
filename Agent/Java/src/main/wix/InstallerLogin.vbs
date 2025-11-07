Option Explicit

Const MSI_MESSAGE_TYPE_ERROR = &H01000000

Function ResolveApiBase()
  Dim base
  base = Trim(Session.Property("INSTALLER_API_BASE_URL"))
  If base = "" Then
    base = "https://remoteaccesor.com/API/Instalator"
  End If
  ResolveApiBase = base
End Function

Function EnsureTrailingSlash(value)
  If Right(value, 1) = "/" Then
    EnsureTrailingSlash = value
  Else
    EnsureTrailingSlash = value & "/"
  End If
End Function

Function JsonEscape(value)
  Dim i, ch, result
  result = ""
  For i = 1 To Len(value)
    ch = Mid(value, i, 1)
    Select Case ch
      Case "\""
        result = result & "\\\""
      Case "\\"
        result = result & "\\\\"
      Case "/"
        result = result & "\/"
      Case Chr(8)
        result = result & "\\b"
      Case Chr(9)
        result = result & "\\t"
      Case Chr(10)
        result = result & "\\n"
      Case Chr(12)
        result = result & "\\f"
      Case Chr(13)
        result = result & "\\r"
      Case Else
        If AscW(ch) < 32 Then
          result = result & "\\u" & Right("000" & Hex(AscW(ch)), 4)
        Else
          result = result & ch
        End If
    End Select
  Next
  JsonEscape = result
End Function

Sub ShowError(message)
  Dim text
  text = Trim(message)
  If text = "" Then
    text = "Wystąpił nieoczekiwany błąd podczas łączenia z kontem RemoteAccesor."
  End If
  Session.Message MSI_MESSAGE_TYPE_ERROR, text
End Sub

Function HttpStatus(request)
  On Error Resume Next
  HttpStatus = request.Status
  If Err.Number <> 0 Then
    HttpStatus = 0
    Err.Clear
  End If
  On Error GoTo 0
End Function

Function HttpHeader(request, name)
  On Error Resume Next
  Dim value
  value = request.GetResponseHeader(name)
  If Err.Number <> 0 Then
    value = ""
    Err.Clear
  End If
  On Error GoTo 0
  HttpHeader = Trim(value)
End Function

Function PerformHttpPost(url, body)
  Dim request
  On Error Resume Next
  Set request = CreateObject("WinHttp.WinHttpRequest.5.1")
  If Err.Number <> 0 Then
    Err.Clear
    Set request = CreateObject("MSXML2.ServerXMLHTTP.6.0")
  End If
  If Err.Number <> 0 Then
    Err.Clear
    Set request = CreateObject("MSXML2.XMLHTTP")
  End If
  If Err.Number <> 0 Then
    Dim initializationError
    initializationError = Err.Description
    Err.Clear
    On Error GoTo 0
    ShowError "Nie można przygotować połączenia HTTP: " & initializationError
    Err.Raise 1720, "InstallerLogin", "HTTP client unavailable"
  End If
  On Error GoTo 0

  request.Open "POST", url, False
  request.SetRequestHeader "Content-Type", "application/json"
  request.SetRequestHeader "Accept", "application/json"
  request.SetRequestHeader "User-Agent", "RemoteAccesor-Installer"

  On Error Resume Next
  request.Send body
  If Err.Number <> 0 Then
    Dim sendError
    sendError = Err.Description
    Err.Clear
    On Error GoTo 0
    ShowError "Nie udało się połączyć z serwerem: " & sendError
    Err.Raise 1720, "InstallerLogin", sendError
  End If
  On Error GoTo 0

  Set PerformHttpPost = request
End Function

Sub ResetLoginState()
  Session.Property("APP_LOGIN_TOKEN") = ""
  Session.Property("LOGIN_TWO_FACTOR_REQUIRED") = "0"
  Session.Property("TWO_FACTOR_CHALLENGE") = ""
  Session.Property("TWO_FACTOR_CODE") = ""
  Session.Property("TWO_FACTOR_PROMPT") = Session.Property("LANG_TWO_FACTOR_DESCRIPTION")
End Sub

Function ComposeTwoFactorPrompt(display)
  Dim base, trimmed
  base = Session.Property("LANG_TWO_FACTOR_DESCRIPTION")
  trimmed = Trim(display)
  If trimmed = "" Then
    ComposeTwoFactorPrompt = base
  Else
    ComposeTwoFactorPrompt = base & " (" & trimmed & ")"
  End If
End Function

Sub HandleCodeLogin()
  Dim code
  code = Trim(Session.Property("LOGIN_CODE"))
  If code = "" Then
    ShowError Session.Property("LANG_ACCOUNT_CODE_ERROR")
    Err.Raise 1722, "InstallerLogin", "Missing login code"
    Exit Sub
  End If

  Dim payload
  payload = "{""id":""" & JsonEscape(code) & """,""client":""installer"",""method":""code""}"

  Dim baseUrl, url, request, status, token, message
  baseUrl = EnsureTrailingSlash(ResolveApiBase())
  url = baseUrl & "loginkey.php"
  Set request = PerformHttpPost(url, payload)
  status = HttpStatus(request)
  If status = 200 Then
    token = HttpHeader(request, "X-RemoteAccesor-App-Login")
    If token = "" Then
      message = "Serwer nie zwrócił identyfikatora logowania."
      ShowError message
      Err.Raise 1722, "InstallerLogin", "Missing login token"
      Exit Sub
    End If
    Session.Property("APP_LOGIN_TOKEN") = token
    Session.Property("LOGIN_TWO_FACTOR_REQUIRED") = "0"
  Else
    message = HttpHeader(request, "X-RemoteAccesor-Message")
    If message = "" Then
      message = request.ResponseText
    End If
    If message = "" Then
      message = "Nie udało się zweryfikować kodu logowania (HTTP " & CStr(status) & ")."
    End If
    ShowError message
    Err.Raise 1722, "InstallerLogin", "Login code verification failed"
  End If
End Sub

Sub HandlePasswordLogin()
  Dim identifier, password
  identifier = Trim(Session.Property("LOGIN_IDENTIFIER"))
  password = Session.Property("LOGIN_PASSWORD")

  If identifier = "" Then
    ShowError Session.Property("LANG_ACCOUNT_IDENTIFIER_ERROR")
    Err.Raise 1722, "InstallerLogin", "Missing identifier"
    Exit Sub
  End If

  If password = "" Then
    ShowError Session.Property("LANG_ACCOUNT_PASSWORD_ERROR")
    Err.Raise 1722, "InstallerLogin", "Missing password"
    Exit Sub
  End If

  Dim payload
  payload = "{""identifier":""" & JsonEscape(identifier) & """,""password":""" & JsonEscape(password) & """,""client":""installer""}"

  Dim baseUrl, url, request, status, token, message, challenge, display
  baseUrl = EnsureTrailingSlash(ResolveApiBase())
  url = baseUrl & "login_password.php"
  Set request = PerformHttpPost(url, payload)
  status = HttpStatus(request)
  If status = 200 Then
    token = HttpHeader(request, "X-RemoteAccesor-App-Login")
    If token = "" Then
      message = "Serwer nie zwrócił identyfikatora logowania."
      ShowError message
      Err.Raise 1722, "InstallerLogin", "Missing login token"
      Exit Sub
    End If
    Session.Property("APP_LOGIN_TOKEN") = token
    Session.Property("LOGIN_TWO_FACTOR_REQUIRED") = "0"
  ElseIf status = 202 Then
    challenge = HttpHeader(request, "X-RemoteAccesor-Challenge")
    If challenge = "" Then
      message = "Serwer nie zwrócił tokenu weryfikacyjnego 2FA."
      ShowError message
      Err.Raise 1722, "InstallerLogin", "Missing two-factor challenge"
      Exit Sub
    End If
    display = HttpHeader(request, "X-RemoteAccesor-Display")
    Session.Property("TWO_FACTOR_CHALLENGE") = challenge
    Session.Property("LOGIN_TWO_FACTOR_REQUIRED") = "1"
    Session.Property("TWO_FACTOR_PROMPT") = ComposeTwoFactorPrompt(display)
    Session.Property("TWO_FACTOR_CODE") = ""
  Else
    message = HttpHeader(request, "X-RemoteAccesor-Message")
    If message = "" Then
      message = request.ResponseText
    End If
    If message = "" Then
      message = "Nie udało się zalogować (HTTP " & CStr(status) & ")."
    End If
    ShowError message
    Err.Raise 1722, "InstallerLogin", "Password login failed"
  End If
End Sub

Sub ValidateInstallerLogin()
  On Error GoTo LoginError
  ResetLoginState
  Dim method
  method = Trim(Session.Property("AUTH_METHOD"))
  If method = "" Then
    method = "Code"
  End If

  If method = "Code" Then
    HandleCodeLogin
  ElseIf method = "Password" Then
    HandlePasswordLogin
  Else
    ShowError "Wybierz metodę logowania."
    Err.Raise 1722, "InstallerLogin", "Unsupported login method"
  End If
  Exit Sub

LoginError:
  Err.Raise Err.Number, Err.Source, Err.Description
End Sub

Sub CompleteInstallerTwoFactor()
  On Error GoTo TwoFactorError
  Dim challenge, code
  challenge = Trim(Session.Property("TWO_FACTOR_CHALLENGE"))
  If challenge = "" Then
    ShowError "Brak aktywnej weryfikacji dwuetapowej."
    Err.Raise 1722, "InstallerLogin", "Missing challenge"
    Exit Sub
  End If

  code = Trim(Session.Property("TWO_FACTOR_CODE"))
  If code = "" Then
    ShowError Session.Property("LANG_TWO_FACTOR_ERROR")
    Err.Raise 1722, "InstallerLogin", "Missing two-factor code"
    Exit Sub
  End If

  Dim payload
  payload = "{""challenge":""" & JsonEscape(challenge) & """,""code":""" & JsonEscape(code) & """,""client":""installer""}"

  Dim baseUrl, url, request, status, token, message
  baseUrl = EnsureTrailingSlash(ResolveApiBase())
  url = baseUrl & "verify_two_factor.php"
  Set request = PerformHttpPost(url, payload)
  status = HttpStatus(request)
  If status = 200 Then
    token = HttpHeader(request, "X-RemoteAccesor-App-Login")
    If token = "" Then
      message = "Serwer nie zwrócił identyfikatora logowania."
      ShowError message
      Err.Raise 1722, "InstallerLogin", "Missing login token"
      Exit Sub
    End If
    Session.Property("APP_LOGIN_TOKEN") = token
    Session.Property("LOGIN_TWO_FACTOR_REQUIRED") = "0"
    Session.Property("TWO_FACTOR_CHALLENGE") = ""
    Session.Property("TWO_FACTOR_CODE") = ""
  Else
    message = HttpHeader(request, "X-RemoteAccesor-Message")
    If message = "" Then
      message = request.ResponseText
    End If
    If message = "" Then
      message = "Nie udało się zweryfikować kodu 2FA (HTTP " & CStr(status) & ")."
    End If
    ShowError message
    Err.Raise 1722, "InstallerLogin", "Two-factor verification failed"
  End If
  Exit Sub

TwoFactorError:
  Err.Raise Err.Number, Err.Source, Err.Description
End Sub
