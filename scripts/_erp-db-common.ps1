# Shared helpers for backup-db.ps1 and restore-db.ps1. Not meant to be run directly.

$ErpRoot = Split-Path -Parent $PSScriptRoot

function Get-ErpEnv {
    # Reads KEY=VALUE pairs from the project's .env (comments and blanks skipped).
    $path = Join-Path $ErpRoot '.env'
    if (-not (Test-Path $path)) { throw ".env not found at $path. Run start.bat once, or copy .env.example to .env." }
    $vals = @{}
    foreach ($line in Get-Content $path) {
        if ($line -match '^\s*#' -or $line -notmatch '=') { continue }
        $k, $v = $line -split '=', 2
        $vals[$k.Trim()] = $v.Trim().Trim('"').Trim("'")
    }
    foreach ($req in 'POSTGRES_DB', 'POSTGRES_USER') {
        if (-not $vals[$req]) { throw "$req is missing from .env" }
    }
    return $vals
}

function Get-ComposeBase {
    param([switch]$Prod, [string]$ProjectName, [string[]]$ExtraComposeFile)
    $base = @()
    if ($Prod) {
        $base += @('-f', (Join-Path $ErpRoot 'docker-compose.prod.yml'))
        if (-not $ProjectName) { $ProjectName = 'erp-prod' }
    } else {
        $base += @('-f', (Join-Path $ErpRoot 'docker-compose.yml'))
    }
    foreach ($f in $ExtraComposeFile) { $base += @('-f', $f) }
    if ($ProjectName) { $base += @('-p', $ProjectName) }
    return , $base
}

function Invoke-Compose {
    # Runs `docker compose <base> <args>` and throws on a non-zero exit code.
    param([string[]]$Base, [string[]]$CArgs, [switch]$Capture)
    if ($Capture) {
        $out = & docker compose @Base @CArgs
        if ($LASTEXITCODE -ne 0) { throw "docker compose $($CArgs -join ' ') failed (exit $LASTEXITCODE)" }
        return $out
    }
    & docker compose @Base @CArgs
    if ($LASTEXITCODE -ne 0) { throw "docker compose $($CArgs -join ' ') failed (exit $LASTEXITCODE)" }
}

function Assert-DbRunning {
    param([string[]]$Base)
    $id = & docker compose @Base ps --status running -q db
    if ($LASTEXITCODE -ne 0 -or -not $id) {
        throw "The db container is not running. Start the stack first (start.bat, or docker compose ... up -d db)."
    }
}

function Write-Step { param([string]$Msg) Write-Host "==> $Msg" -ForegroundColor Cyan }
