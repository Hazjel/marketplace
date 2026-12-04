#!/bin/sh
# Freezes the Blukios stack of this checkout before its data is copied away:
# the current server before the cutover, the VM before a rollback (the
# container names are the same on both). In this order, because the order is
# the point (docs/oracle-migration.md, section 7):
#
#   1. maintenance mode: the API answers 503, so no request creates a job
#   2. the scheduler stops: it dispatches jobs too
#   3. the queue is drained by a worker started with --force. The regular
#      worker pauses in maintenance mode, so waiting for it would never end
#   4. pending, delayed and reserved must all be 0; then the worker stops
#   5. no checkout in the last 24 hours, so Redis holds no idempotency result
#      a customer's retry could still need (Redis itself is not copied)
#
# Exit status: 0 frozen; 4 frozen, but step 5 found checkouts (read the
# runbook before going on); 5 frozen, but step 5 could not count them (do not
# go on); anything else: not frozen, a line says why.
# Run it again after fixing the cause: every step can be repeated.
set -eu

cd "$(dirname "$0")/../.."
# Same reader as scripts/backup-db.sh.
env_val() { sed -n "s/^$1=//p" .env | tail -n 1 | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/"; }
or() { if [ -n "$1" ]; then echo "$1"; else echo "$2"; fi; }
artisan() { docker exec -u www-data blue-api php artisan "$@"; }
# "pending delayed reserved", from the three lines queue:monitor prints.
counts() { artisan queue:monitor redis:default | awk '/Pending jobs|Delayed jobs|Reserved jobs/ {printf "%s ", $NF}'; }

echo "1/5 maintenance mode"
artisan down --retry=60

echo "2/5 stopping the scheduler"
docker stop blue-scheduler > /dev/null

echo "3/5 draining the queue with a worker that runs in maintenance mode"
artisan queue:work --force --stop-when-empty --tries=3 --timeout=90

echo "4/5 waiting for pending, delayed and reserved to be 0"
i=0
until left=$(counts); [ "$left" = "0 0 0 " ]; do
    i=$((i + 1))
    if [ "$i" -gt 30 ]; then
        echo "STOP: the queue is not empty after a minute (pending delayed reserved = $left). The worker was NOT stopped." >&2
        exit 1
    fi
    sleep 2
done
docker stop blue-queue > /dev/null
running=$(docker ps -q --filter 'name=^blue-queue$' --filter 'name=^blue-scheduler$')
if [ -n "$running" ]; then
    echo "STOP: blue-queue or blue-scheduler is running again" >&2
    exit 1
fi

echo "5/5 checkouts in the last 24 hours (idempotency results live in Redis that long)"
# created_at is stored in the application's time zone (UTC+7) and now() is the
# database's (UTC), so this looks back further than 24 hours, never less.
recent=$(PGPASSWORD="$(env_val DB_PASSWORD)" docker exec -e PGPASSWORD "$(or "$(env_val DB_HOST)" shared-postgres)" \
    psql -h 127.0.0.1 -U "$(env_val DB_USERNAME)" -d "$(or "$(env_val DB_DATABASE)" blukios)" -At -F ' ' -c \
    "select count(*), coalesce(max(created_at)::text, '-') from transactions where created_at > now() - interval '24 hours'") || {
    echo "STOP: frozen, but the checkouts of the last 24 hours could not be counted (the query failed, see above)." >&2
    echo "Fix the cause and run this again; do not go on without the count." >&2
    exit 5
}
if [ "${recent%% *}" != 0 ]; then
    echo "FROZEN, BUT: ${recent%% *} checkout(s) in the last 24 hours, the latest at ${recent#* }." >&2
    echo "Their idempotency results are in this host's Redis and would not exist on the other side." >&2
    exit 4
fi
echo "FROZEN: queue empty, workers stopped, no checkout in the last 24 hours"
