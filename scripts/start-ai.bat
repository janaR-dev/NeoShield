@echo off
REM Start the NeoShield AI service in its own window.
REM The service keeps running when this window or the terminal that started it closes.
REM Close the "NeoShield AI service" window to stop the service.
setlocal

set "AI_DIR=%~dp0..\ai"
set "PY=%AI_DIR%\.venv\Scripts\python.exe"

if not exist "%PY%" (
  echo Python environment not found: %PY%
  echo Create it first:
  echo   cd ai
  echo   python -m venv .venv
  echo   .venv\Scripts\python.exe -m pip install -r requirements.txt
  pause
  exit /b 1
)

netstat -ano | findstr ":8001" | findstr "LISTENING" >nul
if not errorlevel 1 (
  echo The AI service is already running on port 8001.
  echo Health check: http://127.0.0.1:8001/health
  exit /b 0
)

start "NeoShield AI service" cmd /k "cd /d "%AI_DIR%" && "%PY%" -m uvicorn app:app --host 127.0.0.1 --port 8001"

echo AI service starting in a new window.
echo Health check: http://127.0.0.1:8001/health
echo To stop it, close the "NeoShield AI service" window.
