#!/bin/sh
# `docker compose` for the standalone Oracle stack. Use it for every command on
# the VM; scripts/deploy-pull.sh does too:
#
#   sh deploy/oracle/compose.sh up -d shared-postgres shared-mongo shared-redis
#   sh deploy/oracle/compose.sh ps
#
# docker-compose.oracle.yml only loads through this wrapper (it requires the
# variable set below), and the wrapper refuses to run on the current shared
# server, where the container names this stack uses belong to other tenants.
# A Docker error during that check also stops it: when it cannot tell which
# host this is, it does nothing.
set -eu

cd "$(dirname "$0")/../.."
shared=$(docker network ls -q --filter 'name=^shared-infra-net$')
if [ -n "$shared" ]; then
    echo "shared-infra-net exists: this is the old shared host, not the Oracle VM. Refusing." >&2
    exit 1
fi
# The commit of the checkout, as scripts/deploy-pull.sh recorded it; the API
# container reports it in /api/health. Empty before the first deploy.
APP_VERSION=$(cat "${STATE_DIRECTORY:-/var/lib/blukios-deploy}/deployed-commit" 2> /dev/null || true)
export COMPOSE_FILE=docker-compose.yml:docker-compose.oracle.yml BLUKIOS_STANDALONE_VM=1 APP_VERSION
exec docker compose "$@"
