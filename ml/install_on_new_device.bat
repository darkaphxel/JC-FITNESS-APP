@echo off
REM ============================================================
REM JC Fitness — double-click entry point for a brand-new device.
REM Place in: <xampp>\htdocs\JC\ml\install_on_new_device.bat
REM
REM Runs install_on_new_device.ps1: sets up the Python venv, then
REM self-elevates (one UAC prompt) to register the auto-start and
REM hourly/daily scheduled tasks. That's the whole onboarding flow
REM for a device that just got a copy of this project (minus venv/).
REM ============================================================
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0install_on_new_device.ps1"
