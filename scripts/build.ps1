<#
.SYNOPSIS
Build the installable WordPress ZIP file for YS CACHE.

.DESCRIPTION
The build copies only the runtime files listed below to dist/ys-cache.zip by default.
Before packaging it runs tools/php80-lint.php with the PHP given by -Php (the PHP 8.5 command-line binary, not php-cgi
or phpdbg): the files the early cache loads before WordPress must keep PHP 8.0 syntax, and the build stops when the
check finds PHP 8.1+ syntax or functions, or does not end with its "no PHP 8.1+ syntax or functions" summary.

.EXAMPLE
pwsh -NoProfile -File .\scripts\build.ps1

.EXAMPLE
pwsh -NoProfile -File .\scripts\build.ps1 -OutputDirectory C:\builds\ys-cache

.EXAMPLE
pwsh -NoProfile -File .\scripts\build.ps1 -Php C:\php85\php.exe
#>
[CmdletBinding()]
param(
    [string] $OutputDirectory = (Join-Path $PSScriptRoot '..\dist'),
    [string] $Php = 'php'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.IO.Compression.FileSystem

$projectRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path

# The early cache reader (templates/early-cache.php and the src files it loads, listed in tools/php80-lint.php) runs before
# WordPress on sites that may still use PHP 8.0, while the tests only run PHP 8.5. Stop before packaging when the check finds
# PHP 8.1+ syntax or functions in those files, or cannot check them. The exit code alone is not enough: phpdbg compiles the
# script without running it and exits with 0, so the last line must be the summary of a clean check.
$lint = @(& $Php (Join-Path $projectRoot 'tools/php80-lint.php'))
$lintExitCode = $LASTEXITCODE
$lint | ForEach-Object { Write-Host $_ }
if ($lintExitCode -ne 0 -or $lint.Count -eq 0 -or $lint[-1] -notmatch 'no PHP 8\.1\+ syntax or functions') {
    throw "tools/php80-lint.php did not pass (exit code $lintExitCode). The drop-in files must keep PHP 8.0 syntax; run the check with the PHP 8.5 command-line binary (php)."
}

$mainFiles = @(
    'LICENSE',
    'README.md',
    'README.zh-TW.md',
    'docs/cache-integrations.md',
    'docs/nginx-cache.md',
    'ys-cache.php',
    'assets/css/ys-cache-admin.css',
    'assets/css/ys-cache-carousel.css',
    'assets/js/ys-cache-carousel.js',
    'assets/js/ys-cache-admin.js',
    'assets/js/ys-cache-admin-bar.js',
    'assets/js/ys-cache-import.js',
    'assets/js/ys-cache-takeover.js',
    'languages/ys-cache-zh_TW.mo',
    'src/Admin/YSCacheAdmin.php',
    'src/Admin/YSCacheAdminBar.php',
    'src/Admin/YSCacheImportAdmin.php',
    'src/Admin/YSCachePostAdmin.php',
    'src/Admin/YSCacheReaderNotice.php',
    'src/Admin/YSCacheTakeover.php',
    'src/Database/YSCacheSettingsRepo.php',
    'src/Migration/YSCacheImport.php',
    'src/Migration/YSCacheImportSettings.php',
    'src/Migration/YSCacheMigrationState.php',
    'src/YSCache.php',
    'src/YSCacheAliases.php',
    'src/YSCacheAssetOptimization.php',
    'src/YSCacheCatchUp.php',
    'src/YSCacheCdnDiscovery.php',
    'src/YSCacheClears.php',
    'src/YSCacheCli.php',
    'src/YSCacheDropin.php',
    'src/YSCacheEarly.php',
    'src/YSCacheEarlyOutput.php',
    'src/YSCacheEarlyRequest.php',
    'src/YSCacheEarlyStore.php',
    'src/YSCacheEmptyCart.php',
    'src/YSCacheCarousel.php',
    'src/YSCacheEnhanceIntegration.php',
    'src/YSCacheEnhancePurge.php',
    'src/YSCacheIntegrations.php',
    'src/YSCacheInvalidation.php',
    'src/YSCacheLiteSpeed.php',
    'src/YSCacheNginx.php',
    'src/YSCachePrefetch.php',
    'src/YSCacheOptions.php',
    'src/YSCachePreload.php',
    'src/YSCachePreloadRules.php',
    'src/YSCachePreloadToken.php',
    'src/YSCachePrune.php',
    'src/YSCacheProviders.php',
    'src/YSCachePublicForms.php',
    'src/YSCacheSiteHealth.php',
    'src/YSCacheSitemaps.php',
    'src/YSCacheStorage.php',
    'src/YSCacheTagIndex.php',
    'src/YSCacheTags.php',
    'src/YSCacheUpkeep.php',
    'src/YSCacheWpConfig.php',
    'src/autoload.php',
    'templates/admin/settings.php',
    'templates/cached-page.php',
    'templates/early-cache.php',
    'vendor/autoload.php'
)
$hubFiles = @(
    'composer.json',
    'index.php',
    'ys-plugin-hub-client.php',
    'assets/css/ys-marketplace.css',
    'assets/js/ys-marketplace.js',
    'src/Admin/YSHubRestController.php',
    'src/Admin/YSToolboxBrandingCompatibility.php',
    'src/Admin/YSToolboxLabelPass.php',
    'src/Admin/YSToolboxMenuLabel.php',
    'src/Admin/YSToolboxMenuNormalizer.php',
    'src/Database/YSHubClientLogRepo.php',
    'src/Database/YSHubClientSettingsRepo.php',
    'src/Database/YSHubClientTableMaker.php',
    'src/Http/YSCircuitBreaker.php',
    'src/Http/YSHubApiClient.php',
    'src/Marketplace/YSMarketplaceInstaller.php',
    'src/Marketplace/YSMarketplacePage.php',
    'src/Registry/YSEndpointRegistry.php',
    'src/Updater/YSPluginInfo.php',
    'src/Updater/YSUpdateChecker.php',
    'src/YSPluginHubClient.php',
    'templates/logs-page.php',
    'templates/marketplace-page.php'
)
$hubRoot = Join-Path $projectRoot 'vendor/yangsheep/ys-plugin-hub-client'
$actualHubFiles = Get-ChildItem -LiteralPath $hubRoot -Recurse -File | ForEach-Object {
    [System.IO.Path]::GetRelativePath($hubRoot, $_.FullName).Replace('\', '/')
}
$hubChanges = Compare-Object $hubFiles $actualHubFiles
if ($hubChanges) {
    throw "The Hub Client file list changed. Review the package allowlist before rebuilding."
}
$mainFiles += $hubFiles | ForEach-Object { 'vendor/yangsheep/ys-plugin-hub-client/' + $_ }
$optimizerPrefix = 'vendor/ys-cache-optimizer/peast'
$optimizerRoot = Join-Path $projectRoot $optimizerPrefix
$optimizerFiles = @(Get-ChildItem -LiteralPath $optimizerRoot -File -Recurse | ForEach-Object {
    [System.IO.Path]::GetRelativePath($optimizerRoot, $_.FullName).Replace('\', '/')
})
if ($optimizerFiles -notcontains 'LICENSE' -or $optimizerFiles -notcontains 'README.md' -or
    $optimizerFiles -notcontains 'src/Peast.php' -or ($optimizerFiles | Where-Object { $_ -notmatch '^(?:LICENSE|README\.md|src/[A-Za-z0-9_/]+\.php)$' })) {
    throw 'The optimizer dependency contains unexpected files or is missing required source.'
}
$mainFiles += $optimizerFiles | ForEach-Object { "$optimizerPrefix/$_" }
# Every file the plugin loads at run time must be on the list. The list above is only checked for files that exist, and
# the autoloader skips a missing class file silently, so a class left off the list would only fail when a site used it.
# Translation sources (.po) stay out of the package.
$runtimeFiles = @(Get-ChildItem -LiteralPath $projectRoot -File -Filter '*.php' | ForEach-Object { $_.Name })
foreach ($directory in 'assets', 'languages', 'src', 'templates') {
    $runtimeFiles += Get-ChildItem -LiteralPath (Join-Path $projectRoot $directory) -File -Recurse | ForEach-Object {
        [System.IO.Path]::GetRelativePath($projectRoot, $_.FullName).Replace('\', '/')
    }
}
$unlisted = @($runtimeFiles | Where-Object { $_ -notmatch '^languages/[^/]+\.po$' -and $mainFiles -notcontains $_ })
if ($unlisted.Count -gt 0) {
    throw "Runtime files are missing from the package list: $($unlisted -join ', ')"
}
function Get-ArchiveEntries {
    param([string] $Slug, [string] $SourceRoot, [string[]] $RelativePaths)

    $root = Get-Item -LiteralPath $SourceRoot -Force
    if ($root.Attributes -band [System.IO.FileAttributes]::ReparsePoint) {
        throw "The source root is a linked directory. $SourceRoot"
    }

    foreach ($relativePath in $RelativePaths) {
        $sourceFile = Get-Item -LiteralPath (Join-Path $SourceRoot $relativePath) -Force
        if ($sourceFile.PSIsContainer -or ($sourceFile.Attributes -band [System.IO.FileAttributes]::ReparsePoint)) {
            throw "Expected a regular runtime file. $($sourceFile.FullName)"
        }

        $parent = $sourceFile.Directory
        while ($parent.FullName -ne $root.FullName) {
            if ($parent.Attributes -band [System.IO.FileAttributes]::ReparsePoint) {
                throw "A runtime file uses a linked directory. $($parent.FullName)"
            }
            $parent = $parent.Parent
        }

        [PSCustomObject] @{ Path = $sourceFile.FullName; Entry = "$Slug/$relativePath" }
    }
}

function Write-PluginArchive {
    param([string] $Destination, [PSCustomObject[]] $Entries)

    $temporaryFile = Join-Path (Split-Path -Parent $Destination) ('.ys-cache-' + [Guid]::NewGuid().ToString('N') + '.zip')
    try {
        $archive = [System.IO.Compression.ZipFile]::Open($temporaryFile, [System.IO.Compression.ZipArchiveMode]::Create)
        try {
            foreach ($file in $Entries) {
                [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
                    $archive, $file.Path, $file.Entry, [System.IO.Compression.CompressionLevel]::Optimal
                )
            }
        }
        finally {
            $archive.Dispose()
        }
        Move-Item -LiteralPath $temporaryFile -Destination $Destination -Force
    }
    finally {
        if (Test-Path -LiteralPath $temporaryFile -PathType Leaf) {
            Remove-Item -LiteralPath $temporaryFile -Force
        }
    }
}

$mainEntries = @(Get-ArchiveEntries -Slug 'ys-cache' -SourceRoot $projectRoot -RelativePaths $mainFiles)
$buildDirectory = New-Item -Path $OutputDirectory -ItemType Directory -Force
$mainZip = Join-Path $buildDirectory.FullName 'ys-cache.zip'

Write-PluginArchive -Destination $mainZip -Entries $mainEntries
Get-Item -LiteralPath $mainZip | Select-Object Name, Length, FullName
