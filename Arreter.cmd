@echo off
setlocal
cd /d "%~dp0" || exit /b 1
docker compose stop
if errorlevel 1 (
  echo Could not stop Relais. Check Docker Desktop.
  pause
  exit /b 1
)
echo Relais has stopped. Your data is preserved.
exit /b 0
