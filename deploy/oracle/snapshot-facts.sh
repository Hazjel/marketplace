#!/bin/sh
# Prints what a restored copy has to reproduce: the row count of every table,
# the document count of every Mongo collection, and path + SHA-256 of every
# uploaded file. Run it in the checkout on the frozen source and again on the
# target, then diff the two outputs (docs/oracle-migration.md, sections 4, 7).
#
#   sh deploy/oracle/snapshot-facts.sh > ~/facts.txt
#
# For the two databases these are counts, not contents: an edited row does not
# show here. Their contents travel in the dump, whose digest is in SHA256SUMS.
# Credentials come from .env and reach docker by variable name, never as
# arguments. Works on both hosts: the container names are the same.
#
# All or nothing: the facts are collected in a temporary file and printed only
# when every query and every hash succeeded. Any failure exits non-zero and
# prints nothing, so two incomplete lists can never look like a match.
set -eu

cd "$(dirname "$0")/../.."
umask 077
out=$(mktemp)
trap 'rm -f "$out" "$out.uploads"' EXIT
# Same reader as scripts/backup-db.sh.
env_val() { sed -n "s/^$1=//p" .env | tail -n 1 | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/"; }
or() { if [ -n "$1" ]; then echo "$1"; else echo "$2"; fi; }

{
echo "# postgres: rows per table"
PGPASSWORD="$(env_val DB_PASSWORD)" docker exec -e PGPASSWORD "$(or "$(env_val DB_HOST)" shared-postgres)" \
    psql -h 127.0.0.1 -U "$(env_val DB_USERNAME)" -d "$(or "$(env_val DB_DATABASE)" blukios)" -At -F ' ' -c "
        select table_name,
               (xpath('/row/n/text()', query_to_xml(format('select count(*) as n from %I', table_name), false, true, '')))[1]
        from information_schema.tables where table_schema = 'public' and table_type = 'BASE TABLE' order by 1"

echo "# mongo: documents per collection"
MONGO_U="$(env_val DB_MONGO_USERNAME)" MONGO_P="$(env_val DB_MONGO_PASSWORD)" \
MONGO_DB="$(or "$(env_val DB_MONGO_DATABASE)" blukios_mongo)" MONGO_AUTH="$(or "$(env_val DB_MONGO_AUTHENTICATION_DATABASE)" admin)" \
    docker exec -e MONGO_U -e MONGO_P -e MONGO_DB -e MONGO_AUTH "$(or "$(env_val DB_MONGO_HOST)" shared-mongo)" mongosh --quiet --nodb --eval '
        const e = process.env;
        const db = new Mongo("mongodb://" + encodeURIComponent(e.MONGO_U) + ":" + encodeURIComponent(e.MONGO_P) + "@127.0.0.1:27017/?authSource=" + e.MONGO_AUTH).getDB(e.MONGO_DB);
        db.getCollectionNames().sort().forEach(name => print(name, db.getCollection(name).countDocuments({})));'

echo "# uploads: sha256 and path"
} > "$out"
# Not in one pipeline with sort: a pipeline reports only its last command, and
# a file that cannot be read has to stop this script.
( cd api-blue/storage/app && find public -type f ! -name .gitignore -exec sha256sum {} + ) > "$out.uploads"
sort -k 2 "$out.uploads" >> "$out"
cat "$out"
