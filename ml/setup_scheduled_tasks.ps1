# ============================================================
# JC Fitness — one-time setup: auto-run the ML sentiment pipeline
# Place in: <xampp>\htdocs\JC\ml\setup_scheduled_tasks.ps1
#
# Drive-independent: paths below are derived from this script's own
# location (assumes the standard XAMPP layout — htdocs/ and php/ as
# sibling folders under the xampp root), so this works whether the
# project sits on C:\, D:\, E:\, etc. No editing needed per machine.
#
# Registers Windows Scheduled Tasks:
#   1. JCFitness-SentimentService  — starts the Python ML microservice
#      at logon (so it survives reboots without a manual double-click).
#   2. JCFitness-SentimentBatch    — runs cron/sentiment_batch.php every
#      hour to pick up any ratings/feedback the ML service missed.
#   3. JCFitness-IntelligenceBatch — runs cron/feedback_intelligence_batch.php
#      every hour (sentiment+emotion backfill + suspicious-duplicate reconcile).
#   4. JCFitness-GenerateSummaries — runs cron/generate_ai_summaries.php
#      once a day (regenerates the current/previous month's AI summaries;
#      idempotent, so daily is just to keep them fresh mid-month).
#
# Run this ONCE, from an elevated PowerShell (Right-click PowerShell ->
# "Run as Administrator", then: cd to this folder and run the script):
#   powershell -ExecutionPolicy Bypass -File setup_scheduled_tasks.ps1
# Or just double-click install_on_new_device.bat, which sets up the
# Python environment first and then elevates this for you.
# ============================================================

$ErrorActionPreference = 'Stop'

try {
    $root      = Split-Path -Parent $PSScriptRoot              # ml/ -> project root (...\htdocs\JC)
    $xamppRoot = Split-Path -Parent (Split-Path -Parent $root)  # ...\htdocs\JC -> ...\htdocs -> xampp root
    $phpExe     = Join-Path $xamppRoot 'php\php.exe'
    $pythonExe  = Join-Path $root 'ml\venv\Scripts\python.exe'
    $pythonwExe = Join-Path $root 'ml\venv\Scripts\pythonw.exe'

    if (-not (Test-Path $phpExe)) {
        throw "php.exe not found at '$phpExe' - this script assumes the standard XAMPP layout (htdocs/ and php/ as siblings). Edit `$phpExe above if your install differs."
    }
    if (-not (Test-Path $pythonExe)) {
        throw "python.exe not found at '$pythonExe' - run ml\setup_sentiment_service.bat on this machine FIRST (creates the venv and installs dependencies), then re-run this script."
    }

    # ── Task 1: sentiment microservice, starts at logon, restarts on crash ──
    # Uses pythonw.exe (windowless) so no console window pops up at logon;
    # output is discarded instead of printed. Use start_sentiment_service.bat
    # (which uses python.exe) if you want to watch its logs manually.
    $action1 = New-ScheduledTaskAction `
        -Execute $pythonwExe `
        -Argument 'sentiment_service.py' `
        -WorkingDirectory "$root\ml"
    $trigger1  = New-ScheduledTaskTrigger -AtLogOn
    $settings1 = New-ScheduledTaskSettingsSet `
        -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1) `
        -ExecutionTimeLimit (New-TimeSpan -Seconds 0) `
        -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries `
        -MultipleInstances IgnoreNew
    Register-ScheduledTask -TaskName 'JCFitness-SentimentService' `
        -Action $action1 -Trigger $trigger1 -Settings $settings1 `
        -Description 'JC Fitness - starts the local ML sentiment analysis microservice at logon' `
        -Force | Out-Null
    Write-Host "Registered: JCFitness-SentimentService"

    # ── Task 2: batch reprocessor, every hour, indefinitely ──
    $action2  = New-ScheduledTaskAction `
        -Execute $phpExe `
        -Argument "`"$root\cron\sentiment_batch.php`""
    $trigger2 = New-ScheduledTaskTrigger -Once -At (Get-Date) `
        -RepetitionInterval (New-TimeSpan -Hours 1)
    # No -RepetitionDuration: a Once trigger with only -RepetitionInterval
    # repeats indefinitely. ([TimeSpan]::MaxValue) produced a duration
    # Task Scheduler's XML schema rejects ("out of range").
    $settings2 = New-ScheduledTaskSettingsSet `
        -ExecutionTimeLimit (New-TimeSpan -Minutes 10) `
        -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
    Register-ScheduledTask -TaskName 'JCFitness-SentimentBatch' `
        -Action $action2 -Trigger $trigger2 -Settings $settings2 `
        -Description 'JC Fitness - reprocesses pending session_ratings/gym_sentiment rows hourly' `
        -Force | Out-Null
    Write-Host "Registered: JCFitness-SentimentBatch"

    # ── Task 3: feedback intelligence batch (sentiment+emotion+suspicion), every hour ──
    $action3  = New-ScheduledTaskAction `
        -Execute $phpExe `
        -Argument "`"$root\cron\feedback_intelligence_batch.php`""
    $trigger3 = New-ScheduledTaskTrigger -Once -At (Get-Date) `
        -RepetitionInterval (New-TimeSpan -Hours 1)
    $settings3 = New-ScheduledTaskSettingsSet `
        -ExecutionTimeLimit (New-TimeSpan -Minutes 10) `
        -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
    Register-ScheduledTask -TaskName 'JCFitness-IntelligenceBatch' `
        -Action $action3 -Trigger $trigger3 -Settings $settings3 `
        -Description 'JC Fitness - backfills emotion detection + flags suspicious feedback hourly' `
        -Force | Out-Null
    Write-Host "Registered: JCFitness-IntelligenceBatch"

    # ── Task 4: AI summary generator, once a day ──
    $action4  = New-ScheduledTaskAction `
        -Execute $phpExe `
        -Argument "`"$root\cron\generate_ai_summaries.php`""
    $trigger4  = New-ScheduledTaskTrigger -Daily -At '2:00AM'
    $settings4 = New-ScheduledTaskSettingsSet `
        -ExecutionTimeLimit (New-TimeSpan -Minutes 15) `
        -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
    Register-ScheduledTask -TaskName 'JCFitness-GenerateSummaries' `
        -Action $action4 -Trigger $trigger4 -Settings $settings4 `
        -Description 'JC Fitness - regenerates AI monthly feedback summaries daily' `
        -Force | Out-Null
    Write-Host "Registered: JCFitness-GenerateSummaries"

    # Start the service right now too, so it's online immediately instead
    # of only after the next logon.
    try {
        Start-ScheduledTask -TaskName 'JCFitness-SentimentService'
        Write-Host "Sentiment service started."
    } catch {
        Write-Host "Registered but could not start it immediately: $($_.Exception.Message)" -ForegroundColor Yellow
        Write-Host "It will still start automatically at next logon." -ForegroundColor Yellow
    }

    Write-Host ""
    Write-Host "Done. Verify with:  Get-ScheduledTask -TaskName 'JCFitness-*'" -ForegroundColor Green
}
catch {
    Write-Host ""
    Write-Host "FAILED: $($_.Exception.Message)" -ForegroundColor Red
}
finally {
    Read-Host "Press Enter to close"
}
