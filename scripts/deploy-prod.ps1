param(
    [Parameter(Mandatory = $true)][string]$SourcePath,
    [string]$TargetPath = 'D:\pos-central',
    [string]$BackupRoot = 'D:\pos-central-backups'
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

function Invoke-CopyTree {
    param([string]$Source, [string]$Destination, [string[]]$ExtraArguments = @())
    $copyOutput = & robocopy.exe $Source $Destination /E /COPY:DAT /DCOPY:DA /XJ /SL /R:1 /W:1 /NFL /NDL /NJH /NJS /NP @ExtraArguments 2>&1
    if ($LASTEXITCODE -ge 8) {
        throw "Robocopy failed with exit code ${LASTEXITCODE}: $($copyOutput -join [Environment]::NewLine)"
    }
}

function New-PrivateBackupRoot {
    param([string]$Path)
    if (Test-Path -LiteralPath $Path) {
        if (-not (Test-Path -LiteralPath $Path -PathType Container)) {
            throw 'Backup root must be a directory.'
        }
        return
    }
    $directory = New-Item -ItemType Directory -Path $Path
    $permissions = New-Object System.Security.AccessControl.DirectorySecurity
    $permissions.SetAccessRuleProtection($true, $false)
    $identities = @(
        [System.Security.Principal.WindowsIdentity]::GetCurrent().User,
        (New-Object System.Security.Principal.SecurityIdentifier('S-1-5-18')),
        (New-Object System.Security.Principal.SecurityIdentifier('S-1-5-32-544'))
    )
    foreach ($identity in $identities) {
        $rule = New-Object System.Security.AccessControl.FileSystemAccessRule(
            $identity, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow'
        )
        $permissions.AddAccessRule($rule)
    }
    Set-Acl -LiteralPath $directory.FullName -AclObject $permissions
}

if ($env:BUILD_SOURCEBRANCH -ne 'refs/heads/main') {
    throw 'Production deployment is allowed only from main.'
}
Get-Command robocopy.exe -ErrorAction Stop | Out-Null
$source = (Resolve-Path -LiteralPath $SourcePath).ProviderPath.TrimEnd('\')
$target = (Resolve-Path -LiteralPath $TargetPath).ProviderPath.TrimEnd('\')
$backup = [System.IO.Path]::GetFullPath($BackupRoot).TrimEnd('\')
foreach ($required in @('artisan', 'composer.json', 'public\index.php')) {
    if (-not (Test-Path -LiteralPath (Join-Path $source $required) -PathType Leaf)) {
        throw "Incomplete source artifact: missing $required."
    }
}
if (-not (Test-Path -LiteralPath (Join-Path $target '.env') -PathType Leaf)) {
    throw 'Destination must already contain a server-owned .env file.'
}
foreach ($pair in @(@($source, $target), @($source, $backup), @($target, $backup))) {
    if ($pair[0] -eq $pair[1] -or $pair[0].StartsWith($pair[1] + '\', [StringComparison]::OrdinalIgnoreCase) -or $pair[1].StartsWith($pair[0] + '\', [StringComparison]::OrdinalIgnoreCase)) {
        throw 'Source, destination, and backup directories must be separate, non-nested paths.'
    }
}
if ((Get-Item -LiteralPath $source).Attributes -band [IO.FileAttributes]::ReparsePoint -or
    (Get-Item -LiteralPath $target).Attributes -band [IO.FileAttributes]::ReparsePoint -or
    (Get-ChildItem -LiteralPath $source -Force -Recurse | Where-Object { $_.Attributes -band [IO.FileAttributes]::ReparsePoint })) {
    throw 'Source must be a regular file tree and destination must not be a junction or symlink.'
}
New-PrivateBackupRoot -Path $backup
if ((Get-Item -LiteralPath $backup).Attributes -band [IO.FileAttributes]::ReparsePoint) {
    throw 'Backup root must not be a junction or symlink.'
}

$deploymentLock = $null
try {
    $deploymentLock = [System.IO.File]::Open((Join-Path $backup '.deploy.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
    $label = [DateTime]::UtcNow.ToString('yyyyMMddTHHmmssfffZ') + '-' + [Guid]::NewGuid().ToString('N')
    $pending = Join-Path $backup ('.pending-' + $label)
    $completed = Join-Path $backup ('backup-' + $label)
    New-Item -ItemType Directory -Path $pending | Out-Null
    Invoke-CopyTree -Source $target -Destination $pending
    Move-Item -LiteralPath $pending -Destination $completed
    Write-Host "BACKUP COMPLETE: $completed"

    $protectedDirectories = @(
        '.git', 'vendor', 'node_modules', 'storage', 'bootstrap\cache',
        'public\build', 'public\storage'
    )
    $excludedDirectories = @()
    foreach ($relative in $protectedDirectories) {
        $excludedDirectories += (Join-Path $source $relative)
        $excludedDirectories += (Join-Path $target $relative)
    }
    $copyArguments = @('/XD') + $excludedDirectories + @('/XF', '.env*', 'auth.json', 'hot', '*.sqlite*')
    Invoke-CopyTree -Source $source -Destination $target -ExtraArguments $copyArguments
    Write-Host 'SOURCE DEPLOYMENT COMPLETE. No dependencies, migrations, caches, services, or HTTP checks were run. No automatic rollback.'
}
finally {
    if ($null -ne $deploymentLock) {
        $deploymentLock.Dispose()
    }
}
exit 0