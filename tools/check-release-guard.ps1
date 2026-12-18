# check-release-guard.ps1
# QBCMS release guard (see RELEASE-RULES.md R1/R4)
# Usage: powershell -ExecutionPolicy Bypass -File tools/check-release-guard.ps1 [-RepoPath <path>]
# Exit: 0 = pass, 1 = violations found
# NOTE: keep this file pure ASCII so Windows PowerShell 5.1 parses it regardless of codepage.
param(
    [string]$RepoPath = (Join-Path $PSScriptRoot '..')
)

$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path -LiteralPath $RepoPath).Path
$errors = New-Object System.Collections.Generic.List[string]

# File name blacklist (regex on repo-relative path, forward slashes).
# \u5b98\u7f51\u7248 = the Chinese word for "official edition".
$nameBlock = @(
    '(?i)^QBCMS_official_',
    '(?i)official_upgrade',
    '(?i)_official\.',
    '(?i)official_config',
    '\u5b98\u7f51\u7248',
    '(?i)^release/',
    '(?i)^backup/',
    '(?i)^dev_archive/',
    '(?i)^\.dumate/',
    '(?i)\.zip$',
    '(?i)\.tar\.gz$',
    '(?i)\.7z$',
    '(?i)\.rar$'
)

# Content keywords, scanned in tracked text files only.
$contentBlock = @(
    'QBCMS_official_upgrade',
    'QBCMS_official_',
    'qbcms-v[\d.]+-\u5b98\u7f51\u7248',
    'official_upgrade_[\d.]+'
)
$contentExempt = @(
    'RELEASE-RULES.md',
    'tools/check-release-guard.ps1'
)

function Get-GitFiles([string[]]$extraArgs) {
    $gitArgs = @('-C', $repo) + $extraArgs
    $out = & git @gitArgs 2>$null
    if ($LASTEXITCODE -ne 0) { throw "git $($extraArgs -join ' ') failed in $repo" }
    return @($out | Where-Object { $_ -ne '' } | ForEach-Object { $_ -replace '\\', '/' })
}

Write-Host "repo: $repo"

# 1) Tracked files: name rules + content rules
$tracked = Get-GitFiles @('ls-files')
Write-Host "tracked files: $($tracked.Count)"

foreach ($f in $tracked) {
    foreach ($p in $nameBlock) {
        if ($f -match $p) { $errors.Add("INDEX forbidden file: $f  (rule $p)"); break }
    }
    $ext = [System.IO.Path]::GetExtension($f).ToLowerInvariant()
    if ($ext -in @('.md', '.txt', '.json', '.yml', '.yaml', '.html', '.php')) {
        $exempt = $false
        foreach ($e in $contentExempt) { if ($f -eq $e) { $exempt = $true } }
        if ($exempt) { continue }
        $full = Join-Path $repo ($f -replace '/', [System.IO.Path]::DirectorySeparatorChar)
        if (-not (Test-Path -LiteralPath $full)) { continue }
        $text = Get-Content -LiteralPath $full -Raw -Encoding utf8
        if ($null -eq $text) { continue }
        foreach ($p in $contentBlock) {
            if ($text -match $p) { $errors.Add("INDEX content mentions official edition: $f  (rule $p)"); break }
        }
    }
}

# 2) Untracked files that are not ignored (anything that slipped past .gitignore)
$untracked = Get-GitFiles @('ls-files', '-o', '--exclude-standard')
if ($untracked.Count -gt 0) {
    foreach ($f in $untracked) {
        foreach ($p in $nameBlock) {
            if ($f -match $p) { $errors.Add("UNTRACKED release artifact not ignored: $f  (rule $p)"); break }
        }
    }
}

# 3) Release note drafts under docs/, if any
$docsDir = Join-Path $repo 'docs'
if (Test-Path -LiteralPath $docsDir) {
    Get-ChildItem -LiteralPath $docsDir -Recurse -File -Filter *.md -ErrorAction SilentlyContinue | ForEach-Object {
        $rel = $_.FullName.Substring($repo.Length + 1) -replace '\\', '/'
        $text = Get-Content -LiteralPath $_.FullName -Raw -Encoding utf8
        if ($null -eq $text) { return }
        foreach ($p in $contentBlock) {
            if ($text -match $p) { $errors.Add("NOTES release note mentions official edition: $rel  (rule $p)"); break }
        }
    }
}

# Result
if ($errors.Count -eq 0) {
    Write-Host "PASS: 0 errors" -ForegroundColor Green
    exit 0
}
foreach ($e in $errors) { Write-Host "ERROR $e" -ForegroundColor Red }
Write-Host "$($errors.Count) error(s). See RELEASE-RULES.md R1 / R8" -ForegroundColor Red
exit 1
