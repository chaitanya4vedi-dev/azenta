[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$ConfigPath,
    [string]$PhpPath = 'php',
    [switch]$Upload
)

$ErrorActionPreference = 'Stop'
$config = (Resolve-Path -LiteralPath $ConfigPath).ProviderPath
$php = (Get-Command $PhpPath -CommandType Application).Source
$connector = Join-Path $PSScriptRoot 'tally-workstation.php'
$options = @()
$phpDirectory = Split-Path -Parent $php
$extensionDirectory = Join-Path $phpDirectory 'ext'
if ($Upload -and (Test-Path -LiteralPath (Join-Path $extensionDirectory 'php_openssl.dll'))) {
    $modules = & $php -m
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
    if ($modules -notcontains 'openssl') {
        $options = @('-d', "extension_dir=$extensionDirectory", '-d', 'extension=openssl')
    }
}

$arguments = @($connector)
if (!$Upload) { $arguments += '--preview' }
$arguments += $config
& $php @options @arguments
exit $LASTEXITCODE
