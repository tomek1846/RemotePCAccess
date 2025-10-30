[CmdletBinding()]
param()

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Get-RequiredTool {
    param(
        [Parameter(Mandatory = $true)][string]$Name
    )

    $command = Get-Command $Name -ErrorAction SilentlyContinue
    if (-not $command) {
        throw "Nie znaleziono narzędzia '$Name'. Zainstaluj WiX Toolset i upewnij się, że polecenie '$Name' jest dostępne w PATH."
    }
    return $command.Path
}

$projectRoot = Split-Path -Parent $PSScriptRoot
$pomPath = Join-Path $projectRoot 'pom.xml'
if (-not (Test-Path $pomPath)) {
    throw "Nie można odnaleźć pliku pom.xml. Uruchom skrypt z katalogu Agent/Java/msi."
}

[xml]$pom = Get-Content $pomPath
$version = $pom.project.version
if (-not $version) {
    throw "Nie udało się odczytać wersji projektu z pom.xml."
}

$targetDir = Join-Path $projectRoot 'target'
$payloadDir = Join-Path $targetDir 'msi/payload'
if (-not (Test-Path $payloadDir)) {
    throw "Nie znaleziono katalogu payload. Uruchom najpierw polecenie 'mvn clean package', aby przygotować pliki instalacyjne."
}

$candle = Get-RequiredTool -Name 'candle.exe'
$light = Get-RequiredTool -Name 'light.exe'

$wixSource = Join-Path $projectRoot 'src/main/wix/RemoteAccesorInstaller.wxs'
if (-not (Test-Path $wixSource)) {
    throw "Nie znaleziono pliku źródłowego WiX: $wixSource"
}

$licensePath = Join-Path $projectRoot 'src/main/wix/license-pl.rtf'
$panelExe = Join-Path $payloadDir ('Panel/RemoteAccesor-Panel-{0}.exe' -f $version)
$panelJar = Join-Path $payloadDir ('Panel/RemoteAccesor-Panel-{0}.jar' -f $version)
$agentExe = Join-Path $payloadDir ('Agent/RemoteAccesor-Agent-{0}.exe' -f $version)
$agentJar = Join-Path $payloadDir ('Agent/RemoteAccesor-Agent-{0}.jar' -f $version)
$iconPath = Join-Path $payloadDir 'icon.ico'

$panelExeName = Split-Path $panelExe -Leaf
$agentExeName = Split-Path $agentExe -Leaf

$requiredFiles = @($panelExe, $panelJar, $agentExe, $agentJar, $iconPath)
foreach ($file in $requiredFiles) {
    if (-not (Test-Path $file)) {
        throw "Brakuje pliku wymagane do budowy MSI: $file"
    }
}

$msiWorkDir = Join-Path $targetDir 'msi'
$wixobjPath = Join-Path $msiWorkDir 'RemoteAccesorInstaller.wixobj'
$msiOutputDir = Join-Path $targetDir 'msi/out'
if (-not (Test-Path $msiOutputDir)) {
    New-Item -ItemType Directory -Path $msiOutputDir | Out-Null
}

$candleArgs = @(
    "-dProductVersion=$version",
    "-dPanelExecutable=\"$panelExe\"",
    "-dPanelJar=\"$panelJar\"",
    "-dAgentExecutable=\"$agentExe\"",
    "-dAgentJar=\"$agentJar\"",
    "-dRemoteAccesorIcon=\"$iconPath\"",
    "-dLicenseRtf=\"$licensePath\"",
    "-dPanelExecutableName=$panelExeName",
    "-dAgentExecutableName=$agentExeName",
    '-ext', 'WixUIExtension',
    '-out', $msiWorkDir + '\\',
    $wixSource
)

Write-Host "[1/2] Kompilowanie pliku WiX..."
& $candle @candleArgs

$msiFileName = "RemoteAccesor-ALL-$version.msi"
$msiPath = Join-Path $msiOutputDir $msiFileName
$lightArgs = @(
    '-ext', 'WixUIExtension',
    $wixobjPath,
    '-out', $msiPath
)

Write-Host "[2/2] Budowanie pakietu MSI..."
& $light @lightArgs

Write-Host "Gotowe. Utworzono instalator:" -ForegroundColor Green
Write-Host "    $msiPath"

$solutionRoot = Split-Path $projectRoot -Parent
$distributionRoot = Join-Path $solutionRoot 'Agents'
$windowsOutputDir = Join-Path $distributionRoot 'WINDOWS'
if (-not (Test-Path $windowsOutputDir)) {
    New-Item -ItemType Directory -Path $windowsOutputDir | Out-Null
}

$finalMsiPath = Join-Path $windowsOutputDir $msiFileName
Copy-Item -Path $msiPath -Destination $finalMsiPath -Force

Write-Host "Installer skopiowany do katalogu dystrybucji:" -ForegroundColor Green
Write-Host "    $finalMsiPath"
