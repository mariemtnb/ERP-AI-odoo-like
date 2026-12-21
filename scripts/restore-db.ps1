<#
.SYNOPSIS
    Restores the Intelligent ERP database from a dump made by backup-db.ps1.

.DESCRIPTION
    REPLACES the current database. Steps:
      1. checks the dump's SHA-256 (if the .sha256 file is next to it)
      2. asks you to type the database name to confirm (skip with -Force)
      3. takes a safety backup of the current database into backups\pre-restore
      4. stops backend and ai-service so nothing writes during the restore
      5. drops and recreates the database, then pg_restore
      6. runs ANALYZE, restores attachments (with -WithFiles), restarts the services
         (the backend runs any newer migrations on start)

.EXAMPLE
    .\scripts\restore-db.ps1 -File .\backups\erp-dev-20261220-031500.dump
.EXAMPLE
    .\scripts\restore-db.ps1 -Prod -File E:\erp-backups\erp-prod-20261220-031500.dump -WithFiles
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$File,
    [switch]$Prod,
    [switch]$WithFiles,
    [switch]$Force,
    [switch]$NoSafetyBackup,
    [string]$ProjectName,
    [string[]]$ExtraComposeFile
)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot '_erp-db-common.ps1')

$envVals = Get-ErpEnv
$db = $envVals['POSTGRES_DB']; $user = $envVals['POSTGRES_USER']
$base = Get-ComposeBase -Prod:$Prod -ProjectName $ProjectName -ExtraComposeFile $ExtraComposeFile
$label = if ($Prod) { 'prod' } else { 'dev' }

if (-not (Test-Path $File)) { throw "Backup file not found: $File" }
$File = (Resolve-Path $File).Path
$stemPath = $File -replace '\.dump$', ''

$shaFile = "$File.sha256"
if (Test-Path $shaFile) {
    Write-Step 'Checking SHA-256'
    $expected = ((Get-Content $shaFile -First 1) -split '\s+')[0].ToLower()
    $actual = (Get-FileHash -Algorithm SHA256 $File).Hash.ToLower()
    if ($expected -ne $actual) { throw "Checksum mismatch: the dump is damaged or was modified. Expected $expected, got $actual." }
} else {
    Write-Warning 'No .sha256 file next to the dump; integrity not verified.'
}

Assert-DbRunning -Base $base

if (-not $Force) {
    Write-Host ""
    Write-Host "This will ERASE database '$db' ($label) and replace it with:" -ForegroundColor Yellow
    Write-Host "    $File" -ForegroundColor Yellow
    $answer = Read-Host "Type the database name ($db) to continue"
    if ($answer -ne $db) { Write-Host 'Cancelled, nothing changed.'; exit 1 }
}

if (-not $NoSafetyBackup) {
    Write-Step 'Safety backup of the current database'
    & (Join-Path $PSScriptRoot 'backup-db.ps1') -Prod:$Prod -OutDir (Join-Path $ErpRoot 'backups\pre-restore') -Keep 5 -NoFiles -ProjectName $ProjectName -ExtraComposeFile $ExtraComposeFile
}

$appServices = @('backend', 'ai-service')
Write-Step "Stopping $($appServices -join ', ')"
Invoke-Compose -Base $base -CArgs (@('stop') + $appServices)

$tmp = '/tmp/erp-restore.dump'
try {
    Write-Step 'Copying dump into the db container'
    Invoke-Compose -Base $base -CArgs @('cp', $File, "db:$tmp")

    Write-Step "Recreating database '$db'"
    Invoke-Compose -Base $base -CArgs @('exec', '-T', 'db', 'psql', '-U', $user, '-d', 'postgres', '-v', 'ON_ERROR_STOP=1',
        '-c', "DROP DATABASE IF EXISTS `"$db`" WITH (FORCE);",
        '-c', "CREATE DATABASE `"$db`" OWNER `"$user`";")

    Write-Step 'Restoring (pg_restore)'
    Invoke-Compose -Base $base -CArgs @('exec', '-T', 'db', 'pg_restore', '-U', $user, '-d', $db,
        '--no-owner', "--role=$user", '--exit-on-error', $tmp)

    Write-Step 'Refreshing planner statistics'
    Invoke-Compose -Base $base -CArgs @('exec', '-T', 'db', 'vacuumdb', '-U', $user, '-d', $db, '--analyze-only', '--quiet')
}
catch {
    Write-Host ""
    Write-Host "RESTORE FAILED: $($_.Exception.Message)" -ForegroundColor Red
    Write-Host "backend and ai-service were left stopped. The database may be empty or partial." -ForegroundColor Red
    if (-not $NoSafetyBackup) {
        $latest = Get-ChildItem (Join-Path $ErpRoot 'backups\pre-restore') -Filter "erp-$label-*.dump" | Sort-Object Name -Descending | Select-Object -First 1
        if ($latest) { Write-Host "To go back: .\scripts\restore-db.ps1 $(if ($Prod) {'-Prod '})-File `"$($latest.FullName)`" -NoSafetyBackup" -ForegroundColor Yellow }
    }
    exit 1
}
finally {
    & docker compose @base exec -T db rm -f $tmp | Out-Null
}

if ($WithFiles) {
    $zip = "$stemPath-files.zip"
    if (Test-Path $zip) {
        Write-Step 'Restoring attachments'
        if ($Prod) {
            $staging = Join-Path ([IO.Path]::GetTempPath()) "erp-restore-files-$PID"
            Expand-Archive -Path $zip -DestinationPath $staging -Force
            Invoke-Compose -Base $base -CArgs @('start', 'backend')
            Invoke-Compose -Base $base -CArgs @('cp', "$staging\.", 'backend:/app/storage/app/private')
            Invoke-Compose -Base $base -CArgs @('exec', '-T', 'backend', 'chown', '-R', 'www-data:www-data', '/app/storage/app/private')
            Remove-Item -Recurse -Force $staging
        } else {
            Expand-Archive -Path $zip -DestinationPath (Join-Path $ErpRoot 'backend\storage\app\private') -Force
        }
    } else {
        Write-Warning "No attachments archive found at $zip"
    }
}

Write-Step "Starting $($appServices -join ', ')"
Invoke-Compose -Base $base -CArgs (@('start') + $appServices)

$tables = (Invoke-Compose -Base $base -CArgs @('exec', '-T', 'db', 'psql', '-U', $user, '-d', $db, '-tAc',
    "SELECT count(*) FROM information_schema.tables WHERE table_schema='public'") -Capture | Select-Object -First 1).Trim()
$users = (Invoke-Compose -Base $base -CArgs @('exec', '-T', 'db', 'psql', '-U', $user, '-d', $db, '-tAc',
    'SELECT count(*) FROM users') -Capture | Select-Object -First 1).Trim()

Write-Host ""
Write-Host "Restore OK: $tables tables, $users users in '$db'." -ForegroundColor Green
Write-Host 'Log in and spot-check recent records (see docs/BACKUP-RESTORE.md, section 5).'
