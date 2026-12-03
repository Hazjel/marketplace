# Copies the server's single verified backup (~/backups/blukios/latest) to this
# laptop, replacing the previous copy. Run weekly by Windows Task Scheduler; see
# README "Backups". A failed copy leaves the previous one in place.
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

if (Test-Path $tmp) { Remove-Item $tmp -Recurse -Force }
New-Item -ItemType Directory -Path $tmp | Out-Null

scp -q -o BatchMode=yes "${Remote}:backups/blukios/latest/*" $tmp
if ($LASTEXITCODE -ne 0) { Remove-Item $tmp -Recurse -Force; exit 1 }
foreach ($f in 'postgres.dump', 'mongo.archive.gz', 'created_at') {
    if (-not (Test-Path (Join-Path $tmp $f))) { Remove-Item $tmp -Recurse -Force; exit 1 }
}

if (Test-Path $dest) { Remove-Item $dest -Recurse -Force }
Move-Item $tmp $dest
# storage.tar.gz (uploaded files) exists only in backups made since the server script writes it.
$uploads = if (Test-Path (Join-Path $dest 'storage.tar.gz')) { 'with uploads' } else { 'WITHOUT uploads' }
"$(Get-Date -Format s) copied backup from $(Get-Content (Join-Path $dest 'created_at')) on $Remote, $uploads" |
    Add-Content (Join-Path $env:USERPROFILE 'backups\blukios-pull.log')
