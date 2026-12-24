#requires -Version 5.1
<#
.SYNOPSIS
    Установка агента HostMonitor на Windows.

.DESCRIPTION
    Копирует агент из репозитория в ProgramData, создаёт отдельный venv,
    ставит зависимости, пишет node.conf, скрипты запуска и ярлык автозапуска.
    Агент запускается в фоне и виден на карте сети как обычная нода.

.EXAMPLE
    .\scripts\install_agent_windows.ps1 -MasterUrl https://hostmonitor.example -NodeName WIN-PC -NodeToken "<token>"
#>
param(
    [Parameter(Mandatory = $true)][string]$MasterUrl,
    [Parameter(Mandatory = $true)][string]$NodeName,
    [Parameter(Mandatory = $true)][string]$NodeToken,
    [string]$InstallDir = (Join-Path $env:ProgramData 'HostMonitor'),
    [int]$CollectInterval = 60,
    [switch]$NoAutostart,
    [switch]$SkipStart
)

$ErrorActionPreference = 'Stop'

$repoRoot = Split-Path -Parent $PSScriptRoot
$sourceAgent = Join-Path $repoRoot 'agent'
if (-not (Test-Path (Join-Path $sourceAgent 'main.py'))) {
    throw "Не найден исходный каталог агента: $sourceAgent"
}

$agentDir = Join-Path $InstallDir 'agent'
$venvDir = Join-Path $InstallDir '.venv'
$pythonExe = Join-Path $venvDir 'Scripts\python.exe'
$logPath = Join-Path $InstallDir 'agent.log'
$startBat = Join-Path $InstallDir 'start-agent.bat'
$startVbs = Join-Path $InstallDir 'start-agent-hidden.vbs'

New-Item -ItemType Directory -Force -Path $agentDir | Out-Null

# Исходники агента (node.conf пишем заново ниже).
Copy-Item (Join-Path $sourceAgent '*') $agentDir -Recurse -Force

function Resolve-BasePython {
    $uv = Get-Command uv -ErrorAction SilentlyContinue
    if ($uv) {
        $env:UV_PYTHON_PREFERENCE = 'only-managed'
        $found = & $uv.Source python find 3.12 2>$null
        if (-not $found) {
            & $uv.Source python install 3.12 | Out-Null
            $found = & $uv.Source python find 3.12 2>$null
        }
        if ($found) { return @{ Kind = 'uv'; Path = ($found | Select-Object -Last 1).Trim() } }
    }
    foreach ($cand in @('py', 'python', 'python3')) {
        $cmd = Get-Command $cand -ErrorAction SilentlyContinue
        if ($cmd) { return @{ Kind = $cand; Path = $cmd.Source } }
    }
    throw 'Не найден Python 3.12. Установите Python или uv (https://docs.astral.sh/uv/).'
}

$base = Resolve-BasePython
if (-not (Test-Path $pythonExe)) {
    if ($base.Kind -eq 'uv') {
        & (Get-Command uv).Source venv $venvDir --python 3.12 | Out-Null
    } elseif ($base.Kind -eq 'py') {
        & py -3 -m venv $venvDir
    } else {
        & $base.Path -m venv $venvDir
    }
}

$uvCmd = Get-Command uv -ErrorAction SilentlyContinue
if ($uvCmd) {
    & $uvCmd.Source pip install --python $pythonExe psutil requests cryptography | Out-Null
} else {
    & $pythonExe -m pip install --quiet --upgrade pip
    & $pythonExe -m pip install --quiet psutil requests cryptography
}

$conf = @"
MASTER_URL="$MasterUrl"
NODE_NAME="$NodeName"
NODE_TOKEN="$NodeToken"
COLLECT_INTERVAL=$CollectInterval
HEARTBEAT_INTERVAL=15
TLS_VERIFY=false
UPNP_ENABLED=false
SNMP_ENABLED=false
LLDP_PASSIVE=false
LLDP_ACTIVE_POLL_KNOWN=false
"@
Set-Content -Path (Join-Path $agentDir 'node.conf') -Value $conf -Encoding ASCII

$bat = @"
@echo off
set FAIL2BAN_ENABLED=false
cd /d "$agentDir"
"$pythonExe" main.py >> "$logPath" 2>&1
"@
Set-Content -Path $startBat -Value $bat -Encoding ASCII

$vbs = @"
Set shell = CreateObject("WScript.Shell")
shell.CurrentDirectory = "$agentDir"
shell.Run """$startBat""", 0, False
"@
Set-Content -Path $startVbs -Value $vbs -Encoding ASCII

if (-not $NoAutostart) {
    $startup = [Environment]::GetFolderPath('Startup')
    $ws = New-Object -ComObject WScript.Shell
    $lnk = $ws.CreateShortcut((Join-Path $startup 'HostMonitorAgent.lnk'))
    $lnk.TargetPath = Join-Path $env:WINDIR 'System32\wscript.exe'
    $lnk.Arguments = '"' + $startVbs + '"'
    $lnk.WorkingDirectory = $InstallDir
    $lnk.Description = 'HostMonitor Agent'
    $lnk.Save()
}

if (-not $SkipStart) {
    Start-Process -FilePath 'wscript.exe' -ArgumentList ('"' + $startVbs + '"') -WindowStyle Hidden
}

Write-Host "HostMonitor Agent установлен."
Write-Host "  Каталог: $agentDir"
Write-Host "  Лог:     $logPath"
Write-Host "  Автозапуск: $(if ($NoAutostart) { 'выключен' } else { 'ярлык в Startup' })"
Write-Host "  Запуск вручную: $startBat"
