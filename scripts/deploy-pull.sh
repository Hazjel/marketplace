#!/bin/sh
# Pull-based deploy for the standalone Oracle VM (docs/oracle-migration.md),
# started every few minutes by deploy/oracle/blukios-deploy.timer. The VM asks
# GitHub; GitHub holds no SSH key or any other secret for the VM.
#
# When origin/main is not the commit recorded as deployed AND its GitHub
# Actions run is green: pull that commit's images, check the commit out,
# migrate, recreate the app containers, and record the commit once the API and
# both frontends serve it. A red, running or unknown CI run deploys nothing. A
# step that fails exits non-zero and leaves the recorded commit unchanged, so
# the next run tries again.
#
# State (the same files the Jenkins Deploy stage writes):
#   api-blue/storage/app/deployed-commit   what /api/health reports as "version"
#   api-blue/storage/app/deployed-ok       the last commit verified as serving
#
# The datastores are not touched here: they are started once, by hand.
set -eu

cd "$(dirname "$0")/.."
export COMPOSE_FILE=docker-compose.yml:docker-compose.oracle.yml
# The unit runs as root in a checkout that belongs to the login user.
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0="$PWD"

state=api-blue/storage/app
base=${HEALTH_BASE_URL:-http://127.0.0.1}
images="api chat-service recommendation-service frontend frontend-seller"
log() { echo "$(date -Is) $*"; }

serving() {
    curl -fs --max-time 5 "$base/api/health" | grep -q "\"version\":\"$sha\"" &&
        [ "$(curl -fs --max-time 5 "$base/build-commit.txt")" = "$sha" ] &&
        [ "$(curl -fs --max-time 5 -H 'Host: seller.blukios.store' "$base/build-commit.txt")" = "$sha" ]
}

# In a function so the shell has read all of it before `git reset` replaces
# this file.
main() {
    # One deploy at a time; the kernel drops the lock when this process ends.
    exec 9> .git/deploy-pull.lock
    if ! flock -n 9; then
        log "another deploy is running"
        exit 0
    fi

    # docker-compose.oracle.yml reuses the container names of the old shared
    # host's datastores, which belong to other tenants there.
    if docker network inspect shared-infra-net > /dev/null 2>&1; then
        log "shared-infra-net exists: this is the old shared host, not the Oracle VM. Refusing." >&2
        exit 1
    fi

    # 9>&-: fetch starts `git maintenance --detach`, which would inherit the
    # lock and hold it after this script has ended (seen in rehearsal).
    git fetch --quiet origin main 9>&-
    sha=$(git rev-parse origin/main)
    deployed=$(cat "$state/deployed-ok" 2> /dev/null || true)
    [ "$sha" != "$deployed" ] || exit 0

    # One request per run: the timer is the poll loop. The copy of the status
    # script that answers is the deployed one, not the one about to arrive.
    verdict=$(BUILD_COMMIT="$sha" GHA_WAIT_FOR_RESULT="${GHA_WAIT_FOR_RESULT:-0}" sh ci/github-ci-status.sh)
    if [ "$verdict" != success ]; then
        log "GitHub CI for $sha: ${verdict:-no verdict}. Not deploying."
        exit 0
    fi

    log "deploying $sha (serving now: ${deployed:-nothing})"
    # Before anything changes: a missing image stops the deploy here.
    for image in $images; do
        docker pull -q "ghcr.io/hazjel/marketplace-$image:$sha"
    done

    git reset --quiet --hard "$sha"
    echo "$sha" > "$state/deployed-commit.tmp"
    mv "$state/deployed-commit.tmp" "$state/deployed-commit"

    # ./api-blue is bind-mounted, so the new code is already live in the old
    # containers: migrate now, and stop before touching them if that fails.
    # As www-data: a log file created by root stops php-fpm, the queue and the
    # scheduler from logging until the next day's file.
    if [ -n "$(docker compose ps -q --status running api)" ]; then
        if ! docker compose exec -T -u www-data api php artisan migrate --force --no-interaction; then
            log "FAILED: migration; containers left as they were"
            exit 1
        fi
    else
        log "api is not running; its entrypoint migrates on start"
    fi

    # The vendor volume is filled from the image only when it is created.
    if [ -n "$deployed" ] && ! git diff --quiet "$deployed" "$sha" -- api-blue/composer.lock; then
        log "composer.lock changed: recreating the vendor volume"
        docker compose rm -sf api queue reverb scheduler
        docker volume rm marketplace_api_vendor
    fi

    for image in $images; do
        docker tag "ghcr.io/hazjel/marketplace-$image:$sha" "marketplace-$image"
    done
    docker compose up -d --no-build api queue reverb scheduler frontend frontend-seller \
        chat-service recommendation-service ollama
    # nginx resolves its upstreams once, at start; the recreated ones moved.
    docker compose up -d --no-build --force-recreate nginx

    i=0
    until serving; do
        i=$((i + 1))
        if [ "$i" -ge 36 ]; then
            log "FAILED: $sha is not serving after 3 minutes"
            docker compose ps
            exit 1
        fi
        sleep 5
    done

    echo "$sha" > "$state/deployed-ok.tmp"
    mv "$state/deployed-ok.tmp" "$state/deployed-ok"
    log "deployed $sha"

    # Only the registry names go; marketplace-* keeps the images. The prune
    # then drops the previous deploy's layers (this VM runs nothing else).
    for image in $images; do
        docker rmi "ghcr.io/hazjel/marketplace-$image:$sha" > /dev/null 2>&1 || true
    done
    docker image prune -f > /dev/null 2>&1 || true
}

main
