$ErrorActionPreference = 'Stop'
Set-Location (Split-Path $PSScriptRoot -Parent)
if (-not (Get-Command php -ErrorAction SilentlyContinue)) { throw 'PHP was not found. Follow README.md and add PHP to PATH.' }
if (-not (Test-Path '.env')) { throw 'Copy .env.example to .env and configure SQL Server first.' }
Write-Host 'DataResQ: http://127.0.0.1:8000 — keep this terminal open.'
php -S 127.0.0.1:8000 -t public
exit $LASTEXITCODE
