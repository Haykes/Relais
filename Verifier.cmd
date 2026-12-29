@echo off
setlocal
cd /d "%~dp0" || exit /b 1
docker info >nul 2>nul
if errorlevel 1 (
  echo Start Docker Desktop with Linux containers before running the checks.
  goto failed
)
call npm.cmd --version >nul 2>nul
if errorlevel 1 (
  echo Install Node.js 24 with npm to run the test suite.
  goto failed
)
if not exist "node_modules\.bin\prettier.cmd" (
  call npm.cmd ci --ignore-scripts --no-fund --no-audit
  if errorlevel 1 goto failed
)
echo Verifying Relais in a separate Docker project.
call npm.cmd run verify
if errorlevel 1 goto failed
echo All checks passed.
if not defined CI pause
exit /b 0

:failed
echo Verification failed. Check the details above.
if not defined CI pause
exit /b 1
