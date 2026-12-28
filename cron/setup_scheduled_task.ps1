# ============================================================
# JC Fitness — one-time setup: auto-run the reminder/notice/capacity/
# sentiment crons
# Place in: <project_root>\cron\setup_scheduled_task.ps1
#
# Registers seven Windows Scheduled Tasks:
#   1. JCFitness-PaymentReminders       — cron/payment_reminders.php,
#      daily at 8:00 AM (7/3/1 days before, or past, next_payment_due)
#   2. JCFitness-MembershipExpiryNotices — cron/membership_expiry_notices.php,
#      daily from 8:15 AM, then every 2 hours until 8:15 PM (reminders in the
#      last week, one every day of the grace period, then an "account locked"
#      notice). Each notice is logged and goes out once, so the repeats send
#      nothing new; they are there because an 8:15 run that finds XAMPP's
#      MySQL not started yet (or the PC off) sends nothing at all, and a
#      grace-period day must not be skipped.
#      Also calls auto_expire_memberships() first, which flips lapsed
#      memberships to 'Expired' and flags their assignment_status as
#      'Needs Reassignment' — previously this procedure had no caller at all.
#   3. JCFitness-UpdateTrainerCapacity   — cron/update_capacity.php,
#      daily at 2:00 AM (full recompute of trainer_capacity.current_booked_hours
#      from actual sessions rows — the safety net documented in
#      includes/TrainerAssignment.php's header comment, which never actually
#      ran because it was never registered here. Without it, every ad-hoc
#      session cancel/no-show recorded outside the trainer-reassignment flow
#      permanently inflates a trainer's booked-hours with nothing to correct
#      the drift.)
#   4. JCFitness-SentimentService        — ml/sentiment_service.py, run
#      hidden (no console window), triggers At log on. Keeps the local
#      sentiment ML service (RS-2a) up so the batch below has something to
#      talk to — this replaces the manual "Start ML Service" button that
#      used to live on project_manager/trainer_feedback.php. NOTE: a task
#      by this exact name may already exist on this machine, launching
#      python.exe directly with a visible console — re-running this script
#      overwrites that definition with the hidden version below rather than
#      adding a second, competing task.
#   5. JCFitness-FeedbackIntelligenceBatch — cron/feedback_intelligence_batch.php,
#      daily at 2:30 AM. Backfills sentiment + emotion on any rating/
#      gym-sentiment row the ML service missed, then reconciles suspicious
#      duplicates. Replaces the manual "Run Sentiment Batch" button.
#   6. JCFitness-RecalcTrainerRatings    — cron/recalc_trainer_ratings.php,
#      daily at 2:45 AM (after #5, so composite scores reflect the
#      freshly-analyzed sentiment). Replaces the manual "Recalculate Scores"
#      button.
#   7. JCFitness-MailWorker              — cron/mail_worker.php, every 5
#      minutes. Page requests queue their emails (includes/mail_queue.php)
#      and spawn this worker themselves, so mail normally goes out within
#      seconds without it; this run is the safety net that sends retries
#      whose backoff has elapsed (failed sends wait 1/5/15/60 min) and
#      anything left if a spawn ever failed. Exits at once when idle.
# All seven scripts/tasks are idempotent, so it's safe for any of them to also
# be run manually or more than once a day.
#
# Run this ONCE, from an elevated PowerShell (Right-click PowerShell ->
# "Run as Administrator", then: cd to this folder and run the script):
#   powershell -ExecutionPolicy Bypass -File setup_scheduled_task.ps1
# ============================================================

$ErrorActionPreference = 'Stop'

# Resolve from this script's own location rather than hardcoding a drive
# letter — the previous version hardcoded C:\xampp\htdocs\JC and
# C:\xampp\php\php.exe, but this project is actually installed on E:\ on
# this machine, so every task this script registered would have pointed at
# a php.exe and project path that don't exist here.
$root   = Split-Path -Parent $PSScriptRoot
$phpExe = Join-Path (Split-Path -Parent (Split-Path -Parent $root)) 'php\php.exe'
if (-not (Test-Path $phpExe)) {
    throw "Could not find php.exe at '$phpExe'. Edit `$phpExe in this script to point at your XAMPP php.exe."
}

$action1  = New-ScheduledTaskAction `
    -Execute $phpExe `
    -Argument "`"$root\cron\payment_reminders.php`""
$trigger1  = New-ScheduledTaskTrigger -Daily -At 8:00AM
$settings1 = New-ScheduledTaskSettingsSet `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 10) `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

Register-ScheduledTask -TaskName 'JCFitness-PaymentReminders' `
    -Action $action1 -Trigger $trigger1 -Settings $settings1 `
    -Description 'JC Fitness - emails members 7/3/1 days before (or past) their next_payment_due' `
    -Force | Out-Null
Write-Host "Registered: JCFitness-PaymentReminders (daily at 8:00 AM)"

$action2  = New-ScheduledTaskAction `
    -Execute $phpExe `
    -Argument "`"$root\cron\membership_expiry_notices.php`""
$trigger2  = New-ScheduledTaskTrigger -Daily -At 8:15AM
# A daily trigger has no repetition parameters of its own; borrow them from a
# one-time trigger (every 2 hours for 12 hours after 8:15 AM).
$trigger2.Repetition = (New-ScheduledTaskTrigger -Once -At 8:15AM `
    -RepetitionInterval (New-TimeSpan -Hours 2) -RepetitionDuration (New-TimeSpan -Hours 12)).Repetition
$settings2 = New-ScheduledTaskSettingsSet `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 10) `
    -StartWhenAvailable -MultipleInstances IgnoreNew `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

Register-ScheduledTask -TaskName 'JCFitness-MembershipExpiryNotices' `
    -Action $action2 -Trigger $trigger2 -Settings $settings2 `
    -Description 'JC Fitness - emails members in the last week of their membership, daily during the grace period, and when the account locks' `
    -Force | Out-Null
Write-Host "Registered: JCFitness-MembershipExpiryNotices (daily from 8:15 AM, every 2 hours until 8:15 PM)"

$action3  = New-ScheduledTaskAction `
    -Execute $phpExe `
    -Argument "`"$root\cron\update_capacity.php`""
$trigger3  = New-ScheduledTaskTrigger -Daily -At 2:00AM
$settings3 = New-ScheduledTaskSettingsSet `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 10) `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

Register-ScheduledTask -TaskName 'JCFitness-UpdateTrainerCapacity' `
    -Action $action3 -Trigger $trigger3 -Settings $settings3 `
    -Description 'JC Fitness - nightly full recompute of trainer_capacity.current_booked_hours from actual sessions rows' `
    -Force | Out-Null
Write-Host "Registered: JCFitness-UpdateTrainerCapacity (daily at 2:00 AM)"

# ── ML service: long-running, starts at logon, no execution time limit.
# Registered under the name 'JCFitness-SentimentService' — a task by that
# exact name already exists on some machines (created before this script
# managed it) launching python.exe directly with an interactive console,
# which pops a visible cmd window at every log on. Re-registering under the
# SAME name replaces that definition in place rather than adding a second,
# competing task that would also try to bind port 5001. The hidden
# Start-Process wrapper below is what actually stops the console popup;
# skips the .bat entirely (one less moving part / window to suppress).
$pyExe = Join-Path $root 'ml\venv\Scripts\python.exe'
$mlDir = Join-Path $root 'ml'
if (-not (Test-Path $pyExe)) {
    throw "Could not find $pyExe. Edit `$pyExe in this script if ml/ was moved."
}
$hiddenLaunch = "-WindowStyle Hidden -Command `"Start-Process -FilePath '$pyExe' -ArgumentList 'sentiment_service.py' -WorkingDirectory '$mlDir' -WindowStyle Hidden`""
$action4  = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument $hiddenLaunch
$trigger4 = New-ScheduledTaskTrigger -AtLogOn
$settings4 = New-ScheduledTaskSettingsSet `
    -ExecutionTimeLimit ([TimeSpan]::Zero) -MultipleInstances IgnoreNew `
    -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1) `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

Register-ScheduledTask -TaskName 'JCFitness-SentimentService' `
    -Action $action4 -Trigger $trigger4 -Settings $settings4 `
    -Description 'JC Fitness - starts the local sentiment ML service (ml/sentiment_service.py) hidden at log on' `
    -Force | Out-Null
Write-Host "Registered: JCFitness-SentimentService (at log on, hidden window)"

$action5  = New-ScheduledTaskAction `
    -Execute $phpExe `
    -Argument "`"$root\cron\feedback_intelligence_batch.php`""
$trigger5  = New-ScheduledTaskTrigger -Daily -At 2:30AM
$settings5 = New-ScheduledTaskSettingsSet `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 10) `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

Register-ScheduledTask -TaskName 'JCFitness-FeedbackIntelligenceBatch' `
    -Action $action5 -Trigger $trigger5 -Settings $settings5 `
    -Description 'JC Fitness - nightly sentiment/emotion backfill + suspicious-duplicate reconciliation' `
    -Force | Out-Null
Write-Host "Registered: JCFitness-FeedbackIntelligenceBatch (daily at 2:30 AM)"

$action6  = New-ScheduledTaskAction `
    -Execute $phpExe `
    -Argument "`"$root\cron\recalc_trainer_ratings.php`""
$trigger6  = New-ScheduledTaskTrigger -Daily -At 2:45AM
$settings6 = New-ScheduledTaskSettingsSet `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 10) `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

Register-ScheduledTask -TaskName 'JCFitness-RecalcTrainerRatings' `
    -Action $action6 -Trigger $trigger6 -Settings $settings6 `
    -Description 'JC Fitness - nightly full recompute of the trainer_ratings composite-score cache' `
    -Force | Out-Null
Write-Host "Registered: JCFitness-RecalcTrainerRatings (daily at 2:45 AM)"

# php-win.exe = the same PHP without a console window — php.exe would flash
# a cmd window on screen every 5 minutes.
$phpWinExe = Join-Path (Split-Path -Parent $phpExe) 'php-win.exe'
if (-not (Test-Path $phpWinExe)) { $phpWinExe = $phpExe }
$action7  = New-ScheduledTaskAction `
    -Execute $phpWinExe `
    -Argument "`"$root\cron\mail_worker.php`""
$trigger7  = New-ScheduledTaskTrigger -Once -At (Get-Date).Date `
    -RepetitionInterval (New-TimeSpan -Minutes 5)
$settings7 = New-ScheduledTaskSettingsSet `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 30) -MultipleInstances IgnoreNew `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

Register-ScheduledTask -TaskName 'JCFitness-MailWorker' `
    -Action $action7 -Trigger $trigger7 -Settings $settings7 `
    -Description 'JC Fitness - sends due emails from email_queue (retries + safety net; requests normally trigger it themselves)' `
    -Force | Out-Null
Write-Host "Registered: JCFitness-MailWorker (every 5 minutes)"

Write-Host ""
Write-Host "Verify with:    Get-ScheduledTask -TaskName 'JCFitness-*'"
Write-Host "Run right now with: Start-ScheduledTask -TaskName 'JCFitness-UpdateTrainerCapacity'"
