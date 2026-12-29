# Requires Windows PowerShell 5.1 or PowerShell 7.
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss-fff'
$report = Join-Path $root "var/architecture/$stamp"
$image = 'relais-architecture:local'

docker build --quiet --tag $image $PSScriptRoot
if ($LASTEXITCODE -ne 0) { throw 'Could not build the PHPCodeArcheology image.' }

New-Item -ItemType Directory -Path $report | Out-Null
$options = @(
    'run', '--rm', '--network', 'none',
    '--mount', "type=bind,source=$root,target=/project,readonly",
    '--mount', "type=bind,source=$report,target=/tmp/relais/analysis/report",
    $image, 'src', '--report-type=html,json', '--report-dir=/tmp/relais/analysis/report'
)
docker @options
if ($LASTEXITCODE -ne 0) { throw 'PHPCodeArcheology did not finish.' }

foreach ($path in 'html/index.html', 'json/report.json') {
    $file = Get-Item -LiteralPath (Join-Path $report $path)
    if ($file.Length -eq 0) { throw "The report at $path is empty." }
    Write-Output $file.FullName
}
