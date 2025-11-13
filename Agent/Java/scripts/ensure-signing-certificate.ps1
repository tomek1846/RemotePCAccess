param(
    [Parameter(Mandatory = $true)]
    [string]$CertificateDirectory,

    [Parameter(Mandatory = $true)]
    [string]$PfxPath,

    [Parameter(Mandatory = $true)]
    [string]$CerPath,

    [Parameter(Mandatory = $true)]
    [string]$Alias,

    [Parameter(Mandatory = $true)]
    [string]$StorePassword,

    [Parameter(Mandatory = $true)]
    [string]$DistinguishedName
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Ensure-Directory {
    param(
        [Parameter(Mandatory = $true)]
        [string]$Path
    )

    if (-not (Test-Path -LiteralPath $Path)) {
        New-Item -ItemType Directory -Path $Path | Out-Null
    }
}

function Ensure-CodeSigningCertificate {
    param(
        [Parameter(Mandatory = $true)]
        [string]$KeystorePath,

        [Parameter(Mandatory = $true)]
        [string]$CertificateAlias,

        [Parameter(Mandatory = $true)]
        [string]$CertificatePassword,

        [Parameter(Mandatory = $true)]
        [string]$DName
    )

    if (-not (Test-Path -LiteralPath $KeystorePath)) {
        & keytool -genkeypair `
            -keystore $KeystorePath `
            -storetype PKCS12 `
            -storepass $CertificatePassword `
            -keypass $CertificatePassword `
            -alias $CertificateAlias `
            -keyalg RSA `
            -keysize 4096 `
            -validity 3650 `
            -dname $DName | Out-Null
    }
}

function Ensure-CertificateExport {
    param(
        [Parameter(Mandatory = $true)]
        [string]$KeystorePath,

        [Parameter(Mandatory = $true)]
        [string]$CertificateAlias,

        [Parameter(Mandatory = $true)]
        [string]$CertificatePassword,

        [Parameter(Mandatory = $true)]
        [string]$ExportPath
    )

    if (-not (Test-Path -LiteralPath $ExportPath)) {
        & keytool -exportcert `
            -alias $CertificateAlias `
            -keystore $KeystorePath `
            -storetype PKCS12 `
            -storepass $CertificatePassword `
            -rfc `
            -file $ExportPath | Out-Null
    }
}

$certificateDirectory = $CertificateDirectory
Ensure-Directory -Path $certificateDirectory
$resolvedDirectory = Resolve-Path -LiteralPath $certificateDirectory
$pfxPath = Join-Path $resolvedDirectory.Path (Split-Path -Leaf -Path $PfxPath)
$cerPath = Join-Path $resolvedDirectory.Path (Split-Path -Leaf -Path $CerPath)

Ensure-CodeSigningCertificate `
    -KeystorePath $pfxPath `
    -CertificateAlias $Alias `
    -CertificatePassword $StorePassword `
    -DName $DistinguishedName

Ensure-CertificateExport `
    -KeystorePath $pfxPath `
    -CertificateAlias $Alias `
    -CertificatePassword $StorePassword `
    -ExportPath $cerPath
