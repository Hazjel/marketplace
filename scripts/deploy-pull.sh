#!/bin/sh
# Pull-based deploy for the standalone Oracle VM (docs/oracle-migration.md),
# started every few minutes by deploy/oracle/blukios-deploy.timer. The VM asks
# GitHub; GitHub holds no SSH key or any other secret for the VM.
#
# When origin/main is not the commit recorded as deployed AND its GitHub
# Actions run is green: pull that commit's images, migrate with the new API
# image, and only then check the commit out, recreate the app containers, and
# record the commit once the API and both frontends serve it. A red, running
# or unknown CI run deploys nothing. A step that fails exits non-zero and
# leaves the recorded commit unchanged, so the next run tries again.
#
#   --force   deploy origin/main even when it is the recorded commit (after a
#             `compose down`, for the cutover). CI must still be green; if it
#             is not, nothing is deployed and the exit status is 1, because
#             whoever typed --force expects the application to be up.
#
# State, in a directory only root can write ($STATE_DIRECTORY from the unit):
#   deployed-ok       the last commit verified as serving
#   deployed-commit   the checkout's commit; the API container is created
#                     with it and reports it as "version" in /api/health
#   lock              one deploy at a time (the cutover takes the same lock)
#
# The datastores are not touched here: they are started once, by hand.
set -eu

cd "$(dirname "$0")/.."
# The unit runs as root in a checkout that belongs to the login user.
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0="$PWD"

state=${STATE_DIRECTORY:-/var/lib/blukios-deploy}
base=${HEALTH_BASE_URL:-http://127.0.0.1}
images="api chat-service recommendation-service frontend frontend-seller"
log() { echo "$(date -Is) $*"; }
# Every compose call goes through the wrapper that refuses on the shared host.
compose() { sh deploy/oracle/compose.sh "$@"; }
# One-off container from the image about to be deployed: its own code and
# vendor/, no bind mount.
migrator() {
    MIGRATE_IMAGE="ghcr.io/hazjel/marketplace-api:$sha" compose --profile deploy run --rm --no-deps -T "$@"
}
# PHP for that container: exit 0 if the roles table has a row, 3 if it has none.
# shellcheck disable=SC2016  # $app is PHP's, not the shell's
has_roles='require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); exit(Illuminate\Support\Facades\DB::table("roles")->exists() ? 0 : 3);'

# Writes $sha to the state file $1: a new file, then a rename.
record() {
    tmp=$(mktemp "$1.XXXXXX")
    echo "$sha" > "$tmp"
    chmod 644 "$tmp"   # compose.sh reads it as the login user
    mv "$tmp" "$1"
}

# Seconds until $deadline, never negative.
left() {
    l=$(( deadline - $(date +%s) ))
    [ "$l" -gt 0 ] || l=0
    echo "$l"
}
# curl that takes at most 5 s and never more than the time left.
fetch() {
    t=$(left)
    [ "$t" -le 5 ] || t=5
    [ "$t" -ge 1 ] || return 1
    curl -fs --max-time "$t" "$@"
}
serving() {
    fetch "$base/api/health" | grep -q "\"version\":\"$sha\"" &&
        [ "$(fetch "$base/build-commit.txt")" = "$sha" ] &&
        [ "$(fetch -H 'Host: seller.blukios.store' "$base/build-commit.txt")" = "$sha" ]
}

# In a function so the shell has read all of it before `git reset` replaces
# this file.
main() {
    force=""
    [ "${1:-}" != --force ] || force=1

    # One deploy at a time; the kernel drops the lock when this process ends.
    mkdir -p "$state"
    exec 9> "$state/lock"
    if ! flock -n 9; then
        log "another deploy is running"
        # The timer just tries again; whoever typed --force is told it did nothing.
        [ -z "$force" ] || exit 1
        exit 0
    fi

    # Stops here on the shared host, before anything else talks to Docker.
    compose version > /dev/null

    # 9>&-: fetch starts `git maintenance --detach`, which would inherit the
    # lock and hold it after this script has ended (seen in rehearsal).
    git fetch --quiet origin main 9>&-
    sha=$(git rev-parse origin/main)
    deployed=$(cat "$state/deployed-ok" 2> /dev/null || true)
    if [ "$sha" = "$deployed" ] && [ -z "$force" ]; then
        exit 0
    fi

    # One request per run: the timer is the poll loop. The copy of the status
    # script that answers is the deployed one, not the one about to arrive.
    verdict=$(BUILD_COMMIT="$sha" GHA_WAIT_FOR_RESULT="${GHA_WAIT_FOR_RESULT:-0}" sh ci/github-ci-status.sh)
    if [ "$verdict" != success ]; then
        log "GitHub CI for $sha: ${verdict:-no verdict}. Not deploying."
        [ -z "$force" ] || exit 1
        exit 0
    fi

    log "deploying $sha (serving now: ${deployed:-nothing})"
    # Before anything changes: a missing image stops the deploy here.
    for image in $images; do
        docker pull -q "ghcr.io/hazjel/marketplace-$image:$sha"
    done

    # Migrate with the new image: its own code and vendor/, no bind mount. The
    # same step for a cold start and for an upgrade. If it fails, the checkout,
    # the version marker and every running container are still the old ones.
    if ! migrator migrate; then
        log "FAILED: migration; checkout, version marker and containers are unchanged"
        exit 1
    fi

    # A database without a single role is a new one (a rehearsal on empty
    # volumes): nobody could do anything in it. Seed roles and permissions,
    # and only those (ProductionSeeder creates no account). A restored
    # production database has its roles and is left alone. The API's entrypoint
    # does not do this here: its first-time marker is a tracked file.
    rc=0
    migrator --entrypoint php migrate -r "$has_roles" || rc=$?
    case "$rc" in
        0) ;;
        3)
            log "the database has no roles: seeding roles and permissions (ProductionSeeder)"
            if ! migrator --entrypoint php migrate artisan db:seed \
                '--class=Database\Seeders\ProductionSeeder' --force --no-interaction; then
                log "FAILED: seeding roles; checkout, version marker and containers are unchanged"
                exit 1
            fi ;;
        *)
            log "FAILED: could not read the roles table (exit $rc); checkout, version marker and containers are unchanged"
            exit 1 ;;
    esac

    # Everything the restart needs is in place before anything is stopped.
    for image in $images; do
        docker tag "ghcr.io/hazjel/marketplace-$image:$sha" "marketplace-$image"
    done

    git reset --quiet --hard "$sha"
    record "$state/deployed-commit"   # compose.sh hands it to the API container

    # The vendor volume is filled from the image only when it is created. A
    # run that died after removing it finds no volume here and carries on.
    if [ -n "$deployed" ] && ! git diff --quiet "$deployed" "$sha" -- api-blue/composer.lock; then
        log "composer.lock changed: recreating the vendor volume"
        compose rm -sf api queue reverb scheduler
        vendor=$(docker volume ls -q --filter 'name=^marketplace_api_vendor$')
        [ -z "$vendor" ] || docker volume rm marketplace_api_vendor > /dev/null
    fi

    compose up -d --no-build api queue reverb scheduler frontend frontend-seller \
        chat-service recommendation-service ollama
    # nginx resolves its upstreams once, at start; the recreated ones moved.
    compose up -d --no-build --force-recreate nginx

    # 180 s in total, however slowly the requests fail.
    deadline=$(( $(date +%s) + 180 ))
    until serving; do
        t=$(left)
        if [ "$t" -le 0 ]; then
            log "FAILED: $sha is not serving after 3 minutes"
            compose ps
            exit 1
        fi
        [ "$t" -le 5 ] || t=5
        sleep "$t"
    done

    record "$state/deployed-ok"
    log "deployed $sha"

    # Only the registry names go; marketplace-* keeps the images. The prune
    # then drops the previous deploy's layers (this VM runs nothing else).
    for image in $images; do
        docker rmi "ghcr.io/hazjel/marketplace-$image:$sha" > /dev/null 2>&1 || true
    done
    docker image prune -f > /dev/null 2>&1 || true
}

main "$@"
