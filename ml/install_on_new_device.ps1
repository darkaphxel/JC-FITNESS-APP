# ============================================================
# JC Fitness — single entry point: full one-time setup for a NEW device
# Place in: <xampp>\htdocs\JC\ml\install_on_new_device.ps1
# (double-click install_on_new_device.bat instead of running this directly)
#
# Runs, in order:
#   1. Create venv + install requirements.txt — skipped if the venv
#      already has python.exe, so re-running this is safe and won't
#      re-download ~1-2GB of packages every time.
#   2. setup_scheduled_tasks.ps1, self-elevated via a UAC prompt.
#      Windows requires admin rights for scheduled tasks — that can't
#      be skipped, but this triggers the prompt for you so you don't
#      need to know to "Run as Administrator" yourself.
# ============================================================

$ErrorActionPreference = 'Stop'
$root       = $PSScriptRoot   # ml/ folder
$venvPython = Join-Path $root 'venv\Scripts\python.exe'

Write-Host "=== Step 1/2: Python environment ===" -ForegroundColor Cyan
if (Test-Path $venvPython) {
    Write-Host "venv already set up - skipping. (Delete ml\venv to force a clean reinstall.)" -ForegroundColor Yellow
} else {
    if (-not (Get-Command python -ErrorAction SilentlyContinue)) {
        throw "python not found on PATH. Install Python 3.x (with pip), make sure 'python' works from a new terminal, then re-run this script."
    }
    & python -m venv (Join-Path $root 'venv')
    & $venvPython -m pip install -r (Join-Path $root 'requirements.txt')
}

Write-Host ""
Write-Host "=== Step 2/2: scheduled tasks (admin prompt) ===" -ForegroundColor Cyan
try {
    Start-Process powershell -ArgumentList @(
        '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', (Join-Path $root 'setup_scheduled_tasks.ps1')
    ) -Verb RunAs -Wait
} catch {
    Write-Host "Admin prompt was cancelled or failed - scheduled tasks were NOT registered." -ForegroundColor Yellow
    Write-Host "Re-run this script and accept the prompt, or run setup_scheduled_tasks.ps1 directly from an elevated PowerShell." -ForegroundColor Yellow
}

Write-Host ""
Write-Host "Setup finished." -ForegroundColor Cyan
Read-Host "Press Enter to close"
