<#
.SYNOPSIS
    Backs up the Intelligent ERP PostgreSQL database and the uploaded attachments.

.DESCRIPTION
    Produces, in backups\ (or -OutDir):
      erp-<dev|prod>-<timestamp>.dump         pg_dump custom format (compressed)
      erp-<dev|prod>-<timestamp>.dump.sha256  checksum, checked by restore-db.ps1
      erp-<dev|prod>-<timestamp>.json         manifest (time, git commit, sizes, table count)
      erp-<dev|prod>-<timestamp>-files.zip    attachments from storage/app/private (if any)
      erp-<dev|prod>-<timestamp>.env          only with -IncludeEnv (contains secrets!)
    The dump is checked with pg_restore --list before it is accepted.
    Backups older than the newest -Keep are deleted (0 keeps everything).

.EXAMPLE
    .\scripts\backup-db.ps1
.EXAMPLE
    .\scripts\backup-db.ps1 -Prod -Keep 30 -OutDir E:\erp-backups
#>
[CmdletBinding()]
param(
    [switch]$Prod,
    [string]$OutDir,
    [int]$Keep = 14,
    [switch]$NoFiles,
    [switch]$IncludeEnv,
    [string]$ProjectName,
    [string[]]$ExtraComposeFile
)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot '_erp-db-common.ps1')

$envVals = Get-ErpEnv
$db = $envVals['POSTGRES_DB']; $user = $envVals['POSTGRES_USER']
$base = Get-ComposeBase -Prod:$Prod -ProjectName $ProjectName -ExtraComposeFile $ExtraComposeFile
$label = if ($Prod) { 'prod' } else { 'dev' }
if (-not $OutDir) { $OutDir = Join-Path $ErpRoot 'backups' }
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null
$OutDir = (Resolve-Path $OutDir).Path

$name = "erp-$label-$(Get-Date -Format 'yyyyMMdd-HHmmss')"
$dumpPath = Join-Path $OutDir "$name.dump"
$tmp = "/tmp/$name.dump"

Assert-DbRunning -Base $base

Write-Step "Dumping database '$db' ($label)"
# Dump inside the container, then copy out: piping binary output through
# PowerShell would corrupt it.
Invoke-Compose -Base $base -CArgs @('exec', '-T', 'db', 'pg_dump', '-U', $user, '-d', $db, '-Fc', '-Z', '6', '-f', $tmp)

try {
    Write-Step 'Verifying the dump is readable'
    $toc = Invoke-Compose -Base $base -CArgs @('exec', '-T', 'db', 'pg_restore', '--list', $tmp) -Capture
    $tables = @($toc | Where-Object { $_ -match ' TABLE DATA ' }).Count
    if ($tables -eq 0) { throw 'The dump contains no table data; refusing to keep it.' }

    $pgVersion = (Invoke-Compose -Base $base -CArgs @('exec', '-T', 'db', 'psql', '-U', $user, '-d', $db, '-tAc', 'SHOW server_version') -Capture | Select-Object -First 1).Trim()

    Write-Step "Copying dump to $dumpPath"
    Invoke-Compose -Base $base -CArgs @('cp', "db:$tmp", $dumpPath)
}
finally {
    & docker compose @base exec -T db rm -f $tmp | Out-Null
}

$hash = (Get-FileHash -Algorithm SHA256 $dumpPath).Hash.ToLower()
Set-Content -Path "$dumpPath.sha256" -Value "$hash  $name.dump" -Encoding ascii

# Attachments (instrument scans etc.) live on the backend's local disk, not in Postgres.
$filesZip = $null
if (-not $NoFiles) {
    $staging = Join-Path $OutDir "$name-files"
    if ($Prod) {
        # Prod backend has no bind mount: copy the folder out of the container.
        & docker compose @base cp 'backend:/app/storage/app/private' $staging | Out-Null
        if ($LASTEXITCODE -ne 0) { Write-Warning 'Could not copy attachments from the backend container (is it running?). Database backup is still valid.' }
    } else {
        $src = Join-Path $ErpRoot 'backend\storage\app\private'
        if (Test-Path $src) { Copy-Item -Recurse -Path $src -Destination $staging }
    }
    if ((Test-Path $staging) -and (Get-ChildItem -Recurse -File $staging | Select-Object -First 1)) {
        Write-Step 'Archiving attachments'
        $filesZip = Join-Path $OutDir "$name-files.zip"
        Compress-Archive -Path (Join-Path $staging '*') -DestinationPath $filesZip
    }
    if (Test-Path $staging) { Remove-Item -Recurse -Force $staging }
}

if ($IncludeEnv) {
    Copy-Item (Join-Path $ErpRoot '.env') (Join-Path $OutDir "$name.env")
    Write-Warning "$name.env contains APP_KEY, JWT_SECRET and the DB password. Store it encrypted and apart from the dumps."
}

$commit = $null
if (Get-Command git -ErrorAction SilentlyContinue) {
    $commit = & git -C $ErpRoot rev-parse --short HEAD 2>$null
}
[ordered]@{
    created      = (Get-Date).ToString('o')
    environment  = $label
    database     = $db
    pg_version   = $pgVersion
    git_commit   = $commit
    tables       = $tables
    dump_file    = "$name.dump"
    dump_bytes   = (Get-Item $dumpPath).Length
    sha256       = $hash
    files_zip    = if ($filesZip) { Split-Path -Leaf $filesZip } else { $null }
} | ConvertTo-Json | Set-Content -Path (Join-Path $OutDir "$name.json") -Encoding utf8

# Retention: keep the newest $Keep backups of this environment.
if ($Keep -gt 0) {
    $old = Get-ChildItem -Path $OutDir -Filter "erp-$label-*.dump" | Sort-Object Name -Descending | Select-Object -Skip $Keep
    foreach ($d in $old) {
        $stem = [IO.Path]::GetFileNameWithoutExtension($d.Name)
        Get-ChildItem -Path $OutDir -Filter "$stem*" | Remove-Item -Force
        Write-Host "    removed old backup $stem"
    }
}

$sizeMb = [math]::Round((Get-Item $dumpPath).Length / 1MB, 2)
Write-Host ""
Write-Host "Backup OK: $dumpPath ($sizeMb MB, $tables tables)" -ForegroundColor Green
if ($filesZip) { Write-Host "Attachments: $filesZip" -ForegroundColor Green }
