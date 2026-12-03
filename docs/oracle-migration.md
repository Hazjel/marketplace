# Moving production to an Oracle Cloud Always Free VM (ARM)

Blukios runs on a shared server (`100.77.244.19`) that keeps going down
because of other tenants. This runbook moves all of it to one dedicated
Oracle Cloud Always Free VM: `VM.Standard.A1.Flex`, 2 OCPU / 12 GB, arm64,
at no extra cost.

The work has two phases:

- **Phase A (repository only):** the Phase A implementation is present: the
  standalone compose stack, multi-arch images, the pull-based deploy, backups
  that include uploaded files, and this runbook. Both architectures built in
  CI. A1 runtime, post-merge manifests and the full green CI gate remain to
  be verified.
- **Phase B (owner, each step approved separately):** create the VM and the
  tunnel, copy the data, cut over.

Every command block below carries one of two labels:

- **Phase A, run in rehearsal**: executed on 2026-12-03/04 against this stack
  in an isolated Docker daemon on the owner's laptop (amd64, Docker 29.10.1,
  Compose 5.8.0, empty volumes, throwaway secrets, the images CI built for
  `7d39b0c`). What the rehearsal replaced with a stand-in is said next to it.
  The label is the author's report of what was run, not a second check.
- **Phase B, not yet run**: written from documentation and the existing
  setup, never executed. Expect to adjust it.

Nothing in Phase A ran on Oracle, on the current server or through
Cloudflare. The arm64 images were built on GitHub's arm64 runners; none of
them was ever started.

## What changes

| | Current server | Oracle VM |
|---|---|---|
| Host | shared, amd64, `fatihtesting@100.77.244.19` | dedicated, arm64, `ubuntu@<vm>` |
| Checkout | `~/testingDeploy/marketplace` | `/home/ubuntu/marketplace` |
| Compose | `docker compose -p marketplace` with `docker-compose.yml:docker-compose.prod.yml` | `sh deploy/oracle/compose.sh` (`docker-compose.yml` + `docker-compose.oracle.yml`) |
| Postgres, Mongo, Redis | `/opt/shared-infra`, other tenants too | in the project, containers `shared-postgres`, `shared-mongo`, `shared-redis` |
| Redis user | ACL user from `/opt/shared-infra` | `default` with a password |
| Deploy | Jenkins `Deploy` stage | `scripts/deploy-pull.sh` on a systemd timer |
| Deploy state | `api-blue/storage/app/deployed-ok` | `/var/lib/blukios-deploy/deployed-ok` (root only) |
| Public entry | the server's Cloudflare Tunnel | a new tunnel, `cloudflared` on the VM |
| Monitoring | ops stack scrapes the app | not moved, see [Follow-ups](#follow-ups) |

> **Never use `docker-compose.oracle.yml` on the current server.** It defines
> containers named `shared-postgres`, `shared-mongo` and `shared-redis` so
> that app config and `scripts/backup-db.sh` work unchanged; on the current
> server those names belong to other tenants' datastores. Two guards exist:
> the file does not load in a bare `docker compose` command (it needs a
> variable only the wrapper sets), and the wrapper `deploy/oracle/compose.sh`
> refuses to run where the Docker network `shared-infra-net` exists, or when
> Docker cannot tell it. On the VM, **every** compose command in this runbook
> goes through that wrapper. Do not put `COMPOSE_FILE` or
> `BLUKIOS_STANDALONE_VM` into any `.env`.

## Facts this runbook assumes

| | | Source |
|---|---|---|
| Always Free A1 allowance | 1,500 OCPU-hours and 9,000 GB-hours a month = 2 OCPU / 12 GB running all month | Oracle "Always Free Resources", read 2026-12-03 |
| Block storage | 200 GB in total, boot volumes included | same |
| Home region | Always Free compute exists only in the home region, chosen at sign-up and not changeable | same |
| Idle reclaim | see [Idle reclaim](#idle-reclaim) | same |
| Memory limits of the stack | 8,576 MiB (8.99 GB) over 13 services | computed from the rendered config, Phase A |
| Idle footprint | about 0.75 GiB in containers without the chat model, 2.8 GiB with it | measured in rehearsal (amd64) |
| Images | public on GHCR, pulled without login | pulled anonymously in rehearsal |
| Compose | tested with 5.8.0 and 5.6.1 only. The overlay uses `!reset` and `!override`, which Compose documents from 2.24.0; no 2.x version was tried | rehearsal |
| Last laptop backup | `created_at` 2026-11-08: users 52, stores 17, products 70, transactions 20 | owner's laptop |

Open before Phase B: the home region (proposed: Singapore), the maintenance
window, and why the live catalogue showed 1 active product on 2026-12-03
when the 2026-11-08 backup had 6 products in active stores. The last one
must be explained before the final dump is trusted.

## 1. Provision the VM (owner, OCI console)

**Phase B, not yet run.** No commands; these are console choices.

1. Sign up, or sign in. The home region is fixed at sign-up.
2. Compute → Instances → Create instance:
   - Image: Canonical Ubuntu 24.04, **aarch64**.
   - Shape: Ampere `VM.Standard.A1.Flex`, **2 OCPU, 12 GB**.
   - Boot volume: 100 GB (of the 200 GB allowance; uploads, images and
     three databases live on it).
   - Networking: a public subnet with a public IPv4 address, for SSH only.
   - SSH key: the owner's public key.
3. "Out of host capacity" is common for A1: try another availability domain
   in the same region, or try again later. Do not pick a paid shape.
4. Leave the VCN security list at its default (inbound TCP 22 only). The
   site is reached through an outbound tunnel; ports 80 and 443 stay closed.
5. Instance → Oracle Cloud Agent: keep "Compute Instance Monitoring"
   enabled. The idle-reclaim check below reads its metrics.

## 2. Prepare the VM

**Phase B, not yet run.**

```bash
ssh ubuntu@<vm-public-ip>
uname -m                                  # must print aarch64
sudo timedatectl set-timezone Asia/Jakarta   # so the backup cron means 02:20 WIB
sudo apt-get update && sudo apt-get -y upgrade

# Security updates on their own. Ubuntu cloud images ship this enabled; check.
systemctl is-enabled unattended-upgrades
apt-config dump APT::Periodic::Unattended-Upgrade   # expect "1"

# Swap: 12 GB RAM and a stack limited to under 9 GB leave room, but an OOM kill
# of Postgres is worse than a slow minute.
sudo fallocate -l 4G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

**Firewall.** Oracle's Ubuntu images ship iptables rules
(`/etc/iptables/rules.v4`) that accept SSH and reject every other inbound
connection. Leave them: nothing has to be opened, because `cloudflared`
connects outwards and nginx listens on `127.0.0.1` only. Do not flush them
and do not enable `ufw` on top. Look, do not change:

**Phase B, not yet run.**

```bash
sudo iptables -S INPUT
```

**Docker.**

**Phase B, not yet run.**

```bash
curl -fsSL https://get.docker.com | sudo sh
sudo usermod -aG docker ubuntu            # log out and in again afterwards
docker compose version                    # see "Facts": 5.8.0 is what was tested

# Container logs are unbounded by default; cap them before anything starts.
sudo tee /etc/docker/daemon.json > /dev/null <<'JSON'
{ "log-driver": "json-file", "log-opts": { "max-size": "10m", "max-file": "3" } }
JSON
sudo systemctl restart docker
docker network ls -q --filter 'name=^shared-infra-net$'   # must print nothing
```

MongoDB 8 needs an ARMv8.2-A CPU; Ampere A1 is one. If `shared-mongo` exits
at once with "Illegal instruction", that assumption was wrong: stop and
report it.

## 3. Checkout and `.env`

**Phase B, not yet run.**

```bash
git clone https://github.com/Hazjel/marketplace.git /home/ubuntu/marketplace
cd /home/ubuntu/marketplace
touch .env api-blue/.env && chmod 600 .env api-blue/.env
```

`main` must already contain this branch, and CI must have published both
platforms for that commit, before anything is started here:

**Phase B, not yet run** (cannot be checked before the merge).

```bash
docker manifest inspect ghcr.io/hazjel/marketplace-api:$(git rev-parse origin/main) | grep architecture
# expect both "amd64" and "arm64". No such tag means one platform's build failed:
# look at that commit's "Image …" jobs; nothing can be deployed from it.
```

Two files, never committed, never pasted into a chat or a ticket. Copy them
from the current server over SSH (the laptop in between is fine), then edit.
Variable **names** only:

**Root `.env`**

| Group | Variables | Where the value comes from |
|---|---|---|
| Must be identical to today | `APP_KEY` | current server. Without it the `encrypted` columns (`transactions.refund_account_number`) cannot be read. |
| Copy unchanged | `INTERNAL_SERVICE_KEY`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, `KOMERCE_API_KEY`, `KEY_RAJA_ONGKIR`, `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URL`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `OPS_ALERT_EMAIL`, `APP_URL`, `FRONTEND_URL`, `FRONTEND_URLS`, `BUYER_APP_URL`, `SELLER_APP_URL`, `CORS_ALLOWED_ORIGINS`, `DB_DATABASE`, `DB_MONGO_DATABASE`, `REDIS_PREFIX`, and any `LOG_*` | current server. The domains do not change, so nothing changes at Midtrans, Google or the mail provider. |
| Generate new | `DB_PASSWORD`, `DB_MONGO_PASSWORD`, `REDIS_PASSWORD` | `openssl rand -hex 32`, once each (letters and digits only: the Redis and Mongo steps below rely on that). The old values belong to the shared instances. |
| Set to these names | `DB_USERNAME` (keep the current name), `DB_MONGO_USERNAME` (any name; it becomes this instance's root user), `REDIS_USERNAME=default`, `DB_MONGO_AUTHENTICATION_DATABASE=admin` | this runbook |
| Remove if present | `COMPOSE_FILE`, `DB_HOST`, `DB_PORT`, `DB_MONGO_HOST`, `DB_MONGO_PORT`, `REDIS_HOST`, `REDIS_PORT`, `DB_HOST_PORT`, `NGINX_HOST_PORT` | the defaults (`shared-postgres:5432`, `shared-mongo:27017`, `shared-redis:6379`, nginx on `127.0.0.1:80`) are what this stack provides |
| Host user | `HOST_UID`, `HOST_GID` | `id -u ubuntu`, `id -g ubuntu` on the VM |

If a provider value is lost rather than copied, fetch it again from that
provider's dashboard (Midtrans, Google Cloud console, the mail provider,
Komerce); do not guess it.

**`api-blue/.env`**: copy the current server's file as it is. The API
container's entrypoint needs the file to exist. If it sets
`FIREBASE_CREDENTIALS`, copy the file that path points to as well; it is
not part of any backup.

The backup does not contain either file (owner decision 2026-12-03). Keep
your own copy of both, at least of `APP_KEY`, somewhere that is not this
VM.

Check the stack renders, and that it is the right stack:

**Phase A, run in rehearsal** (with throwaway secrets).

```bash
sh deploy/oracle/compose.sh config --services | sort | tr '\n' ' '
# api chat-service frontend frontend-seller nginx ollama queue
# recommendation-service reverb scheduler shared-mongo shared-postgres shared-redis
sh deploy/oracle/compose.sh config | grep -cE 'external: true|jenkins|k6|mongo-express' || true   # 0
sh deploy/oracle/compose.sh config | awk '/mem_limit:/ {gsub(/"/,"",$2); s+=$2} END {printf "%.2f GB\n", s/1e9}'   # 8.99 GB
docker compose -f docker-compose.yml -f docker-compose.oracle.yml config > /dev/null   # must FAIL: "Run it through …compose.sh"
```

## 4. Datastores and a first copy of the data

Do this once as a rehearsal, days before the cutover, with a normal weekly
backup; the cutover repeats it with a final one. **Every copy goes into a
directory of its own, named after that backup's `created_at`. A directory
is never reused**: copying a second backup onto an existing directory is how
an old dump gets restored by mistake.

On the **current server**, the backup script now also archives the uploaded
files and writes `SHA256SUMS`. It gets there with the next deploy after the
merge.

**Phase B, not yet run** (the script itself ran in rehearsal).

```bash
# current server
cd ~/testingDeploy/marketplace && sh scripts/backup-db.sh
cat ~/backups/blukios/latest/created_at      # write this down: it names the backup
ls ~/backups/blukios/latest                  # SHA256SUMS created_at mongo.archive.gz postgres.dump storage.tar.gz
```

Copy the files, not the directory, into a new directory on each side. The
current server is reachable only over the admin's Tailscale, and its node
key had expired on 2026-12-03: this step needs the admin first.

**Phase B, not yet run.**

```bash
# laptop (Git Bash). mkdir without -p: it must fail if the name is taken.
stamp=$(ssh fatihtesting@100.77.244.19 cat backups/blukios/latest/created_at | tr -d ':+-' | cut -c1-15)
mkdir "blukios-$stamp"
scp 'fatihtesting@100.77.244.19:backups/blukios/latest/*' "blukios-$stamp/"
ssh ubuntu@<vm-public-ip> "mkdir -m 700 restore-$stamp"
scp "blukios-$stamp"/* "ubuntu@<vm-public-ip>:restore-$stamp/"
```

On the **VM**, check that what arrived is that backup, whole, before
anything reads it. `created_at` must be the value written down above.

**Phase A, run in rehearsal** (the directory was filled with `scp` from a
local directory; a second `mkdir` of the same name failed, as intended).

```bash
B=~/restore-<stamp>          # the directory just created; nothing else
cat $B/created_at
( cd $B && sha256sum -c SHA256SUMS )     # every line must end in ": OK"
```

Start only the datastores. The first start creates the database, the
application role (owner of this instance) and the `cube` and
`earthdistance` extensions.

**Phase A, run in rehearsal.**

```bash
cd /home/ubuntu/marketplace
sh deploy/oracle/compose.sh up -d shared-postgres shared-mongo shared-redis
sh deploy/oracle/compose.sh ps        # all three "healthy"
```

Restore into the empty stores. The credentials are read inside the
containers, from their own environment: none is typed, and none is a
command-line argument (the Mongo one goes through a file in the container
that is removed afterwards). The uploads are extracted as root, because the
containers own that directory once they have run, and keep the owner they
had in the archive.

**Phase A, run in rehearsal** (with a backup of the rehearsal's own data;
`mongorestore`'s arguments were read from `/proc` while it ran: no password).

```bash
docker exec -i shared-postgres sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --no-owner --no-privileges --exit-on-error' < $B/postgres.dump
docker exec shared-mongo sh -c 'umask 077; printf "password: %s\n" "$MONGO_INITDB_ROOT_PASSWORD" > /tmp/restore.yml'
docker exec -i shared-mongo sh -c 'mongorestore --quiet --config /tmp/restore.yml -u "$MONGO_INITDB_ROOT_USERNAME" --authenticationDatabase admin --archive --gzip' < $B/mongo.archive.gz
docker exec shared-mongo rm /tmp/restore.yml
sudo tar -xzf $B/storage.tar.gz -C api-blue/storage/app
```

Verify against the source. `deploy/oracle/snapshot-facts.sh` prints the
row count of every table, the document count of every Mongo collection, and
the path and SHA-256 of every uploaded file. Run it on the source while the
source is frozen (for this first copy: right after the backup, accepting
that a busy site may differ by a few rows), bring the output over with the
backup, run it on the VM **before the application is started**, and diff.

**Phase A, run in rehearsal** (source and restored copy gave identical
output; a changed upload, a deleted row and an added Mongo document each
showed up in the diff).

```bash
# on the source, in its checkout (current server: ~/testingDeploy/marketplace)
sh deploy/oracle/snapshot-facts.sh > ~/backups/blukios/latest/facts.txt   # travels with the backup; not in SHA256SUMS
# on the VM
sh deploy/oracle/snapshot-facts.sh > ~/facts-vm.txt
diff $B/facts.txt ~/facts-vm.txt && echo "restore matches the source"
stat -c '%u:%g %a %n' api-blue/storage/app/public    # 33:33, www-data in the containers
```

What this does and does not show: these commands compare the row count of
every table, the document count of every Mongo collection, and the path and
content hash of every upload. They do not compare the contents of database
rows or documents. Those are carried by `postgres.dump` and
`mongo.archive.gz`, whose digests `sha256sum -c` checked above and which
`pg_restore --exit-on-error` and `mongorestore` loaded without error.

`api-blue/storage/app/private` is not in the backup. No code wrote to it at
`7d39b0c`; if `ls` shows files there on the current server, copy them by
hand and report it.

## 5. Pull-based deploy

`scripts/deploy-pull.sh` deploys `origin/main` when, and only when, its
GitHub Actions run is green. It needs no token: one anonymous API request
per run, and only while `main` is ahead of what is deployed. In order: pull
the commit's images; run the migrations from the new API image (its own code
and `vendor/`, nothing mounted); only then check the commit out and recreate
the application containers; wait at most 180 seconds for the API and both
frontends to report that commit; record it.

Install the units and run the first deploy by hand, so its output is in
front of you:

**Phase B, not yet run** (`systemd-analyze verify` passed on the unit files
on Ubuntu 24.04 in Phase A; the script ran in rehearsal with stand-ins for
GitHub's API and for `docker pull`).

```bash
sudo cp deploy/oracle/blukios-deploy.service deploy/oracle/blukios-deploy.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo sh scripts/deploy-pull.sh          # first deploy; pulls about 3 GB of images
sudo cat /var/lib/blukios-deploy/deployed-ok    # the commit now serving
sudo systemctl enable --now blukios-deploy.timer
```

The chat model is not in any image. Pull it once, then load it:

**Phase A, run in rehearsal** (pull 133 s, load 16 s, 2.09 GiB resident).

```bash
sh deploy/oracle/compose.sh exec -T ollama ollama pull qwen3:1.7b
sh deploy/oracle/compose.sh exec -T ollama ollama run qwen3:1.7b ""
sh deploy/oracle/compose.sh exec -T ollama ollama ps      # qwen3:1.7b ... UNTIL Forever
```

Operating it:

**Phase B, not yet run.**

```bash
systemctl list-timers blukios-deploy.timer
journalctl -u blukios-deploy.service -n 50 --no-pager
sudo systemctl stop blukios-deploy.timer     # pause deploys
sudo systemctl start blukios-deploy.timer    # resume
sudo sh scripts/deploy-pull.sh --force       # bring the recorded commit up again; exits 1 if CI is not green
```

| The log says | Meaning | Do |
|---|---|---|
| nothing | `main` is the recorded commit. The script does not look at the containers: if they were stopped by hand, they stay stopped | nothing, or `--force` |
| `GitHub CI for <sha>: failure. Not deploying.` | red run | fix `main`; the next green commit deploys |
| `GitHub CI for <sha>: unavailable. Not deploying.` | still running, cancelled, or the API did not answer | wait; it asks again in 5 minutes |
| `another deploy is running` | the lock is held | nothing |
| exit 1 right after `deploying <sha>` | an image for that commit is not on GHCR | look at that commit's `Image …` jobs. A pull failure precedes checkout and container changes. Previously pulled layers may remain |
| `FAILED: migration; checkout, version marker and containers are unchanged` | the migration failed, run from the new image | the old code keeps serving on the old schema, minus whatever the failed migration changed before it stopped. Fix forward on `main`; it is retried every 5 minutes until then |
| `FAILED: <sha> is not serving after 3 minutes` | API or a frontend does not report that commit | `sh deploy/oracle/compose.sh ps`, `… logs --tail 50 api`; it retries by itself |
| `shared-infra-net exists … Refusing.` | this is the current server | stop; wrong machine |

`/api/health` reports as `version` the commit the API container was created
for. That changes when the container is recreated, which is after the
checkout: a failure before that (fetch, CI, pull, migration) leaves it
unchanged, a failed health wait shows the new commit.
`/var/lib/blukios-deploy/deployed-ok` is the last commit that was verified
as serving, and the only file the next run's decision reads. Only root can
write there; the application cannot.

The unit runs as root. Files that git replaces in the checkout then belong
to root: run git in that checkout with `sudo`, or leave it to the timer.

The script recreates the application containers only. Postgres, Mongo and
Redis are started once, by hand; a change to their definition needs
`sh deploy/oracle/compose.sh up -d shared-postgres shared-mongo shared-redis`
by hand, at a time of your choosing.

Artisan by hand, always as `www-data`. A log file created by root stops
php-fpm, the queue and the scheduler from logging until the next day's file
(seen in rehearsal):

**Phase A, run in rehearsal.**

```bash
sh deploy/oracle/compose.sh exec -T -u www-data api php artisan migrate:status
```

## 6. Tunnel

**Phase B, not yet run.**

Before changing anything, write down for `blukios.store` **and**
`seller.blukios.store`, with a screenshot of each page:

1. The DNS record in the Cloudflare zone: type, name, target, proxied or not.
2. The route in the tunnel that serves them today: hostname, path, service
   (origin URL), and any origin setting (HTTP Host header, TLS options). If
   the tunnel is not in the owner's Cloudflare account, ask the admin for
   these four values and for confirmation that they will stay in place.

Those two lists are the rollback. The switch in section 7 changes the DNS
records only and never deletes a route from the old tunnel.

Create the new tunnel and its connector:

1. Cloudflare Zero Trust → Networks → Tunnels → Create a tunnel
   (`blukios-oracle`), connector type Cloudflared. The dashboard shows an
   install command that contains a token. **Do not run that command**: it
   puts the token on a command line and into the shell history. Copy only
   the token (the long string after `service install`).
2. On the VM, install the `cloudflared` package for arm64 from Cloudflare's
   package repository, then give the connector its token in a file:

   ```bash
   cloudflared tunnel run --help | grep -- --token-file    # must print the flag; if not, the package is too old
   sudo install -d -m 700 /etc/cloudflared
   sudo sh -c 'umask 077; cat > /etc/cloudflared/tunnel-token'   # paste the token, Enter, Ctrl-D
   sudo cp deploy/oracle/cloudflared.service /etc/systemd/system/
   sudo systemctl daemon-reload && sudo systemctl enable --now cloudflared
   sudo tr '\0' ' ' < /proc/$(pidof cloudflared)/cmdline; echo   # shows the file's path, not the token
   ```

   (`systemd-analyze verify` passed on `cloudflared.service` in Phase A with
   a stand-in binary; the connector itself was never run.)
3. Add one public hostname that is **not** a production name, for example
   `oracle-test.blukios.store` → `http://localhost:80`. Use it for the smoke
   checks in section 8. nginx answers any unknown host name with the buyer
   app; the seller app is checked locally with a `Host` header.

Do not add the VM's connector to the current server's tunnel: Cloudflare
would send part of the live traffic to the VM at once.

## 7. Cutover

**Phase B, not yet run**, except the two blocks labelled otherwise. Pick a
window with the owner; the site answers 503 on the API from step 3 to step
10. In rehearsal the restore and first deploy took under two minutes with
tiny data; allow 30 minutes.

1. **Freeze Jenkins (owner, in the Jenkins web UI; nothing over SSH).** Open
   the Blukios job, wait until no build of it is running, then "Disable
   Project". From here on the old server must not deploy: a deploy would
   start its queue and scheduler again. The job stays disabled for the 14
   days of section 10.
2. **VM: stop deploys and wait for a running one.** Stopping the timer does
   not stop a deploy that has already started.

   **Phase B, not yet run.**

   ```bash
   sudo systemctl stop blukios-deploy.timer
   until s=$(systemctl is-active blukios-deploy.service); [ "$s" = inactive ] || [ "$s" = failed ]; do sleep 5; done
   ```

   Then empty the rehearsal data while holding the deploy lock, as root (the
   containers own the upload directory). `flock -n` fails at once if a
   deploy still holds the lock: wait and repeat, do not remove the lock.

   **Phase A, run in rehearsal.**

   ```bash
   cd /home/ubuntu/marketplace
   sudo flock -n /var/lib/blukios-deploy/lock sh -ec '
     sh deploy/oracle/compose.sh down
     docker volume rm marketplace_postgres_data marketplace_mongo_data marketplace_redis_data
     find api-blue/storage/app/public -mindepth 1 ! -name .gitignore -delete
   '
   ```
3. **Current server: stop writes and let the queue empty.** Maintenance mode
   makes the API answer 503, so no request creates a job any more. A Midtrans
   notification that arrives now gets 503; check the Midtrans dashboard for
   unsent ones after the cutover.

   **Phase B, not yet run.**

   ```bash
   cd ~/testingDeploy/marketplace
   docker exec -u www-data blue-api php artisan down --retry=60
   ```

   The VM starts with an empty Redis and the backup does not carry the
   queue. So the queue must be empty before the workers stop: repeat until
   all three lines say 0 (the scheduler adds a heartbeat job every minute,
   which the worker finishes within seconds).

   **Phase A, run in rehearsal** (against the rehearsal stack).

   ```bash
   docker exec -u www-data blue-api php artisan queue:monitor redis:default
   #   Pending jobs ... 0     Delayed jobs ... 0     Reserved jobs ... 0
   docker exec -u www-data blue-api php artisan queue:failed | tail -n 3   # failed jobs are rows in Postgres: they travel in the dump
   ```

   No code dispatched a delayed job at `7d39b0c`. If "Delayed jobs" is not 0,
   stop here and report it: those jobs would be lost.

   Then stop the scheduler first (it creates jobs), the queue second, and
   check both stay stopped. A container stopped by hand is not restarted by
   Docker; only a deploy would start it, and Jenkins is frozen.

   **Phase B, not yet run.**

   ```bash
   export COMPOSE_FILE=docker-compose.yml:docker-compose.prod.yml
   docker compose -p marketplace stop scheduler
   docker exec -u www-data blue-api php artisan queue:monitor redis:default   # 0 0 0 once more
   docker compose -p marketplace stop queue
   docker ps --filter name=blue-queue --filter name=blue-scheduler --format '{{.Names}} {{.Status}}'   # prints nothing
   ```
4. **Current server: the final backup and the facts to compare with.**

   **Phase B, not yet run.**

   ```bash
   sh scripts/backup-db.sh
   cat ~/backups/blukios/latest/created_at        # write it down
   sh deploy/oracle/snapshot-facts.sh > ~/backups/blukios/latest/facts.txt
   ```
5. **Copy it into a new directory and check it** (section 4: new `stamp`,
   `mkdir` must succeed, `created_at` equals the value from step 4,
   `sha256sum -c` all OK). If the directory name already exists, the stamp
   is from an older backup: stop.
6. **VM: restore and verify** (section 4, from "Start only the datastores"
   to the `diff`). Any difference stops the cutover: go to Rollback.
7. **VM: start the application on the recorded commit.** `main` has not
   moved since the rehearsal, so a plain run would do nothing; `--force`
   still checks CI, migrates and starts everything, and exits 1 if CI is
   not green or GitHub did not answer. Then the gate: do not go on unless
   the script exits 0 **and** all four lines below are printed.

   **Phase A, run in rehearsal** (stand-ins for GitHub's API and `docker pull`).

   ```bash
   sudo sh scripts/deploy-pull.sh --force; echo "exit $?"      # must be 0
   sha=$(sudo cat /var/lib/blukios-deploy/deployed-ok)
   [ "$sha" = "$(git rev-parse origin/main)" ] && echo "recorded commit is main"
   curl -fsS http://127.0.0.1/api/health | grep -q "\"version\":\"$sha\"" && echo "api serves $sha"
   [ "$(curl -fsS http://127.0.0.1/build-commit.txt)" = "$sha" ] && echo "buyer app serves $sha"
   [ "$(curl -fsS -H 'Host: seller.blukios.store' http://127.0.0.1/build-commit.txt)" = "$sha" ] && echo "seller app serves $sha"
   ```

   Load the chat model (section 5).
8. **Smoke checks through the test hostname** (section 8).
9. **Switch the two production names, DNS only.** In the Cloudflare
   dashboard, for `blukios.store` and for `seller.blukios.store`: delete
   the DNS record noted in section 6, then add the name as a public hostname
   of `blukios-oracle` → `http://localhost:80` (this creates the new DNS
   record). **Do not remove either name from the old tunnel's routes.**
10. **Smoke checks again, through the real names.** Then
    `sudo systemctl start blukios-deploy.timer`.

Do not run `php artisan up` on the current server. It stays in maintenance
mode, with its queue and scheduler stopped and its Jenkins job disabled, so
that nothing can write to the old database by accident.

## 8. Smoke checks

**Phase A, run in rehearsal** against `http://127.0.0.1`. The same checks
through a Cloudflare hostname have not been run.

```bash
sha=$(sudo cat /var/lib/blukios-deploy/deployed-ok)
curl -fsS http://127.0.0.1/api/health            # 200, "database":"connected", "version" = $sha
curl -fsS http://127.0.0.1/build-commit.txt      # $sha (buyer app)
curl -fsS -H 'Host: seller.blukios.store' http://127.0.0.1/build-commit.txt   # $sha (seller app)
sh deploy/oracle/compose.sh ps                   # 13 services, datastores "healthy"
docker logs --since 3m blue-scheduler 2>&1 | grep QueueHeartbeatJob   # a tick every minute
docker logs --since 3m blue-queue 2>&1 | grep DONE                    # the queue ran it
```

By hand, in a browser, after step 9 (**Phase B, not yet run**):

| Check | Exercises |
|---|---|
| Open a product with photos | restored uploads, nginx `/storage` |
| Log in as a seller, edit a product, upload a photo | writes, ownership of the restored upload directory, the queue (`ProcessProductImageJob`), WebP on arm64 |
| Search, 3+ characters | Postgres full-text index |
| Store list sorted by distance | `cube` / `earthdistance` |
| Open an old transaction with a refund account | `APP_KEY` is the right one |
| Send a chat message to a store with the AI assistant on | Reverb, chat-service, Ollama |
| Password-reset email arrives | mail settings |
| A sandbox payment reaches "paid" | Midtrans notification through the new tunnel |

In rehearsal, login, a product upload with a photo and its WebP conversion
were done through the API on the restored data.

## 9. Rollback

**Phase B, not yet run.**

**Before step 9 of the cutover** nothing public has changed. On the current
server:

```bash
cd ~/testingDeploy/marketplace
export COMPOSE_FILE=docker-compose.yml:docker-compose.prod.yml
docker compose -p marketplace start queue scheduler
docker exec -u www-data blue-api php artisan up
```

Then the owner enables the Blukios job in the Jenkins UI again. The old site
is back as it was.

**After step 9**, in this order:

1. **Freeze the VM first**, so that nothing is written while the decision is
   made and nothing after the copy is lost:

   ```bash
   sudo systemctl stop blukios-deploy.timer
   docker exec -u www-data blue-api php artisan down --retry=60
   sh deploy/oracle/compose.sh stop scheduler queue
   ```
2. **Decide what happens to what the VM accepted** (orders, payments,
   uploads since step 9). Either the owner accepts losing it, or it is
   carried back the way it came: `sh scripts/backup-db.sh` and
   `snapshot-facts.sh` on the VM, restore into the shared instances on the
   current server (this needs the admin; the commands of section 4 do not
   apply there as written, because the instances are shared), compare the
   facts. The longer the VM served, the more there is to carry back.
3. **Point both names back.** For each name: delete the DNS record created
   in step 9 and re-create the one noted in section 6 (same type, target
   and proxy setting). Check in the old tunnel that both routes are still
   exactly as noted; if one is missing, re-create it from the note (or have
   the admin do it) before going on.
4. **Verify both names reach the current server, while it is still in
   maintenance mode.** The request must show up in the old server's nginx
   log, for each name:

   ```bash
   # laptop
   curl -s -o /dev/null "https://blukios.store/build-commit.txt?rollback=$$"; curl -s -o /dev/null "https://seller.blukios.store/build-commit.txt?rollback=$$"; echo "rollback=$$"
   # current server: two lines, one per name
   docker logs --since 2m blue-nginx 2>&1 | grep "rollback=<the number printed above>"
   ```
5. **Only then open the current server**: start `queue` and `scheduler`,
   `php artisan up`, and the owner enables the Jenkins job (the three
   commands above). Leave the VM frozen.

## 10. After the cutover

**Phase B, not yet run.**

Backups on the VM, same script, same schedule:

```bash
mkdir -p ~/backups/blukios && chmod 700 ~/backups ~/backups/blukios
cd /home/ubuntu/marketplace && sh scripts/backup-db.sh
( crontab -l 2>/dev/null; echo '20 2 * * 0 cd /home/ubuntu/marketplace && sh scripts/backup-db.sh >> ~/backups/blukios/backup.log 2>&1' ) | crontab -
```

`backup-db.sh` exits 3 when the backup is in place but the application
could not be told (`ops:backup-done`); any other non-zero exit means the
previous backup is still the one in `latest/`.

The model must be loaded again after every reboot (see Idle reclaim):

```bash
( crontab -l; echo '@reboot sleep 180 && cd /home/ubuntu/marketplace && sh deploy/oracle/compose.sh exec -T ollama ollama run qwen3:1.7b "" > /dev/null 2>&1' ) | crontab -
```

On the laptop, point the weekly pull at the VM (PowerShell). It replaces the
copy on the laptop only with a backup whose files all match `SHA256SUMS`:

```powershell
setx BLUKIOS_BACKUP_REMOTE "ubuntu@<vm-public-ip>"
powershell -File scripts\pull-backup.ps1 -Remote "ubuntu@<vm-public-ip>"   # once by hand
Get-Content $env:USERPROFILE\backups\blukios-pull.log -Tail 1               # "... verified against SHA256SUMS, with uploads"
```

On the current server, leave everything in place but stopped for **14
days**: maintenance mode on, `queue` and `scheduler` stopped, Jenkins job
disabled. Check once after a day that `docker ps` still shows no
`blue-queue` and no `blue-scheduler`. Only after the 14 days, and only
Blukios' own things:

1. Stop and remove the `blue-*` containers and the `marketplace_*` volumes.
2. Remove the backup line from the deploy user's crontab.
3. Ask the admin to delete the Blukios job in Jenkins (through its UI) and
   to drop the `blukios` database, the `blukios_mongo` database and the
   Blukios Redis user from the shared instances.
4. Remove the two names from the old tunnel's routes.
5. Remove `Jenkinsfile`, `docker-compose.prod.yml` and the Jenkins sections
   of the README in a separate change.

Never stop, remove or reconfigure anything on that server that is not named
`blue-*` or `marketplace_*`.

## Idle reclaim

Oracle may reclaim an Always Free instance it considers idle: over 7 days,
CPU utilisation at the 95th percentile below 20 %, **and** network
utilisation below 20 %, **and** memory utilisation below 20 % (the memory
condition applies to A1 shapes).

One sample each, in rehearsal, on an 11.8 GB amd64 VM with the whole stack
running and idle:

| | Memory used (`free -m`) | Share |
|---|---|---|
| Chat model not loaded | 1,695 MB | 14 % |
| `qwen3:1.7b` loaded (`OLLAMA_KEEP_ALIVE=-1` keeps it) | 3,123 MB | 27 % |

The amd64 rehearsal crossed 20 % memory with the model loaded. Check the
actual A1 CPU, network and memory metrics over seven days. The model is
loaded by the first chat request or by the `ollama run … ""` line in section
10, not at boot.

**Phase A, run in rehearsal** (on the VM itself: Phase B).

```bash
free -m | awk '/^Mem:/ {printf "memory used: %d%%\n", $3*100/$2}'
sh deploy/oracle/compose.sh exec -T ollama ollama ps
```

and in the OCI console: Instance → Metrics → CPU Utilization, Memory
Utilization and the network metrics, 7 days. Oracle's numbers may differ
from `free`; the console is the one that counts. If all three sit under
20 %, tell the owner before day 7.

## Chat replies on two ARM cores

One reply (24 prompt tokens, 177 generated) took 8.9 s at 21 tokens/s on the
laptop's 20 threads in rehearsal. Nobody has measured two Ampere cores. The
limits a reply has to fit in: Laravel's HTTP client to chat-service 110 s;
`GenerateAiChatReplyJob` 120 s and two tries (the job's own timeout, which
takes precedence over the worker's `--timeout=90`); chat-service's call to
Ollama 180 s (`OLLAMA_TIMEOUT_S`).

Measure on the VM before the cutover:

**Phase B, not yet run on arm64** (ran on amd64 in rehearsal).

```bash
time sh deploy/oracle/compose.sh exec -T ollama ollama run qwen3:1.7b --verbose "Jawab dalam satu kalimat pendek: apa itu marketplace?"
# read "eval rate" (tokens/s) and "total duration"
```

Use 60 s as a rehearsal threshold. Measure complete replies on A1 under
representative load, including Laravel's 110 s client and the job's 120 s
timeout. The fallback needs no deploy: switch the assistant off per store
(`stores.ai_assistant_enabled`, the seller's store settings); buyers'
messages then reach the seller as ordinary chat. Tell the owner the measured
rate either way.

## Follow-ups

Not part of this move:

- **Monitoring.** The ops Prometheus scraped the current server over the
  Docker bridge; it cannot reach the VM, and the Oracle stack publishes no
  scrape ports. `ops:check` emails (`OPS_ALERT_EMAIL`) keep working, since
  they come from the app. An external uptime check on `/api/health` is the
  cheapest replacement; moving Prometheus and Grafana is its own task.
- **Database roles.** The application's Postgres role is the superuser of
  this instance and its Mongo user is root, as in local development. A
  runtime role limited to the Blukios databases, with the extensions created
  by a separate bootstrap credential, is its own task.
- **Secrets in container environments.** The datastore passwords are in the
  containers' environment (`docker inspect`), readable by root and the
  `docker` group, who can read `.env` anyway. They are on no command line.
