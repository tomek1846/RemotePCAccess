param(
    [Parameter(Mandatory = $true)]
    [string]$FilePath,

    [Parameter(Mandatory = $true)]
    [string]$PfxPath,

    [Parameter(Mandatory = $true)]
    [string]$Password,

    [Parameter(Mandatory = $true)]
    [string]$TimestampUrl,

    [Parameter(Mandatory = $true)]
    [string]$Alias,

    [string]$SignToolExecutable = 'signtool',

    [string]$JarSignerExecutable = 'jarsigner',

    [switch]$Optional
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Invoke-SignTool {
    param(
        [Parameter(Mandatory = $true)]
        [System.Management.Automation.PathInfo]$TargetPath
    )

    & $SignToolExecutable `
        sign `
        /f $PfxPath `
        /p $Password `
        /tr $TimestampUrl `
        /td SHA256 `
        /fd SHA256 `
        $TargetPath.Path | Out-Null
}

$resolvedFilePath = Resolve-Path -LiteralPath $FilePath -ErrorAction SilentlyContinue

if (-not $resolvedFilePath) {
    if ($Optional.IsPresent) {
        Write-Host "Skipping optional signing target because it does not exist: $FilePath"
        return
    }

    throw "Signing target not found: $FilePath"
}

$extension = [System.IO.Path]::GetExtension($resolvedFilePath.Path).ToLowerInvariant()

switch ($extension) {
    '.jar' {
        & $JarSignerExecutable `
            -keystore $PfxPath `
            -storetype PKCS12 `
            -storepass $Password `
            -keypass $Password `
            -tsa $TimestampUrl `
            $resolvedFilePath.Path `
            $Alias | Out-Null
    }
    '.exe' { Invoke-SignTool $resolvedFilePath }
    '.dll' { Invoke-SignTool $resolvedFilePath }
    '.msi' { Invoke-SignTool $resolvedFilePath }
    default { throw "Unsupported file extension for signing: $extension" }
}
