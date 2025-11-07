Option Explicit

Function ReadRegistryValue(path)
  On Error Resume Next
  Dim shell, value
  Set shell = CreateObject("WScript.Shell")
  value = shell.RegRead(path)
  If Err.Number <> 0 Then
    value = ""
    Err.Clear
  End If
  Set shell = Nothing
  On Error GoTo 0
  ReadRegistryValue = value
End Function

Function NormalizeJavaVersion(rawVersion)
  Dim versionString
  versionString = Trim(rawVersion)
  If versionString = "" Then
    NormalizeJavaVersion = ""
    Exit Function
  End If

  If InStr(versionString, "+") > 0 Then
    versionString = Left(versionString, InStr(versionString, "+") - 1)
  End If

  NormalizeJavaVersion = versionString
End Function

Function CompareVersions(versionA, versionB)
  Dim partsA, partsB, maxParts, i, partA, partB
  partsA = Split(versionA, ".")
  partsB = Split(versionB, ".")

  If UBound(partsA) > UBound(partsB) Then
    maxParts = UBound(partsA)
  Else
    maxParts = UBound(partsB)
  End If

  For i = 0 To maxParts
    If i > UBound(partsA) Then
      partA = 0
    Else
      partA = CLng(Val(partsA(i)))
    End If

    If i > UBound(partsB) Then
      partB = 0
    Else
      partB = CLng(Val(partsB(i)))
    End If

    If partA > partB Then
      CompareVersions = 1
      Exit Function
    ElseIf partA < partB Then
      CompareVersions = -1
      Exit Function
    End If
  Next

  CompareVersions = 0
End Function

Function DetectJavaVersion()
  Dim registryRoots, i, currentVersion, bestVersion
  registryRoots = Array( _
    "HKLM\\SOFTWARE\\JavaSoft\\JDK\\CurrentVersion", _
    "HKLM\\SOFTWARE\\JavaSoft\\JRE\\CurrentVersion", _
    "HKLM\\SOFTWARE\\WOW6432Node\\JavaSoft\\JDK\\CurrentVersion", _
    "HKLM\\SOFTWARE\\WOW6432Node\\JavaSoft\\JRE\\CurrentVersion", _
    "HKLM\\SOFTWARE\\Eclipse Foundation\\JDK\\CurrentVersion", _
    "HKLM\\SOFTWARE\\WOW6432Node\\Eclipse Foundation\\JDK\\CurrentVersion" _
  )

  bestVersion = ""

  For i = LBound(registryRoots) To UBound(registryRoots)
    currentVersion = NormalizeJavaVersion(ReadRegistryValue(registryRoots(i)))
    If currentVersion <> "" Then
      If bestVersion = "" Then
        bestVersion = currentVersion
      ElseIf CompareVersions(currentVersion, bestVersion) > 0 Then
        bestVersion = currentVersion
      End If
    End If
  Next

  DetectJavaVersion = bestVersion
End Function

Function ResolveOsName(versionCode)
  Dim numericValue
  numericValue = CLng(Val(versionCode))

  Select Case numericValue
    Case 501
      ResolveOsName = "Windows XP"
    Case 600
      ResolveOsName = "Windows Vista"
    Case 601
      ResolveOsName = "Windows 7"
    Case 602
      ResolveOsName = "Windows 8"
    Case 603
      ResolveOsName = "Windows 8.1"
    Case 1000
      ResolveOsName = "Windows 10"
    Case 1001
      ResolveOsName = "Windows 11"
    Case Else
      ResolveOsName = "Windows"
  End Select
End Function

Function FormatOsVersion(versionCode, servicePackLevel)
  Dim numericValue, major, minor, formatted
  numericValue = CLng(Val(versionCode))

  If numericValue = 0 Then
    FormatOsVersion = ""
    Exit Function
  End If

  major = numericValue \ 100
  minor = numericValue Mod 100

  formatted = CStr(major) & "." & CStr(minor)

  If numericValue = 601 And servicePackLevel > 0 Then
    formatted = formatted & " SP" & CStr(servicePackLevel)
  End If

  FormatOsVersion = formatted
End Function

Function FormatMessage(template, placeholder, value)
  FormatMessage = Replace(template, placeholder, value)
End Function

Function FormatMessage2(template, placeholder1, value1, placeholder2, value2)
  Dim temp
  temp = Replace(template, placeholder1, value1)
  FormatMessage2 = Replace(temp, placeholder2, value2)
End Function

Sub EvaluateCompatibility()
  Dim minJavaVersion
  minJavaVersion = "17"

  Dim detectedJavaVersion
  detectedJavaVersion = DetectJavaVersion()

  Dim javaCompatible
  javaCompatible = "0"

  Dim javaStatusText
  javaStatusText = Session.Property("LANG_COMPAT_STATUS_PENDING")

  If detectedJavaVersion <> "" Then
    If CompareVersions(detectedJavaVersion, minJavaVersion) >= 0 Then
      javaCompatible = "1"
      javaStatusText = FormatMessage(Session.Property("LANG_COMPAT_JAVA_OK"), "[VERSION]", detectedJavaVersion)
    Else
      javaStatusText = FormatMessage2(Session.Property("LANG_COMPAT_JAVA_OUTDATED"), "[VERSION]", detectedJavaVersion, "[MIN_VERSION]", minJavaVersion)
    End If
  Else
    javaStatusText = Session.Property("LANG_COMPAT_JAVA_MISSING")
  End If

  Session.Property("JAVA_DETECTED_VERSION") = detectedJavaVersion
  Session.Property("JAVA_COMPATIBLE") = javaCompatible
  Session.Property("JAVA_STATUS_TEXT") = javaStatusText

  Dim versionNt, servicePack, osCompatible, osStatusText, osName, osVersionDisplay
  versionNt = Session.Property("VersionNT")
  servicePack = CLng(Val(Session.Property("ServicePackLevel")))
  osName = ResolveOsName(versionNt)
  osVersionDisplay = FormatOsVersion(versionNt, servicePack)

  osCompatible = "0"
  osStatusText = Session.Property("LANG_COMPAT_STATUS_PENDING")

  If versionNt = "" Then
    osStatusText = Session.Property("LANG_COMPAT_OS_UNKNOWN")
  Else
    If CLng(Val(versionNt)) > 601 Then
      osCompatible = "1"
      osStatusText = FormatMessage2(Session.Property("LANG_COMPAT_OS_OK"), "[OS_NAME]", osName, "[OS_VERSION]", osVersionDisplay)
    ElseIf CLng(Val(versionNt)) = 601 Then
      If servicePack >= 1 Then
        osCompatible = "1"
        osStatusText = FormatMessage2(Session.Property("LANG_COMPAT_OS_OK"), "[OS_NAME]", osName, "[OS_VERSION]", osVersionDisplay)
      Else
        osStatusText = FormatMessage2(Session.Property("LANG_COMPAT_OS_OLD"), "[OS_NAME]", osName, "[OS_VERSION]", osVersionDisplay)
      End If
    Else
      osStatusText = FormatMessage2(Session.Property("LANG_COMPAT_OS_OLD"), "[OS_NAME]", osName, "[OS_VERSION]", osVersionDisplay)
    End If
  End If

  Session.Property("OS_COMPATIBLE") = osCompatible
  Session.Property("OS_STATUS_TEXT") = osStatusText
End Sub

EvaluateCompatibility
