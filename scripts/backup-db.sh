#!/bin/sh
# Weekly dump of Blukios' own databases: Postgres `blukios` in shared-postgres and
# Mongo `blukios_mongo` in shared-mongo (other teams' databases are not touched),
# plus the uploaded files (api-blue/storage/app/public), which are in neither.
# Runs on the server from host cron, in the production checkout; see README "Backups".
# Only ONE backup is kept, in $BACKUP_DIR/latest: each verified run replaces the
# previous one. A run that fails leaves the previous backup untouched.
# latest/SHA256SUMS lists every file, for whoever copies the backup away; the
# staged files are checked against it once more right before they are published.
#
#   --with-facts   also write facts.txt (deploy/oracle/snapshot-facts.sh: row,
#                  document and upload facts of the same moment) into the
#                  backup and into SHA256SUMS. The cutover uses it, so the
#                  facts a restore is compared with belong to this backup.
#
# Exit status: 0 backup in place and recorded; 3 backup in place, but the
# application could not be told (ops:backup-done); anything else: no new
# backup, the previous one is still there.
#
#   20 2 * * 0 cd ~/testingDeploy/marketplace && sh scripts/backup-db.sh >> ~/backups/blukios/backup.log 2>&1
#
# Credentials come from the checkout's .env and are passed to docker by variable
# name or on stdin, never as arguments: `ps` on this shared host shows argv to
# every user.
#
# The owner's laptop pulls latest/ weekly (scripts/pull-backup.ps1), so a lost
# server disk does not take the only copy with it.
set -eu
umask 077   # dumps hold buyers' names, addresses and phone numbers; uploads, their photos

cd "$(dirname "$0")/.."
BACKUP_DIR="${BACKUP_DIR:-$HOME/backups/blukios}"
files="postgres.dump mongo.archive.gz storage.tar.gz created_at"
case "${1:-}" in
    --with-facts) files="$files facts.txt" ;;
    "") ;;
    *) echo "usage: $0 [--with-facts]" >&2; exit 2 ;;
esac

# Read one key from .env without sourcing it (values are not shell-quoted).
env_val() { sed -n "s/^$1=//p" .env | tail -n 1 | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/"; }

PG_CONTAINER="$(env_val DB_HOST)";             PG_CONTAINER="${PG_CONTAINER:-shared-postgres}"
PG_DB="$(env_val DB_DATABASE)";                PG_DB="${PG_DB:-blukios}"
PG_USER="$(env_val DB_USERNAME)"
MONGO_CONTAINER="$(env_val DB_MONGO_HOST)";    MONGO_CONTAINER="${MONGO_CONTAINER:-shared-mongo}"
MONGO_DB="$(env_val DB_MONGO_DATABASE)";       MONGO_DB="${MONGO_DB:-blukios_mongo}"
MONGO_USER="$(env_val DB_MONGO_USERNAME)"
MONGO_AUTH_DB="$(env_val DB_MONGO_AUTHENTICATION_DATABASE)"; MONGO_AUTH_DB="${MONGO_AUTH_DB:-admin}"

mkdir -p "$BACKUP_DIR"
# One run at a time: cron and a backup started by hand share .partial.
exec 9> "$BACKUP_DIR/.lock"
if ! flock -n 9; then
    echo "backup lain sedang berjalan; tunggu sampai selesai" >&2
    exit 1
fi
# A run that was killed between the two renames at the end left the good
# backup in .previous: put it back before anything else.
if [ ! -d "$BACKUP_DIR/latest" ] && [ -d "$BACKUP_DIR/.previous" ]; then
    mv "$BACKUP_DIR/.previous" "$BACKUP_DIR/latest"
fi

work="$BACKUP_DIR/.partial"
rm -rf "$work"   # leftover of a run that was killed
mkdir -p "$work"
trap 'rm -rf "$work"' EXIT
echo "$(date -Is) backup mulai"

# Postgres: custom format (compressed, restorable table by table with pg_restore).
PGPASSWORD="$(env_val DB_PASSWORD)" docker exec -e PGPASSWORD "$PG_CONTAINER" \
    pg_dump -U "$PG_USER" -d "$PG_DB" -Fc > "$work/postgres.dump"
# Restore drill: a dump only counts if it restores. Load it into a throwaway
# Postgres (same image as production, no network, gone afterwards) and require
# the users table back. shared-postgres is not touched.
drill="blukios-restore-drill-$$"
trap 'docker rm -f "$drill" > /dev/null 2>&1; rm -rf "$work"' EXIT
# Data dir in RAM: initdb on this host's slow shared disk took over 60 s and
# failed every drill from 2026-10-04 to 2026-10-18. The drill is thrown away, so
# nothing needs to reach the disk.
docker run -d --rm --name "$drill" --network none -e POSTGRES_HOST_AUTH_METHOD=trust \
    --tmpfs /var/lib/postgresql/data:rw,size=512m \
    "$(docker inspect -f '{{.Config.Image}}' "$PG_CONTAINER")" > /dev/null
# TCP, not the socket: the image's init server answers on the socket and then restarts.
i=0; until docker exec "$drill" pg_isready -q -h 127.0.0.1 -U postgres; do
    i=$((i + 1)); [ "$i" -le 180 ] || { echo "restore drill: Postgres tidak siap" >&2; exit 1; }; sleep 1
done
docker exec -i "$drill" pg_restore -U postgres -d postgres --no-owner --no-privileges --exit-on-error \
    < "$work/postgres.dump"
users="$(docker exec "$drill" psql -U postgres -Atc 'select count(*) from users')"
[ "$users" -gt 0 ] || { echo "restore drill: tabel users kosong setelah restore" >&2; exit 1; }
docker rm -f "$drill" > /dev/null
echo "restore drill ok: $users users"

# Mongo: the password goes in a config file read from stdin, not on the command line.
printf "password: '%s'\n" "$(env_val DB_MONGO_PASSWORD | sed "s/'/''/g")" |
    docker exec -i "$MONGO_CONTAINER" mongodump --config=/dev/stdin --quiet \
        --username="$MONGO_USER" --authenticationDatabase="$MONGO_AUTH_DB" \
        --db="$MONGO_DB" --archive --gzip > "$work/mongo.archive.gz"
gzip -t "$work/mongo.archive.gz"

# Uploaded files (product photos, store logos): the public disk nginx serves as
# /storage. tar fails, and with it the run, if a file changes while it is read.
tar -czf "$work/storage.tar.gz" -C api-blue/storage/app public
tar -tzf "$work/storage.tar.gz" > /dev/null

case "$files" in
    *facts.txt) sh deploy/oracle/snapshot-facts.sh > "$work/facts.txt" ;;
esac

date -Is > "$work/created_at"
# shellcheck disable=SC2086  # $files is a fixed list of names
( cd "$work" && sha256sum $files > SHA256SUMS )
# What is about to be published must still be what was hashed.
( cd "$work" && sha256sum -c --quiet SHA256SUMS )

# Verified: only now replace the old backup. If the new one cannot be moved
# into place, the old one goes straight back.
rm -rf "$BACKUP_DIR/.previous"
if [ -d "$BACKUP_DIR/latest" ]; then
    mv "$BACKUP_DIR/latest" "$BACKUP_DIR/.previous"
fi
if ! mv "$work" "$BACKUP_DIR/latest"; then
    if [ -d "$BACKUP_DIR/.previous" ]; then
        mv "$BACKUP_DIR/.previous" "$BACKUP_DIR/latest"
    fi
    echo "backup GAGAL dipasang; backup sebelumnya tetap di latest/" >&2
    exit 1
fi
trap - EXIT
rm -rf "$BACKUP_DIR/.previous"
echo "$(date -Is) backup selesai: $(du -sh "$BACKUP_DIR/latest" | cut -f1)"

# The backup is in place whatever happens below. Only a verified dump counts;
# ops:check emails when this goes stale (config/ops.php).
if ! docker exec -u www-data blue-api php artisan ops:backup-done; then
    echo "backup SUDAH terpasang, tetapi ops:backup-done gagal: ops:check akan menganggapnya basi" >&2
    exit 3
fi
