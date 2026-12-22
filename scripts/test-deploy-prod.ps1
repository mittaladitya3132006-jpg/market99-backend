$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
$sandbox = Join-Path ([System.IO.Path]::GetTempPath()) ('central-deploy-test-' + [Guid]::NewGuid().ToString('N'))
$previousBranch = $env:BUILD_SOURCEBRANCH
$deploymentScript = Join-Path $PSScriptRoot 'deploy-prod.ps1'

function Assert-Equal {
    param($Actual, $Expected, [string]$Message)
    if ($Actual -ne $Expected) { throw $Message }
}

try {
    $source = Join-Path $sandbox 'artifact'
    $target = Join-Path $sandbox 'site'
    $backups = Join-Path $sandbox 'backups'
    foreach ($tree in @($source, $target)) {
        foreach ($directory in @('public\build', 'public\storage', 'vendor', 'storage\app', 'bootstrap\cache', 'database\migrations')) {
            New-Item -ItemType Directory -Path (Join-Path $tree $directory) -Force | Out-Null
        }
        foreach ($file in @('artisan', 'composer.json', 'public\index.php', '.env', '.env.save', 'auth.json', 'public\hot', 'vendor\keep.php', 'storage\app\upload.txt', 'bootstrap\cache\config.php', 'public\build\manifest.json', 'public\storage\upload.txt', 'database\database.sqlite', 'database\migrations\example.php')) {
            Set-Content -LiteralPath (Join-Path $tree $file) -Value $tree -NoNewline
        }
    }
    Set-Content -LiteralPath (Join-Path $target 'old-source.php') -Value 'keep' -NoNewline
    $env:BUILD_SOURCEBRANCH = 'refs/heads/central-server-sync'
    $rejected = $false
    try { & $deploymentScript -SourcePath $source -TargetPath $target -BackupRoot $backups }
    catch { $rejected = $true }
    Assert-Equal $rejected $true 'Wrong branch was not rejected.'
    Assert-Equal (Test-Path $backups) $false 'Wrong branch created backups.'

    $env:BUILD_SOURCEBRANCH = 'refs/heads/main'
    & $deploymentScript -SourcePath $source -TargetPath $target -BackupRoot $backups
    $firstBackup = @(Get-ChildItem -LiteralPath $backups -Directory -Filter 'backup-*')
    Assert-Equal $firstBackup.Count 1 'Expected one completed backup.'
    Assert-Equal (Get-Content -LiteralPath (Join-Path $firstBackup[0].FullName 'public\index.php') -Raw) $target 'Backup did not contain old code.'
    Assert-Equal (Get-Content -LiteralPath (Join-Path $firstBackup[0].FullName '.env') -Raw) $target 'Backup did not contain environment file.'
    Assert-Equal (Get-Content -LiteralPath (Join-Path $target 'public\index.php') -Raw) $source 'Source was not deployed.'
    Assert-Equal (Get-Content -LiteralPath (Join-Path $target 'database\migrations\example.php') -Raw) $source 'Migration source was not deployed.'
    foreach ($file in @('.env', '.env.save', 'auth.json', 'public\hot', 'vendor\keep.php', 'storage\app\upload.txt', 'bootstrap\cache\config.php', 'public\build\manifest.json', 'public\storage\upload.txt', 'database\database.sqlite')) {
        Assert-Equal (Get-Content -LiteralPath (Join-Path $target $file) -Raw) $target "Server-owned file was overwritten: $file"
    }
    Assert-Equal (Test-Path (Join-Path $target 'old-source.php')) $true 'Deployment deleted an existing file.'
    & $deploymentScript -SourcePath $source -TargetPath $target -BackupRoot $backups
    Assert-Equal (@(Get-ChildItem -LiteralPath $backups -Directory -Filter 'backup-*').Count) 2 'Repeated deployment must keep both backups.'

    $blockedBackups = Join-Path $sandbox 'blocked-backups'
    Set-Content -LiteralPath $blockedBackups -Value 'not a directory'
    Set-Content -LiteralPath (Join-Path $source 'public\index.php') -Value 'must-not-deploy' -NoNewline
    $rejected = $false
    try { & $deploymentScript -SourcePath $source -TargetPath $target -BackupRoot $blockedBackups }
    catch { $rejected = $true }
    Assert-Equal $rejected $true 'Invalid backup location was not rejected.'
    Assert-Equal (Get-Content -LiteralPath (Join-Path $target 'public\index.php') -Raw) $source 'Backup failure changed the site.'

    function robocopy.exe {
        $destination = $args[1]
        Set-Content -LiteralPath (Join-Path $destination 'partial.txt') -Value 'partial'
        $global:LASTEXITCODE = 16
    }
    $rejected = $false
    try { & $deploymentScript -SourcePath $source -TargetPath $target -BackupRoot $backups }
    catch { $rejected = $true }
    Assert-Equal $rejected $true 'Partial backup failure did not stop deployment.'
    Assert-Equal (Get-Content -LiteralPath (Join-Path $target 'public\index.php') -Raw) $source 'Partial backup failure changed the site.'
    Assert-Equal (@(Get-ChildItem -LiteralPath $backups -Directory -Filter 'backup-*').Count) 2 'Partial backup failure changed completed backups.'
    Write-Host 'PASS: branch guard, timestamped backups, repeated deployments, protected files, and partial backup failure.'
}
finally {
    $env:BUILD_SOURCEBRANCH = $previousBranch
    if (Test-Path -LiteralPath $sandbox) {
        Remove-Item -LiteralPath $sandbox -Recurse -Force
    }
}
exit 0