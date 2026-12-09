[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$ConfigPath,
    [string]$PhpPath = 'php',
    [ValidateRange(5,1440)][int]$IntervalMinutes = 15
)

$ErrorActionPreference = 'Stop'
$config = (Resolve-Path -LiteralPath $ConfigPath).ProviderPath
$php = (Get-Command $PhpPath -CommandType Application).Source
$sync = Join-Path $PSScriptRoot 'Sync-AzentaTally.ps1'
& $sync -ConfigPath $config -PhpPath $php
if ($LASTEXITCODE -ne 0) { throw 'Tally preview failed. The schedule was not installed.' }

$identity = [Security.Principal.WindowsIdentity]::GetCurrent().Name
$sha = [Security.Cryptography.SHA256]::Create()
try {
    $bytes = [Text.Encoding]::UTF8.GetBytes($config.ToUpperInvariant())
    $name = 'Azenta Tally - ' + ([BitConverter]::ToString($sha.ComputeHash($bytes))).Replace('-', '').Substring(0, 16)
} finally { $sha.Dispose() }

# Keep credentials inside the private configuration.
$action = New-ScheduledTaskAction -Execute "$PSHOME\powershell.exe" -WorkingDirectory $PSScriptRoot -Argument (
    '-NoProfile -NonInteractive -File "{0}" -ConfigPath "{1}" -PhpPath "{2}" -Upload' -f $sync, $config, $php
)
$interval = New-TimeSpan -Minutes $IntervalMinutes
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval $interval
$principal = New-ScheduledTaskPrincipal -UserId $identity -LogonType Interactive -RunLevel Limited
$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Minutes 30)
Register-ScheduledTask -TaskName $name -Description 'Sync one Tally company into Azenta while Tally is open.' -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null
Write-Output "$name will sync every $IntervalMinutes minutes while $identity is signed in and Tally is open."
