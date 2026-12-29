@echo off
setlocal
cd /d "%~dp0" || exit /b 1
set "RELAIS_PORT=8765"
docker info >nul 2>nul
if errorlevel 1 (
  echo Start Docker Desktop with Linux containers, then run this file again.
  pause
  exit /b 1
)
echo Starting Relais...
docker compose build web
if errorlevel 1 goto failed
docker compose up -d --no-build --wait --wait-timeout 180
if errorlevel 1 goto failed
echo Relais is ready at http://127.0.0.1:8765/
start "" "http://127.0.0.1:8765/"
exit /b 0

:failed
echo Startup failed. Check the messages above and port 8765.
docker compose ps
pause
exit /b 1
