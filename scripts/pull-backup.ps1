# Copies the server's single verified backup (~/backups/blukios/latest) to this
# laptop, replacing the previous copy. Run weekly by Windows Task Scheduler; see
# README "Backups". The copy on the laptop is replaced only by a complete one:
# every file the server lists in SHA256SUMS must arrive and match. Anything
# else exits 1, keeps the copy that is here and says why in the log.
#
# -Remote is the SSH user@host of the server that holds the backup. The default
# is the current server; after the move (docs/oracle-migration.md) pass the
# Oracle VM, or set BLUKIOS_BACKUP_REMOTE for the scheduled task's account.
param(
    [string]$Remote = $(if ($env:BLUKIOS_BACKUP_REMOTE) { $env:BLUKIOS_BACKUP_REMOTE } else { 'fatihtesting@100.77.244.19' })
)
$ErrorActionPreference = 'Stop'
$dest = Join-Path $env:USERPROFILE 'backups\blukios'
$tmp = "$dest.partial"
$old = "$dest.previous"
$log = Join-Path $env:USERPROFILE 'backups\blukios-pull.log'

function Stop-Pull([string]$why) {
    Remove-Item $tmp -Recurse -Force -ErrorAction SilentlyContinue
    "$(Get-Date -Format s) NOT replaced, the copy here is kept ($Remote): $why" | Add-Content $log
    exit 1
}

# A run that was interrupted between the two moves at the end left the good
# copy in .previous: put it back before anything else.
if (-not (Test-Path $dest) -and (Test-Path $old)) { [System.IO.Directory]::Move($old, $dest) }

if (Test-Path $tmp) { Remove-Item $tmp -Recurse -Force }
New-Item -ItemType Directory -Path $tmp | Out-Null

scp -q -o BatchMode=yes "${Remote}:backups/blukios/latest/*" $tmp
if ($LASTEXITCODE -ne 0) { Stop-Pull 'scp failed' }
foreach ($f in 'postgres.dump', 'mongo.archive.gz', 'created_at') {
    if (-not (Test-Path (Join-Path $tmp $f))) { Stop-Pull "$f is missing" }
}

$sums = Join-Path $tmp 'SHA256SUMS'
if (Test-Path $sums) {
    # Format of sha256sum: "<hex>  <name>".
    $listed = @{}
    foreach ($line in (Get-Content $sums | Where-Object { $_.Trim() })) {
        $hash, $name = $line -split '\s+\*?', 2
        $listed[$name] = $hash
    }
    foreach ($name in @('postgres.dump', 'mongo.archive.gz', 'storage.tar.gz', 'created_at')) {
        $file = Join-Path $tmp $name
        if (-not $listed.ContainsKey($name)) { Stop-Pull "SHA256SUMS does not list $name" }
        if (-not (Test-Path $file)) { Stop-Pull "$name is missing" }
        if ((Get-FileHash $file -Algorithm SHA256).Hash -ne $listed[$name]) { Stop-Pull "$name does not match SHA256SUMS" }
    }
    $kind = 'verified against SHA256SUMS, with uploads'
}
elseif (Test-Path (Join-Path $dest 'SHA256SUMS')) {
    # Backups made before the server wrote SHA256SUMS have no uploads and cannot
    # be checked. One of those never replaces a verified copy.
    Stop-Pull 'old-format backup (no SHA256SUMS) while the copy here is a verified one'
}
else {
    $kind = 'OLD FORMAT: not verified, WITHOUT uploads'
}

# Swap. The copy that is here is moved aside, never deleted first; if the new
# one cannot be moved into place, the old one goes straight back.
# Directory.Move is a plain rename: it works or it changes nothing. Move-Item
# falls back to copy-then-delete and can leave half a directory behind.
if (Test-Path $old) { Remove-Item $old -Recurse -Force }
if (Test-Path $dest) { [System.IO.Directory]::Move($dest, $old) }
try { [System.IO.Directory]::Move($tmp, $dest) }
catch {
    if (Test-Path $old) { [System.IO.Directory]::Move($old, $dest) }
    Stop-Pull "could not move the new copy into place: $($_.Exception.Message)"
}
if (Test-Path $old) { Remove-Item $old -Recurse -Force }
"$(Get-Date -Format s) copied backup from $(Get-Content (Join-Path $dest 'created_at')) on $Remote, $kind" | Add-Content $log
