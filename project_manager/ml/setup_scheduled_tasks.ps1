# ============================================================
# JC Fitness — one-time setup: auto-run the ML sentiment pipeline
# Place in: E:\xampp\htdocs\JC\ml\setup_scheduled_tasks.ps1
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
# ============================================================

$ErrorActionPreference = 'Stop'
$root = 'C:\xampp\htdocs\JC'

# ── Task 1: sentiment microservice, starts at logon, restarts on crash ──
$action1 = New-ScheduledTaskAction `
    -Execute "$root\ml\venv\Scripts\python.exe" `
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
    -Execute 'C:\xampp\php\php.exe' `
    -Argument "`"$root\cron\sentiment_batch.php`""
$trigger2 = New-ScheduledTaskTrigger -Once -At (Get-Date) `
    -RepetitionInterval (New-TimeSpan -Hours 1) `
    -RepetitionDuration ([TimeSpan]::MaxValue)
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
    -Execute 'C:\xampp\php\php.exe' `
    -Argument "`"$root\cron\feedback_intelligence_batch.php`""
$trigger3 = New-ScheduledTaskTrigger -Once -At (Get-Date) `
    -RepetitionInterval (New-TimeSpan -Hours 1) `
    -RepetitionDuration ([TimeSpan]::MaxValue)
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
    -Execute 'C:\xampp\php\php.exe' `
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

Write-Host ""
Write-Host "Done. Verify with:  Get-ScheduledTask -TaskName 'JCFitness-*'"
Write-Host "Start the service right now with:  Start-ScheduledTask -TaskName 'JCFitness-SentimentService'"
