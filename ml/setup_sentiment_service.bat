@echo off
REM ============================================================
REM JC Fitness — one-time setup for the sentiment ML service (RS-2a)
REM Place in: E:\xampp\htdocs\JC\ml\setup_sentiment_service.bat
REM
REM Run this ONCE per machine, after copying the ml/ folder over
REM WITHOUT its venv/ subfolder (venv is machine-specific and must
REM never be copied between computers — see venv/.gitignore).
REM Requires Python 3 with pip already on this machine's PATH.
REM
REM Creates a fresh venv/ here and installs requirements.txt into
REM it (downloads flask/torch/transformers, ~1-2GB). After this
REM finishes, use start_sentiment_service.bat as normal — the
REM sentiment/emotion models themselves download on first start.
REM ============================================================
cd /d "%~dp0"
echo Creating virtual environment in %~dp0venv ...
python -m venv venv
echo.
echo Installing dependencies (downloads ~1-2GB, this can take a while)...
"%~dp0venv\Scripts\python.exe" -m pip install -r requirements.txt
echo.
echo Done. Run start_sentiment_service.bat to start the service.
pause
