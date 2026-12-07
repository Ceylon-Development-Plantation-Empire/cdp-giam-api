param(
    [switch]$Status,
    [string]$Database = $env:DB_DATABASE,
    [string]$MailMailer = $env:MAIL_MAILER
)

$ErrorActionPreference = 'Stop'
$ApiRoot = Split-Path -Parent $PSScriptRoot
$PrivateDir = Join-Path $ApiRoot 'storage\app\private'
if (-not (Test-Path $PrivateDir)) {
    New-Item -ItemType Directory -Path $PrivateDir -Force | Out-Null
}
$PidFile = Join-Path $PrivateDir 'import_worker.pid'

function Get-RunningWorkerProcess {
    if (Test-Path $PidFile) {
        $rawPid = (Get-Content $PidFile -ErrorAction SilentlyContinue | Select-Object -First 1)
        if ($rawPid -match '^\d+$') {
            $proc = Get-Process -Id ([int]$rawPid) -ErrorAction SilentlyContinue
            if ($proc) {
                return $proc
            }
        }
    }
    return $null
}

if ($Status) {
    $existing = Get-RunningWorkerProcess
    if ($existing) {
        $memMb = [math]::Round($existing.WorkingSet64 / 1MB, 2)
        Write-Host "RUNNING | PID=$($existing.Id) | MemoryMB=$memMb | Queue=imports" -ForegroundColor Green
        exit 0
    } else {
        Write-Host "STOPPED | Queue=imports" -ForegroundColor Yellow
        exit 1
    }
}

$existing = Get-RunningWorkerProcess
if ($existing) {
    Write-Host "GIAM import worker is already running (PID=$($existing.Id)). Skipping duplicate launch." -ForegroundColor Yellow
    exit 0
}

Set-Location $ApiRoot
if ($Database) { $env:DB_DATABASE = $Database }
if ($MailMailer) { $env:MAIL_MAILER = $MailMailer }

$PID | Set-Content -Path $PidFile -Encoding ASCII
Write-Host "Starting persistent GIAM import worker (queue=imports, launcher PID=$PID)..." -ForegroundColor Cyan

try {
    while ($true) {
        & php artisan queue:work database_imports --queue=imports --sleep=3 --tries=2 --backoff=15 --timeout=600 --memory=256 --max-jobs=100 --max-time=3600
        Write-Host "Import worker exited (code=$LASTEXITCODE). Restarting in 2s..." -ForegroundColor Yellow
        Start-Sleep -Seconds 2
    }
} finally {
    if (Test-Path $PidFile) {
        $recorded = (Get-Content $PidFile -ErrorAction SilentlyContinue | Select-Object -First 1)
        if ($recorded -eq "$PID") {
            Remove-Item $PidFile -Force -ErrorAction SilentlyContinue
        }
    }
}
