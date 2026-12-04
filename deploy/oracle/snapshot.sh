#!/bin/sh
# The three steps of the move that decide which data ends up on the VM
# (docs/oracle-migration.md, sections 4 and 7). Each one stops with "STOP" and
# a non-zero status instead of carrying on with something unverified.
#
#   snapshot.sh take
#       On the source, frozen (deploy/oracle/freeze.sh). Runs
#       scripts/backup-db.sh --with-facts and accepts the result only if that
#       run published a new backup: exit 0, or 3 (in place, only
#       ops:backup-done failed). Prints the backup's created_at, which names
#       the backup in the next two steps, and the directory it is in. Run it
#       as the login user: through sudo it refuses, because the backup would
#       go to root's home, where the copy step does not look.
#   snapshot.sh check DIR CREATED_AT
#       DIR holds exactly that backup, whole: created_at matches and every
#       file, facts.txt included, matches SHA256SUMS.
#   snapshot.sh restore DIR CREATED_AT
#       On the VM, as root. Under the deploy lock: checks DIR, stops the stack,
#       removes its databases and uploads, restores DIR, and compares the
#       result with the backup's facts.txt. The application is left stopped.
set -eu

cd "$(dirname "$0")/../.."
given=${BACKUP_DIR:-}
BACKUP_DIR="${BACKUP_DIR:-$HOME/backups/blukios}"
state=${STATE_DIRECTORY:-/var/lib/blukios-deploy}
required="postgres.dump mongo.archive.gz storage.tar.gz created_at facts.txt"
stop() { echo "STOP: $*" >&2; exit 1; }
compose() { sh deploy/oracle/compose.sh "$@"; }   # refuses on the shared host

check() {   # $1 directory, $2 the created_at it must hold
    [ -f "$1/created_at" ] && [ -f "$1/SHA256SUMS" ] || stop "$1 is not a backup with SHA256SUMS"
    [ "$(cat "$1/created_at")" = "$2" ] || stop "$1 holds the backup of '$(cat "$1/created_at")', not '$2'"
    for file in $required; do
        grep -q "  $file\$" "$1/SHA256SUMS" || stop "SHA256SUMS in $1 does not list $file"
    done
    ( cd "$1" && sha256sum -c --quiet SHA256SUMS ) || stop "a file in $1 does not match SHA256SUMS"
}

take() {
    # sudo resets HOME: the default directory would be root's, not the one the
    # copy step reads as the login user (the weekly backup lives there).
    [ -n "$given" ] || [ "$(id -u)" != 0 ] || [ "${SUDO_USER:-root}" = root ] ||
        stop "started through sudo: the backup would go to $BACKUP_DIR, not to $SUDO_USER's backups/blukios, which the copy reads. Run take as $SUDO_USER (sudo -H -u $SUDO_USER ...), or set BACKUP_DIR"
    started=$(date +%s)
    rc=0
    sh scripts/backup-db.sh --with-facts || rc=$?
    case "$rc" in
        0) ;;
        3) echo "backup-db.sh exit 3: the new backup is in place, only ops:backup-done failed. Carrying on." >&2 ;;
        *) stop "backup-db.sh exit $rc: no new backup. latest/ is still an OLDER one; do not copy or restore it" ;;
    esac
    created=$(cat "$BACKUP_DIR/latest/created_at")
    [ "$(date -d "$created" +%s)" -ge "$started" ] || stop "latest/ is from $created, before this run started"
    check "$BACKUP_DIR/latest" "$created"
    echo "SNAPSHOT OK created_at=$created stamp=$(echo "$created" | tr -d ':+-' | cut -c1-15) dir=$(cd "$BACKUP_DIR/latest" && pwd)"
}

restore() {   # $1 directory, $2 the created_at it must hold
    [ "$(id -u)" = 0 ] || stop "restore must run as root (sudo): the containers own the upload directory"
    mkdir -p "$state"
    exec 9> "$state/lock"
    flock -n 9 || stop "a deploy or another restore holds $state/lock; wait for it, do not remove the lock"
    dir=$(cd "$1" && pwd)
    check "$dir" "$2"   # before anything is stopped or removed

    compose down
    for volume in marketplace_postgres_data marketplace_mongo_data marketplace_redis_data; do
        found=$(docker volume ls -q --filter "name=^$volume\$")
        [ -z "$found" ] || docker volume rm "$volume" > /dev/null
    done
    find api-blue/storage/app/public -mindepth 1 ! -name .gitignore -delete
    compose up -d shared-postgres shared-mongo shared-redis
    i=0
    until [ "$(docker inspect -f '{{.State.Health.Status}}' shared-postgres)" = healthy ] &&
        [ "$(docker inspect -f '{{.State.Health.Status}}' shared-mongo)" = healthy ]; do
        i=$((i + 1))
        [ "$i" -le 60 ] || stop "the datastores did not become healthy within 2 minutes"
        sleep 2
    done

    # Credentials are read inside the containers from their own environment;
    # the Mongo one goes through a file there, never through an argument.
    docker exec -i shared-postgres sh -c \
        'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --no-owner --no-privileges --exit-on-error' < "$dir/postgres.dump"
    docker exec shared-mongo sh -c 'umask 077; printf "password: %s\n" "$MONGO_INITDB_ROOT_PASSWORD" > /tmp/restore.yml'
    docker exec -i shared-mongo sh -c \
        'mongorestore --quiet --config /tmp/restore.yml -u "$MONGO_INITDB_ROOT_USERNAME" --authenticationDatabase admin --archive --gzip; rc=$?; rm -f /tmp/restore.yml; exit $rc' \
        < "$dir/mongo.archive.gz"
    tar -xzf "$dir/storage.tar.gz" -C api-blue/storage/app   # as root: keeps the archive's owner

    facts=$(mktemp)
    sh deploy/oracle/snapshot-facts.sh > "$facts"
    diff "$dir/facts.txt" "$facts" || stop "the restored data differs from the backup's facts.txt (lines above). Do not start the application"
    rm -f "$facts"
    echo "RESTORE OK created_at=$2. The application is stopped; start it with: sudo sh scripts/deploy-pull.sh --force"
}

case "${1:-}" in
    take) [ $# -eq 1 ] || stop "usage: snapshot.sh take"; take ;;
    check) [ $# -eq 3 ] || stop "usage: snapshot.sh check DIR CREATED_AT"; check "$2" "$3"; echo "CHECK OK created_at=$3" ;;
    restore) [ $# -eq 3 ] || stop "usage: snapshot.sh restore DIR CREATED_AT"; restore "$2" "$3" ;;
    *) stop "usage: snapshot.sh take | check DIR CREATED_AT | restore DIR CREATED_AT" ;;
esac
