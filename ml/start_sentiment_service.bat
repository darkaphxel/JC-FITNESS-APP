@echo off
REM ============================================================
REM JC Fitness — start the sentiment ML service (RS-2a)
REM Place in: E:\xampp\htdocs\JC\ml\start_sentiment_service.bat
REM Double-click to run, or register in Task Scheduler
REM (trigger: At log on) so it starts with the machine.
REM ============================================================
cd /d "%~dp0"
echo Starting JC sentiment service on http://127.0.0.1:5001 ...
"%~dp0venv\Scripts\python.exe" sentiment_service.py