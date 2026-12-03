# Moving production to an Oracle Cloud Always Free VM (ARM)

Blukios runs on a shared server (`100.77.244.19`) that keeps going down
because of other tenants. This runbook moves all of it to one dedicated
Oracle Cloud Always Free VM: `VM.Standard.A1.Flex`, 2 OCPU / 12 GB, arm64,
at no extra cost.

The work has two phases:

- **Phase A (done in the repository, 2026-12-03):** the standalone compose
  stack, multi-arch images, the pull-based deploy, backups that include
  uploaded files, and this runbook. Nothing outside the repository was touched.
- **Phase B (owner, each step approved separately):** create the VM and the
  tunnel, copy the data, cut over.

Every command block below carries one of two labels:

- **Phase A, run in rehearsal**: executed on 2026-12-03 against this stack in
  an isolated Docker daemon on the owner's laptop (amd64, Docker 29.10,
  Compose 5.8, empty volumes, throwaway secrets, the images CI built for
  `7d39b0c`). What the rehearsal replaced with a stand-in is said next to it.
- **Phase B, not yet run**: written from documentation and the existing
  setup, never executed. Expect to adjust it.

Nothing in Phase A ran on arm64 hardware, on Oracle, on the current server or
through Cloudflare. The arm64 images are only known to build (CI), not to
serve traffic.

## What changes

| | Current server | Oracle VM |
|---|---|---|
| Host | shared, amd64, `fatihtesting@100.77.244.19` | dedicated, arm64, `ubuntu@<vm>` |
| Checkout | `~/testingDeploy/marketplace` | `/home/ubuntu/marketplace` |
| Compose files | `docker-compose.yml:docker-compose.prod.yml` | `docker-compose.yml:docker-compose.oracle.yml` |
| Postgres, Mongo, Redis | `/opt/shared-infra`, other tenants too | in the project, containers `shared-postgres`, `shared-mongo`, `shared-redis` |
| Redis user | ACL user from `/opt/shared-infra` | `default` with a password |
| Deploy | Jenkins `Deploy` stage | `scripts/deploy-pull.sh` on a systemd timer |
| Public entry | the server's Cloudflare Tunnel | a new tunnel, `cloudflared` on the VM |
| Monitoring | ops stack scrapes the app | not moved, see [Follow-ups](#follow-ups) |

> **Never run anything with `docker-compose.oracle.yml` on the current
> server.** It defines containers named `shared-postgres`, `shared-mongo` and
> `shared-redis` so that app config and `scripts/backup-db.sh` work unchanged;
> on the current server those names belong to other tenants' datastores.
> `scripts/deploy-pull.sh` refuses to run where the Docker network
> `shared-infra-net` exists. A hand-typed `docker compose` command has no such
> guard.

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
| Compose | 2.24 or newer (`!reset`, `!override`) | rehearsal used 5.8.0 |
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
docker compose version                    # 2.24 or newer

# Container logs are unbounded by default; cap them before anything starts.
sudo tee /etc/docker/daemon.json > /dev/null <<'JSON'
{ "log-driver": "json-file", "log-opts": { "max-size": "10m", "max-file": "3" } }
JSON
sudo systemctl restart docker
docker network inspect shared-infra-net   # must FAIL: "No such network"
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
# expect both "amd64" and "arm64"
```

Two files, never committed, never pasted into a chat or a ticket. Copy them
from the current server over SSH (the laptop in between is fine), then edit.
Variable **names** only:

**Root `.env`**

| Group | Variables | Where the value comes from |
|---|---|---|
| Must be identical to today | `APP_KEY` | current server. Without it the `encrypted` columns (`transactions.refund_account_number`) cannot be read. |
| Copy unchanged | `INTERNAL_SERVICE_KEY`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, `KOMERCE_API_KEY`, `KEY_RAJA_ONGKIR`, `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URL`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `OPS_ALERT_EMAIL`, `APP_URL`, `FRONTEND_URL`, `FRONTEND_URLS`, `BUYER_APP_URL`, `SELLER_APP_URL`, `CORS_ALLOWED_ORIGINS`, `DB_DATABASE`, `DB_MONGO_DATABASE`, `REDIS_PREFIX`, and any `LOG_*` | current server. The domains do not change, so nothing changes at Midtrans, Google or the mail provider. |
| Generate new | `DB_PASSWORD`, `DB_MONGO_PASSWORD`, `REDIS_PASSWORD` | `openssl rand -hex 32`, once each. The old values belong to the shared instances. |
| Set to these names | `DB_USERNAME` (keep the current name), `DB_MONGO_USERNAME` (any name; it becomes this instance's root user), `REDIS_USERNAME=default`, `DB_MONGO_AUTHENTICATION_DATABASE=admin` | this runbook |
| New | `COMPOSE_FILE=docker-compose.yml:docker-compose.oracle.yml` | this runbook. Makes every manual `docker compose` command use the same stack as the deploy script. |
| Remove if present | `DB_HOST`, `DB_PORT`, `DB_MONGO_HOST`, `DB_MONGO_PORT`, `REDIS_HOST`, `REDIS_PORT`, `DB_HOST_PORT`, `NGINX_HOST_PORT` | the defaults (`shared-postgres:5432`, `shared-mongo:27017`, `shared-redis:6379`, nginx on `127.0.0.1:80`) are what this stack provides |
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

**Phase A, run in rehearsal** (with a dummy `.env`).

```bash
docker compose config --services | sort | tr '\n' ' '
# api chat-service frontend frontend-seller nginx ollama queue
# recommendation-service reverb scheduler shared-mongo shared-postgres shared-redis
docker compose config | grep -cE 'external: true|jenkins|k6|mongo-express'   # 0
docker compose config | awk '/mem_limit:/ {gsub(/"/,"",$2); s+=$2} END {printf "%.2f GB\n", s/1e9}'   # 8.99 GB
```

## 4. Datastores and a first copy of the data

Do this once as a rehearsal, days before the cutover, with a normal weekly
backup; the cutover repeats it with a final one.

On the **current server**, the backup script now also archives the uploaded
files. It gets there with the next deploy after the merge.

**Phase B, not yet run** (the script itself ran in rehearsal).

```bash
# current server
cd ~/testingDeploy/marketplace && sh scripts/backup-db.sh
ls -l ~/backups/blukios/latest   # postgres.dump mongo.archive.gz storage.tar.gz created_at
```

Copy `latest/` to the VM. The current server is reachable only over the
admin's Tailscale, and its node key had expired on 2026-12-03: this step
needs the admin first.

**Phase B, not yet run.**

```bash
# laptop
scp -r 'fatihtesting@100.77.244.19:backups/blukios/latest' ./blukios-latest
scp -r ./blukios-latest 'ubuntu@<vm-public-ip>:restore'
```

On the **VM**, start only the datastores. The first start creates the
database, the application role (owner of this instance) and the `cube` and
`earthdistance` extensions.

**Phase A, run in rehearsal.**

```bash
cd /home/ubuntu/marketplace
docker compose up -d shared-postgres shared-mongo shared-redis
docker compose ps        # all three "healthy"
```

Restore into the empty stores. Each command reads the credentials from the
container's own environment, so no password is typed.

**Phase A, run in rehearsal** (with a backup of the rehearsal's own data:
2 users, 1 store, 2 products, 4 uploaded files).

```bash
B=~/restore
docker exec -i shared-postgres sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --no-owner --no-privileges --exit-on-error' < $B/postgres.dump
docker exec -i shared-mongo sh -c 'mongorestore --quiet -u "$MONGO_INITDB_ROOT_USERNAME" -p "$MONGO_INITDB_ROOT_PASSWORD" --authenticationDatabase admin --archive --gzip' < $B/mongo.archive.gz
tar -xzf $B/storage.tar.gz -C api-blue/storage/app
```

Verify against the source. Run the same query on both sides and compare.

**Phase A, run in rehearsal** (counts and file hashes were identical).

```bash
docker exec -i shared-postgres sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -At' <<'SQL'
select 'users', count(*) from users union all
select 'stores', count(*) from stores union all
select 'products', count(*) from products union all
select 'product_images', count(*) from product_images union all
select 'transactions', count(*) from transactions union all
select 'migrations', count(*) from migrations order by 1;
SQL
find api-blue/storage/app/public -type f | wc -l
```

On the current server the instance is shared and the role is not the
container's own: run the same SQL there with `psql -U <DB_USERNAME> -d blukios`
and give the password the way `scripts/backup-db.sh` does (by variable name,
never on the command line).

`api-blue/storage/app/private` is not in the backup. No code wrote to it at
`7d39b0c`; if `ls` shows files there on the current server, copy them by
hand and report it.

## 5. Pull-based deploy

`scripts/deploy-pull.sh` deploys `origin/main` when, and only when, its
GitHub Actions run is green. It needs no token: one anonymous API request
per run, and only while `main` is ahead of what is deployed.

Install the units and run the first deploy by hand, so its output is in
front of you:

**Phase B, not yet run** (`systemd-analyze verify` passed on both unit
files on Ubuntu 24.04 in Phase A; the script ran in rehearsal with
stand-ins for GitHub's API and for `docker pull`).

```bash
sudo cp deploy/oracle/blukios-deploy.service deploy/oracle/blukios-deploy.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo sh scripts/deploy-pull.sh          # first deploy; pulls about 3 GB of images
cat api-blue/storage/app/deployed-ok    # the commit now serving
sudo systemctl enable --now blukios-deploy.timer
```

The chat model is not in any image. Pull it once, then load it:

**Phase A, run in rehearsal** (pull 133 s, load 16 s, 2.09 GiB resident).

```bash
docker compose exec -T ollama ollama pull qwen3:1.7b
docker compose exec -T ollama ollama run qwen3:1.7b ""
docker compose exec -T ollama ollama ps      # qwen3:1.7b ... UNTIL Forever
```

Operating it:

**Phase B, not yet run.**

```bash
systemctl list-timers blukios-deploy.timer
journalctl -u blukios-deploy.service -n 50 --no-pager
sudo systemctl stop blukios-deploy.timer     # pause deploys
sudo systemctl start blukios-deploy.timer    # resume
```

| The log says | Meaning | Do |
|---|---|---|
| nothing | `main` is what is deployed | nothing |
| `GitHub CI for <sha>: failure. Not deploying.` | red run | fix `main`; the next green commit deploys |
| `GitHub CI for <sha>: unavailable. Not deploying.` | still running, cancelled, or the API did not answer | wait; it asks again in 5 minutes |
| `another deploy is running` | the lock is held | nothing |
| exit 1 right after `deploying <sha>` | an image for that commit is not on GHCR | look at that commit's `Image …` jobs; nothing was changed on the VM |
| `FAILED: migration; containers left as they were` | the migration failed | the new code is already on disk (bind mount) and is retried every 5 minutes: pause the timer, fix forward on `main`, resume |
| `FAILED: <sha> is not serving after 3 minutes` | API or a frontend does not report that commit | `docker compose ps`, `docker compose logs --tail 50 api`; it retries by itself |
| `shared-infra-net exists … Refusing.` | this is the current server | stop; wrong machine |

After a failed deploy `/api/health` already shows the new commit as
`version` (it reports the checkout). `api-blue/storage/app/deployed-ok` is
the last commit that was verified as serving.

The unit runs as root, because the containers own `api-blue/storage`, where
the deployed commit is recorded. Files that git replaces in the checkout then
belong to root: run git in that checkout with `sudo`, or leave it to the timer.

The script recreates the application containers only. Postgres, Mongo and
Redis are started once, by hand; a change to their definition needs
`docker compose up -d shared-postgres shared-mongo shared-redis` by hand, at
a time of your choosing.

Artisan by hand, always as `www-data`. A log file created by root stops
php-fpm, the queue and the scheduler from logging until the next day's file
(seen in rehearsal):

**Phase A, run in rehearsal.**

```bash
docker compose exec -T -u www-data api php artisan migrate:status
```

## 6. Tunnel

**Phase B, not yet run.**

Before changing anything, write down the current DNS records of
`blukios.store` and `seller.blukios.store` in the Cloudflare zone (type,
target, proxied or not). Those two lines are the rollback.

1. Cloudflare Zero Trust → Networks → Tunnels → Create a tunnel
   (`blukios-oracle`), connector type Cloudflared. The dashboard shows an
   install command with a token. The token is a secret: paste it into the
   VM's terminal only.
2. On the VM, install `cloudflared` for arm64 from Cloudflare's package
   repository and register the service with that command
   (`sudo cloudflared service install <token>`).
3. Add one public hostname that is **not** a production name, for example
   `oracle-test.blukios.store` → `http://localhost:80`. Use it for the smoke
   checks in section 8. nginx answers any unknown host name with the buyer
   app; the seller app is checked locally with a `Host` header.

Do not add the VM's connector to the current server's tunnel: Cloudflare
would send part of the live traffic to the VM at once.

## 7. Cutover

**Phase B, not yet run.** Pick a window with the owner; the site is
read-only-broken (API returns 503) from step 2 to step 7. In rehearsal the
restore and first deploy took under two minutes with tiny data; allow 30
minutes.

1. On the VM: pause deploys, and empty the rehearsal data.
   ```bash
   sudo systemctl stop blukios-deploy.timer
   cd /home/ubuntu/marketplace
   docker compose down
   docker volume rm marketplace_postgres_data marketplace_mongo_data marketplace_redis_data
   find api-blue/storage/app/public -mindepth 1 ! -name .gitignore -delete
   ```
2. On the current server: stop writes. Maintenance mode makes the API
   answer 503; the queue and scheduler stop so nothing changes underneath
   the dump. A Midtrans notification that arrives now gets 503; check the
   Midtrans dashboard for unsent ones after the cutover.
   ```bash
   cd ~/testingDeploy/marketplace
   docker exec -u www-data blue-api php artisan down --retry=60
   COMPOSE_FILE=docker-compose.yml:docker-compose.prod.yml docker compose -p marketplace stop queue scheduler
   ```
3. On the current server: the final backup, `sh scripts/backup-db.sh`.
   Write down the counts (query in section 4).
4. Copy `latest/` to the VM and restore it: section 4, from "start only the
   datastores". Compare the counts with step 3. A difference stops the
   cutover: go to Rollback.
5. On the VM: `sudo sh scripts/deploy-pull.sh`, then load the chat model
   (section 5).
6. Smoke checks through the test hostname (section 8).
7. Switch the two production hostnames: in the Cloudflare dashboard remove
   `blukios.store` and `seller.blukios.store` from where they point now and
   add both as public hostnames of `blukios-oracle` → `http://localhost:80`.
8. Smoke checks again, through the real names. Then
   `sudo systemctl start blukios-deploy.timer`.

Do not run `php artisan up` on the current server. It stays in maintenance
mode so that nothing can write to the old database by accident.

## 8. Smoke checks

**Phase A, run in rehearsal** against `http://127.0.0.1`. The same checks
through a Cloudflare hostname have not been run.

```bash
sha=$(cat api-blue/storage/app/deployed-ok)
curl -fsS http://127.0.0.1/api/health            # 200, "database":"connected", "version" = $sha
curl -fsS http://127.0.0.1/build-commit.txt      # $sha (buyer app)
curl -fsS -H 'Host: seller.blukios.store' http://127.0.0.1/build-commit.txt   # $sha (seller app)
docker compose ps                                # 13 services, datastores "healthy"
docker logs --since 3m blue-scheduler 2>&1 | grep QueueHeartbeatJob   # a tick every minute
docker logs --since 3m blue-queue 2>&1 | grep DONE                    # the queue ran it
```

By hand, in a browser, after step 7 (**Phase B, not yet run**):

| Check | Exercises |
|---|---|
| Open a product with photos | restored uploads, nginx `/storage` |
| Log in as a seller, edit a product, upload a photo | writes, the queue (`ProcessProductImageJob`), WebP on arm64 |
| Search, 3+ characters | Postgres full-text index |
| Store list sorted by distance | `cube` / `earthdistance` |
| Open an old transaction with a refund account | `APP_KEY` is the right one |
| Send a chat message to a store with the AI assistant on | Reverb, chat-service, Ollama |
| Password-reset email arrives | mail settings |
| A sandbox payment reaches "paid" | Midtrans notification through the new tunnel |

## 9. Rollback

**Phase B, not yet run.**

Until step 7 nothing public has changed: on the current server run
`docker exec -u www-data blue-api php artisan up` and
`docker compose -p marketplace start queue scheduler` (with the same
`COMPOSE_FILE` as in step 2), and the old site is back as it was.

After step 7, rolling back means pointing the two hostnames back to the
records written down in section 6, then the same two commands. Anything
written on the VM in between (orders, payments, uploads) is then **not** on
the current server. Either accept losing it or copy it back the way it
came (`scripts/backup-db.sh` on the VM, restore on the current server into
the shared instances, which needs the admin). Decide within the window;
the longer the VM serves, the more there is to carry back.

## 10. After the cutover

**Phase B, not yet run.**

Backups on the VM, same script, same schedule:

```bash
mkdir -p ~/backups/blukios && chmod 700 ~/backups ~/backups/blukios
cd /home/ubuntu/marketplace && sh scripts/backup-db.sh
( crontab -l 2>/dev/null; echo '20 2 * * 0 cd /home/ubuntu/marketplace && sh scripts/backup-db.sh >> ~/backups/blukios/backup.log 2>&1' ) | crontab -
```

The model must be loaded again after every reboot (see Idle reclaim):

```bash
( crontab -l; echo '@reboot sleep 180 && cd /home/ubuntu/marketplace && docker compose exec -T ollama ollama run qwen3:1.7b "" > /dev/null 2>&1' ) | crontab -
```

On the laptop, point the weekly pull at the VM (PowerShell):

```powershell
setx BLUKIOS_BACKUP_REMOTE "ubuntu@<vm-public-ip>"
powershell -File scripts\pull-backup.ps1 -Remote "ubuntu@<vm-public-ip>"   # once by hand
Get-Content $env:USERPROFILE\backups\blukios-pull.log -Tail 1               # "... with uploads"
```

On the current server, leave everything in place but stopped for **14
days**. Only then, and only Blukios' own things:

1. Stop and remove the `blue-*` containers and the `marketplace_*` volumes.
2. Remove the backup line from the deploy user's crontab.
3. Ask the admin to disable the Blukios job in Jenkins (through its UI) and
   to drop the `blukios` database, the `blukios_mongo` database and the
   Blukios Redis user from the shared instances.
4. Remove `Jenkinsfile`, `docker-compose.prod.yml` and the Jenkins sections
   of the README in a separate change.

Never stop, remove or reconfigure anything on that server that is not named
`blue-*` or `marketplace_*`.

## Idle reclaim

Oracle may reclaim an Always Free instance it considers idle: over 7 days,
CPU utilisation at the 95th percentile below 20 %, **and** network
utilisation below 20 %, **and** memory utilisation below 20 % (the memory
condition applies to A1 shapes). All three must hold, so staying above 20 %
on memory is enough.

Measured in rehearsal on a 11.8 GB amd64 VM, the whole stack running and idle:

| | Memory used (`free -m`) | Share |
|---|---|---|
| Chat model not loaded | 1,695 MB | 14 % (**below** the line) |
| `qwen3:1.7b` loaded (`OLLAMA_KEEP_ALIVE=-1` keeps it) | 3,123 MB | 27 % |

So this stack is above the line only while the model is in memory, and the
model is loaded by the first chat request or by the `ollama run … ""` line
in section 10, not at boot. CPU and network of a quiet shop will be under
20 %. Check weekly for the first month:

**Phase A, run in rehearsal** (on the VM itself: Phase B).

```bash
free -m | awk '/^Mem:/ {printf "memory used: %d%%\n", $3*100/$2}'   # must stay above 20
docker compose exec -T ollama ollama ps                             # qwen3:1.7b listed
```

and in the OCI console: Instance → Metrics → Memory Utilization, 7 days.
Oracle's number may differ from `free`; the console is the one that counts.
If it sits under 20 %, tell the owner before day 7.

## Chat replies on two ARM cores

One reply (24 prompt tokens, 177 generated) took 8.9 s at 21 tokens/s on the
laptop's 20 threads in rehearsal. Two Ampere cores will be several times
slower; nobody has measured it. The limits a reply must fit in:
`GenerateAiChatReplyJob` 120 s, two tries; chat-service's call to Ollama
180 s (`OLLAMA_TIMEOUT_S`); `queue:work --timeout=90`.

Measure on the VM before the cutover:

**Phase B, not yet run on arm64** (ran on amd64 in rehearsal).

```bash
time docker compose exec -T ollama ollama run qwen3:1.7b --verbose "Jawab dalam satu kalimat pendek: apa itu marketplace?"
# read "eval rate" (tokens/s) and "total duration"
```

If a typical reply takes more than about 60 s, AI replies will time out
under any load. The fallback needs no deploy: switch the assistant off per
store (`stores.ai_assistant_enabled`, the seller's store settings); buyers'
messages then reach the seller as ordinary chat. Tell the owner the measured
rate either way.

## Follow-ups

Not part of this move:

- **Monitoring.** The ops Prometheus scraped the current server over the
  Docker bridge; it cannot reach the VM, and the Oracle stack publishes no
  scrape ports. `ops:check` emails (`OPS_ALERT_EMAIL`) keep working, since
  they come from the app. An external uptime check on `/api/health` is the
  cheapest replacement; moving Prometheus and Grafana is its own task.
- **The Redis password** is on `redis-server`'s command line, as in local
  development. On a single-tenant VM only root and the `docker` group can
  read it; both can read `.env` anyway.
- **A failed migration** leaves the new code live in the old containers
  until it is fixed, as it does under Jenkins today.
