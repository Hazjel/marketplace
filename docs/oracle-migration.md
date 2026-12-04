# Moving production to an Oracle Cloud Always Free VM (ARM)

Blukios runs on a shared server (`100.77.244.19`) that keeps going down
because of other tenants. This runbook moves all of it to one dedicated
Oracle Cloud Always Free VM: `VM.Standard.A1.Flex`, 2 OCPU / 12 GB, arm64,
at no extra cost.

The work has two phases:

- **Phase A (repository only):** the Phase A implementation is present: the
  standalone compose stack, multi-arch images, the pull-based deploy, backups
  that include uploaded files, and this runbook. Both architectures built in
  CI for the pushed PR head `6024a8f` (run 47195318341, ten image jobs).
  Later commits, the post-merge registry manifests, the A1 runtime and the
  full green CI gate remain to be verified.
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
| Memory limits of the stack | 8,448 MiB (8.86 GB) over the 13 services that always run; 8,576 MiB (8.99 GB) while a deploy's migration container runs next to them | computed from the rendered config, with and without `--profile deploy`, Phase A |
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

**Rehearsal values first.** From the first copy of the data (section 4) to
step 7 of the cutover, the VM holds real customers' data without being
production. It runs the scheduler and the queue like production does, so
anything it could send must have nowhere to go. Until step 7:

| Variable | Rehearsal value | Why |
|---|---|---|
| `MAIL_HOST`, `MAIL_PORT` | `127.0.0.1`, `1025` (nothing listens there) | no mail to customers from the copy |
| `MAIL_USERNAME`, `MAIL_PASSWORD`, `OPS_ALERT_EMAIL` | empty | no SMTP login, no alert mail |
| `MIDTRANS_SERVER_KEY` | `SB-Mid-server-rehearsal` (Compose requires a value) | no call that Midtrans accepts |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `KOMERCE_API_KEY`, `KEY_RAJA_ONGKIR` | empty | no provider acts for the copy |
| `api-blue/.env` | a copy of `api-blue/.env.example`, not the production file | it is where `FIREBASE_CREDENTIALS` and the other provider settings live |

`APP_KEY` is the production one from the start (the restored data needs it).
The production values of the table above go in at step 7 of section 7, not
before. Section 6 has the command that shows the rehearsal values are in
effect.

Check the stack renders, and that it is the right stack:

**Phase A, run in rehearsal** (with throwaway secrets).

```bash
sh deploy/oracle/compose.sh config --services | sort | tr '\n' ' '
# api chat-service frontend frontend-seller nginx ollama queue
# recommendation-service reverb scheduler shared-mongo shared-postgres shared-redis
sh deploy/oracle/compose.sh config | grep -cE 'external: true|jenkins|k6|mongo-express' || true   # 0
sh deploy/oracle/compose.sh config | awk '/mem_limit:/ {gsub(/"/,"",$2); s+=$2} END {printf "%.2f GB\n", s/1e9}'   # 8.86 GB
sh deploy/oracle/compose.sh --profile deploy config | awk '/mem_limit:/ {gsub(/"/,"",$2); s+=$2} END {printf "%.2f GB\n", s/1e9}'   # 8.99 GB, during a deploy
docker compose -f docker-compose.yml -f docker-compose.oracle.yml config > /dev/null   # must FAIL: "Run it through …compose.sh"
```

## 4. A first copy of the data (rehearsal)

Do this once, days before the cutover, with a backup of the running site;
the cutover (section 7) repeats it with a final one, taken while the source
is frozen. **Every copy goes into a directory of its own, named after that
backup's `created_at`, and a directory is never reused**: copying a second
backup onto an existing directory is how an old dump gets restored by
mistake. From the backup to the restore, each step is one command that
either prints its `OK` line or stops; nothing here goes on after a `STOP`.

**Before any production data reaches the VM**, the VM's `.env` holds the
rehearsal values of section 3 and nothing public points at the VM (section
6). The copy contains customers' names, addresses and phone numbers.

On the **current server**, take a backup that carries its own facts.
`--with-facts` writes `facts.txt` (the row count of every table, the
document count of every Mongo collection, path and SHA-256 of every upload)
into the backup and lists it in `SHA256SUMS`, so the facts cannot belong to
another backup. The script gets there with the next deploy after the merge.

**Phase B, not yet run** (both scripts ran in rehearsal).

```bash
# current server
cd ~/testingDeploy/marketplace && sh deploy/oracle/snapshot.sh take
# SNAPSHOT OK created_at=<value> stamp=<stamp> dir=<directory>     <- write all three down. Anything else: stop.
```

`take` runs `scripts/backup-db.sh --with-facts` and accepts only a backup
that this very run published: exit 0, or exit 3 (the backup is in place,
only `ops:backup-done` failed; it says so). On any other exit the old
backup is still in `latest/` and `take` prints `STOP`. `dir=` is where the
backup is: `backups/blukios/latest` in the home of the user who ran `take`,
which is what the copy below reads. Run `take` as that user, not through
`sudo` (it refuses: the backup would go to root's home). On a site that is
not frozen the facts are a few seconds younger than the dumps; if the
restore below reports a difference for that reason, take another backup.

Copy the files, not the directory, into a new directory on each side. The
current server is reachable only over the admin's Tailscale, and its node
key had expired on 2026-12-03: this step needs the admin first.

**Phase B, not yet run.** One command, chained: a failed step ends it.

```bash
# laptop (Git Bash). mkdir without -p: it must fail if the name is taken.
stamp=<stamp from the line above>
mkdir "blukios-$stamp" &&
  scp 'fatihtesting@100.77.244.19:backups/blukios/latest/*' "blukios-$stamp/" &&
  ssh ubuntu@<vm-public-ip> "mkdir -m 700 restore-$stamp" &&
  scp "blukios-$stamp"/* "ubuntu@<vm-public-ip>:restore-$stamp/" &&
  echo "COPY OK restore-$stamp"
```

On the **VM**, one command checks the copy, replaces whatever data the stack
has, and compares the result with the backup's own facts. It runs as root
(the containers own the upload directory) and holds the deploy lock from
its first step to its last, so no deploy can start in between:

1. `created_at` in the directory equals the value given, and every file,
   `facts.txt` included, matches `SHA256SUMS`. Otherwise it stops here and
   nothing has been touched.
2. The stack is stopped; its database, Mongo and Redis volumes and its
   uploads are removed.
3. Postgres, Mongo and Redis are started empty and the backup is restored.
   No password is typed or passed as an argument (the Mongo one goes through
   a file inside the container, removed afterwards).
4. `snapshot-facts.sh` runs against the restored data and must equal
   `facts.txt` line for line.

**Phase A, run in rehearsal** (with a backup of the rehearsal's own data,
copied with `scp` between two local directories).

```bash
cd /home/ubuntu/marketplace
sudo sh deploy/oracle/snapshot.sh restore ~/restore-<stamp> '<created_at>'
# RESTORE OK created_at=<value>. The application is stopped; ...     Anything else: stop.
stat -c '%u:%g %a %n' api-blue/storage/app/public    # 33:33, www-data in the containers
```

What `RESTORE OK` does and does not show: the row count of every table, the
document count of every Mongo collection, and the path and content hash of
every upload are the same as when the backup was taken. It does not compare
the contents of database rows or documents. Those are carried by
`postgres.dump` and `mongo.archive.gz`, whose digests were checked in step 1
and which `pg_restore --exit-on-error` and `mongorestore` loaded without
error.

Redis starts empty. The queue was not copied (on a frozen source it is
empty, section 7) and neither were the idempotency results (see
[Idempotency results](#idempotency-results-in-redis)).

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
sudo sh scripts/deploy-pull.sh          # first deploy; pulls about 3 GB of images. After a restore: --force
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
| `another deploy is running` | the lock is held (a deploy, or `snapshot.sh restore`). With `--force` the exit status is 1: nothing was done | the timer tries again by itself; by hand, wait and repeat |
| `the database has no roles: seeding roles and permissions (ProductionSeeder)` | the database is a new, empty one (a rehearsal without a restore). Roles and permissions only, no account | nothing. On a restored production database this line must not appear |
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
Redis are started by `snapshot.sh restore` (or, for a stack without data, by
`sh deploy/oracle/compose.sh up -d shared-postgres shared-mongo shared-redis`);
a change to their definition needs that same command by hand, at a time of
your choosing.

On a database that has no roles at all, the deploy seeds roles and
permissions (`ProductionSeeder`, no accounts) before it starts the
application. The API's own first-start setup does not run on this stack:
its marker file `api-blue/storage/.initialized` is tracked in git.

Artisan by hand, always as `www-data`. A log file created by root stops
php-fpm, the queue and the scheduler from logging until the next day's file
(seen in rehearsal):

**Phase A, run in rehearsal.**

```bash
sh deploy/oracle/compose.sh exec -T -u www-data api php artisan migrate:status
```

## 6. Tunnel and access before the cutover

**Phase B, not yet run**, except the one block labelled otherwise.

Until the cutover the VM holds a copy of production data and must not act
for production. Two rules:

- **Only the operator reaches it.** The VM's nginx listens on `127.0.0.1`.
  Look at the rehearsal copy through an SSH forward, which needs nothing
  from Cloudflare: `ssh -L 8080:127.0.0.1:80 ubuntu@<vm-public-ip>`, then
  `http://localhost:8080` in the browser (seller app: a `Host` header, as
  in section 8).
- **Nothing leaves it.** The rehearsal `.env` of section 3 sends mail to a
  port nobody listens on, has no alert address and no provider keys. Check
  before the first deploy with data on the VM (values are shown only where
  they are not secrets):

  **Phase A, run in rehearsal** (with the rehearsal's values).

  ```bash
  sh deploy/oracle/compose.sh config | awk '
    /^ +(MAIL_HOST|MAIL_PORT|OPS_ALERT_EMAIL): / { print $1, $2 }
    /^ +(MAIL_PASSWORD|GOOGLE_CLIENT_SECRET|KOMERCE_API_KEY|KEY_RAJA_ONGKIR): / { print $1, ($2 == "\"\"" ? "empty" : "SET") }
    /^ +MIDTRANS_SERVER_KEY: / { print $1, ($2 ~ /^SB-Mid-server-rehearsal/ ? "rehearsal placeholder" : "NOT the placeholder") }' | sort -u
  # GOOGLE_CLIENT_SECRET: empty      KEY_RAJA_ONGKIR: empty      KOMERCE_API_KEY: empty
  # MAIL_HOST: 127.0.0.1             MAIL_PASSWORD: empty        MAIL_PORT: "1025"
  # MIDTRANS_SERVER_KEY: rehearsal placeholder                   OPS_ALERT_EMAIL: ""
  ```

  The scheduler and the queue run in the rehearsal too (the deploy starts
  them): with those values a cancelled order or an `ops:check` alert on the
  copy ends in the VM's log, not in a customer's inbox.

Before changing anything in Cloudflare, write down for `blukios.store`
**and** `seller.blukios.store`, with a screenshot of each page:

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

   **Phase B, not yet run.**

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
3. To see that the tunnel itself works, add one public hostname that is
   **not** a production name, for example `oracle-test.blukios.store` →
   `http://localhost:80`, and put it behind Cloudflare Access **before**
   saving it: Zero Trust → Access → Applications → Add (self-hosted), that
   hostname, one policy that allows the owner's e-mail address and nobody
   else. Open it once, see the login page and then the shop; an anonymous
   window must see the login page only. Nobody else can reach the copy
   through it.

Do not add the VM's connector to the current server's tunnel: Cloudflare
would send part of the live traffic to the VM at once.

## 7. Cutover

**Phase B, not yet run**, except the blocks labelled otherwise. Pick a
window with the owner, at least 24 hours after the last checkout if that
can be arranged (step 3 says why). The site answers 503 on the API from
step 3 to step 10. In rehearsal the restore and first deploy took under two
minutes with tiny data; allow 30 minutes.

Each of steps 3, 4, 6 and 7 is one command that ends in an `OK` line or
stops. Do not go on after a `STOP`, and do not repair by hand what a step
refused: go to Rollback instead.

1. **Freeze Jenkins (owner, in the Jenkins web UI; nothing over SSH).** Open
   the Blukios job and click "Disable Project" **first**: from that moment no
   new build can start. Then wait until the build that may be running has
   finished. A deploy on the old server would start its queue and scheduler
   again. The job stays disabled for the 14 days of section 10.
2. **VM: stop deploys and wait for a running one.** Stopping the timer does
   not stop a deploy that has already started.

   **Phase B, not yet run.**

   ```bash
   sudo systemctl stop blukios-deploy.timer
   until s=$(systemctl is-active blukios-deploy.service); [ "$s" = inactive ] || [ "$s" = failed ]; do sleep 5; done
   ```
3. **Current server: freeze.** `deploy/oracle/freeze.sh` does, in this
   order: maintenance mode (the API answers 503, so no request creates a
   job; a Midtrans notification that arrives now gets 503, check the
   Midtrans dashboard for unsent ones afterwards); stops the scheduler,
   which dispatches jobs too; **drains the queue with a worker started with
   `--force`**, because the regular worker pauses in maintenance mode and
   waiting for it would never end; requires pending, delayed and reserved to
   be 0; stops the worker and checks that neither container runs; and counts
   the checkouts of the last 24 hours.

   **Phase A, run in rehearsal** (on the rehearsal stack, starting with one
   job waiting in the queue).

   ```bash
   cd ~/testingDeploy/marketplace     # the VM: /home/ubuntu/marketplace
   sh deploy/oracle/freeze.sh; echo "exit $?"
   # FROZEN: queue empty, workers stopped, no checkout in the last 24 hours      exit 0
   ```

   - `exit 0`: go on.
   - `exit 4` (`FROZEN, BUT: n checkout(s) in the last 24 hours`): the
     source is frozen, but customers who checked out in that time may still
     retry and must get their first answer again. Read
     [Idempotency results](#idempotency-results-in-redis) and decide there
     before going on.
   - `exit 5` (`STOP: frozen, but the checkouts … could not be counted`):
     the source is frozen like at `exit 0`, but Postgres did not answer the
     count. Fix the cause and run `freeze.sh` again; do not go on, and do not
     roll back for this alone.
   - anything else (`STOP: …`): not frozen. A job that will not finish, or a
     delayed job, is a decision for the owner, not something to delete. The
     old site comes back with the three commands at the top of section 9.

   A container stopped by hand is not restarted by Docker; only a deploy
   would start it, and Jenkins is frozen. Failed jobs are rows in Postgres:
   they travel in the dump.
4. **Current server: the final backup.**

   **Phase A, run in rehearsal** (on the rehearsal stack; also with Mongo
   stopped, which must print `STOP` and leave the older backup alone).

   ```bash
   sh deploy/oracle/snapshot.sh take
   # SNAPSHOT OK created_at=<value> stamp=<stamp> dir=<directory>      <- write all three down
   ```

   Only that line means a backup of the frozen data exists. `STOP: …` means
   `latest/` still holds an **older** backup: do not copy it.
5. **Copy it into a new directory on each side** (the chained command of
   section 4, with the new stamp). It must end in `COPY OK`. If `mkdir`
   says the directory exists, the stamp is from an older backup: stop.
6. **VM: replace the rehearsal data with the final backup.** One command:
   it checks the copy against the `created_at` from step 4 and against
   `SHA256SUMS`, and only then, holding the deploy lock throughout, stops
   the stack, removes the rehearsal data, restores, and compares the result
   with the backup's facts.

   **Phase A, run in rehearsal.**

   ```bash
   cd /home/ubuntu/marketplace
   sudo sh deploy/oracle/snapshot.sh restore ~/restore-<stamp> '<created_at>'
   # RESTORE OK created_at=<value>. The application is stopped; ...
   ```

   A `STOP` before `RESTORE OK` after the data was removed leaves the VM
   without data and the old server untouched: go to Rollback ("before step
   9"), then find out why.

   If step 3 ended with `exit 4` and the decision was to carry the
   idempotency results over, import them now
   ([Idempotency results](#idempotency-results-in-redis)).
7. **VM: production values, then start the application.** Replace the
   rehearsal values in `.env` and `api-blue/.env` with the production ones
   (section 3); from here on mail, alerts and providers are real. `main` has
   not moved since the rehearsal, so a plain run would do nothing; `--force`
   still checks CI, migrates and starts everything, and exits 1 if CI is not
   green, GitHub did not answer, or another deploy holds the lock. The gate:
   do not go on unless the script exits 0 **and** all four lines below are
   printed.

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
8. **Smoke checks** (section 8), through the SSH forward of section 6.
9. **Switch the two production names, DNS only.** In the Cloudflare
   dashboard, for `blukios.store` and for `seller.blukios.store`: delete
   the DNS record noted in section 6, then add the name as a public hostname
   of `blukios-oracle` → `http://localhost:80` (this creates the new DNS
   record). **Do not remove either name from the old tunnel's routes.**
   Remove the test hostname and its Access application.
10. **Smoke checks again, through the real names.** Then
    `sudo systemctl start blukios-deploy.timer`.

Do not run `php artisan up` on the current server. It stays in maintenance
mode, with its queue and scheduler stopped and its Jenkins job disabled, so
that nothing can write to the old database by accident.

## 8. Smoke checks

**Phase A, run in rehearsal** against `http://127.0.0.1` (on the VM, or
through the SSH forward of section 6 with `localhost:8080`). The same checks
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

**Phase B, not yet run**, except the block labelled otherwise.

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

1. **Stop deploys on the VM and wait for a running one.** After step 10 the
   timer is running again; a deploy that is under way would start the
   queue and the scheduler after they were stopped.

   ```bash
   sudo systemctl disable --now blukios-deploy.timer
   until s=$(systemctl is-active blukios-deploy.service); [ "$s" = inactive ] || [ "$s" = failed ]; do sleep 5; done
   ```
2. **Freeze the VM and take its backup, holding the deploy lock.** The same
   two commands as on the way in: `freeze.sh` drains the queue before the
   workers stop, so no accepted job is left out of the dump, and
   `snapshot.sh take` accepts only the backup it just made. The lock is the
   one the deploy takes: while this shell holds it, nothing can start the
   application again. It stays held until Enter is pressed. **Press Enter
   only when the whole rollback is finished** (after step 6).

   Only the lock needs root. The two scripts run as the login user
   (`sudo -H -u "$(id -un)"`), so the backup goes to that user's
   `backups/blukios/latest`, which step 3 copies. Run as root it would go to
   `/root/backups/blukios`, and step 3 would copy the older weekly backup
   instead; `take` refuses to run that way.

   **Phase A, run in rehearsal** (as a login user with `sudo`; while it
   waited for Enter, a deploy could not take the lock).

   ```bash
   cd /home/ubuntu/marketplace
   sudo flock -n /var/lib/blukios-deploy/lock sudo -H -u "$(id -un)" sh -c '
     sh deploy/oracle/freeze.sh; rc=$?
     [ "$rc" = 0 ] || [ "$rc" = 4 ] || exit "$rc"
     sh deploy/oracle/snapshot.sh take || exit 1
     echo "The deploy lock is held. Press Enter only when the rollback is finished."; read -r _
   '
   # SNAPSHOT OK created_at=<value> stamp=<stamp> dir=/home/ubuntu/backups/blukios/latest      <- write all three down
   ```

   `flock -n` fails at once if a deploy still holds the lock: repeat step 1.
   `freeze.sh` exit 4 here means the VM took checkouts; their idempotency
   results are in the VM's Redis
   ([Idempotency results](#idempotency-results-in-redis)).
3. **Decide what happens to what the VM accepted** (orders, payments,
   uploads since step 9). Either the owner accepts losing it, or it is
   carried back. What is carried back is the backup of step 2 and no other:
   the directory its `SNAPSHOT OK` line printed, with that `created_at`. The
   weekly backup (section 10) is written to the same `latest/`, so the copy
   is checked on the current server before anyone restores from it:

   **Phase B, not yet run** (`check` ran in rehearsal, on a copy of the
   backup of step 2 and on a copy of a weekly one, which it refused).

   ```bash
   # laptop (Git Bash). One command, chained: a failed step ends it.
   stamp=<stamp from step 2>
   mkdir "blukios-rollback-$stamp" &&
     scp 'ubuntu@<vm-public-ip>:backups/blukios/latest/*' "blukios-rollback-$stamp/" &&
     ssh fatihtesting@100.77.244.19 "mkdir -m 700 rollback-$stamp" &&
     scp "blukios-rollback-$stamp"/* "fatihtesting@100.77.244.19:rollback-$stamp/" &&
     echo "COPY OK rollback-$stamp"
   # current server
   cd ~/testingDeploy/marketplace && sh deploy/oracle/snapshot.sh check ~/rollback-<stamp> '<created_at from step 2>'
   # CHECK OK created_at=<value>      Anything else: stop, nothing is restored from this copy.
   ```

   Restoring it into the shared instances there needs the admin, and
   `snapshot.sh restore` must **not** be used on that server (it refuses
   there): the instances are shared. Afterwards the output of
   `sh deploy/oracle/snapshot-facts.sh` on the current server must equal
   `~/rollback-<stamp>/facts.txt` (`diff`). The longer the VM served, the
   more there is to carry back.
4. **Point both names back.** For each name: delete the DNS record created
   in step 9 and re-create the one noted in section 6 (same type, target
   and proxy setting). Check in the old tunnel that both routes are still
   exactly as noted; if one is missing, re-create it from the note (or have
   the admin do it) before going on.
5. **Verify both names reach the current server, while it is still in
   maintenance mode.** The request must show up in the old server's nginx
   log, for each name:

   **Phase B, not yet run.**

   ```bash
   # laptop
   curl -s -o /dev/null "https://blukios.store/build-commit.txt?rollback=$$"; curl -s -o /dev/null "https://seller.blukios.store/build-commit.txt?rollback=$$"; echo "rollback=$$"
   # current server: two lines, one per name
   docker logs --since 2m blue-nginx 2>&1 | grep "rollback=<the number printed above>"
   ```
6. **Only then open the current server**: start `queue` and `scheduler`,
   `php artisan up`, and the owner enables the Jenkins job (the commands at
   the top of this section). Then press Enter in the shell of step 2. The VM
   stays frozen and its timer disabled. Before the VM is ever used again it
   needs a new restore, a deploy, and then
   `sh deploy/oracle/compose.sh exec -T -u www-data api php artisan up`:
   `freeze.sh` left it in maintenance mode, which a deploy does not undo.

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

## Idempotency results in Redis

`POST /api/transaction` and `/api/transaction/checkout` require an
`X-Idempotency-Key`. The answer to a successful one is kept in Redis for 24
hours (`IdempotencyMiddleware`), so that a customer whose app retries gets
the first answer again instead of a second order. The databases move with
the backup; **Redis does not**. A retry that crosses the cutover would find
no stored answer on the other side and be processed as a new checkout.

Every stored answer belongs to a transaction created in the last 24 hours,
so the gate reads the database, which needs no access to Redis: step 5 of
`freeze.sh` counts them. (On the current server the Blukios Redis user may
not list keys at all, see `docs/c2-1b-shared-redis-cutover.md`.)

- **`freeze.sh` exit 0:** no checkout in the last 24 hours, nothing to
  carry. This is the normal case to plan for: the shop had one active
  product on 2026-12-03, and the window can be chosen.
- **`freeze.sh` exit 4:** it printed how many checkouts and when the last
  one was. Three ways on, the owner chooses, in this order of preference:
  1. **Wait.** Leave the source frozen until 24 hours after the time it
     printed, run `freeze.sh` again (every step can be repeated), go on at
     exit 0. Safe, and long.
  2. **Carry the results over**, with the time they have left. On the
     source this needs a Redis user that may list keys (the admin's, on the
     current server). Export after `freeze.sh`, import on the VM after
     `snapshot.sh restore` and before the application starts:

     **Phase A, run in rehearsal** (between the rehearsal stack's Redis
     before and after a restore; then the same checkout request, with the
     same key, was answered from the carried result:
     `X-Idempotency-Replayed: true`. Without the import it was processed
     again. Two keys of other services in the same database were not
     exported).

     ```bash
     # source: one RESTORE command per result, with its remaining life in ms.
     # -n 1: the cache store is Redis database 1 (REDIS_CACHE_DB), not 0.
     # blukios:* is REDIS_PREFIX: only Blukios' keys. On the shared instance
     # other services keep theirs in the same database.
     docker exec ${auth:-} shared-redis sh -c 'r="redis-cli ${REDIS_USER:+--user $REDIS_USER} -n 1"
       $r --scan --pattern "blukios:*idempotency:*" | while read -r key; do
         case "$key" in *[!A-Za-z0-9:._-]*) echo "UNEXPECTED KEY NAME, stop" >&2; exit 1 ;; esac
         ttl=$($r pttl "$key"); [ "$ttl" -gt 0 ] || continue
         printf "RESTORE %s %s %s REPLACE\n" "$key" "$ttl" "$($r --no-raw dump "$key")"
       done' > ~/idempotency.redis
     grep -c '^RESTORE ' ~/idempotency.redis      # the number of results; compare with what freeze.sh counted
     grep -vc '^RESTORE blukios:' ~/idempotency.redis    # 0: nothing but Blukios keys
     # copy the file to the VM like the backup, then, on the VM:
     docker exec -i shared-redis redis-cli -n 1 < ~/idempotency.redis | sort | uniq -c    # only "OK" lines
     ```

     On the VM the container knows its own password and the export runs as
     it stands. On the current server it runs as the admin's Redis user: run
     the line below first, in the same shell. The password is typed and
     travels in the environment, never in an argument (an argument shows in
     `ps` and in the shell history).

     **Phase A, run in rehearsal** (with a second Redis user created for it;
     the password came from a file there instead of the keyboard).

     ```bash
     read -rs REDISCLI_AUTH && export REDISCLI_AUTH && auth="-e REDISCLI_AUTH -e REDIS_USER=<admin user>"
     # ... the export above ...; then:  unset REDISCLI_AUTH auth
     ```

     The file holds customers' order answers: mode 600, and delete it on
     both sides afterwards. `RESTORE` fails (`Bad data format`) if the
     source's Redis is newer than the VM's 7.x; then this way is closed.
  3. **Accept the risk in writing** for exactly the checkouts `freeze.sh`
     counted: a customer whose app retries one of them within the rest of
     its 24 hours gets a second order. A decision of the owner each time,
     not a default.

The same applies in the other direction on a rollback (section 9).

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
- **API first-start marker.** `api-blue/storage/.initialized` is tracked, so
  the API entrypoint never runs its first-time setup on a fresh checkout.
  `deploy-pull.sh` covers the roles on this stack; removing the file from
  git would change the current server's next start and is its own change.
- **Secrets in container environments.** The datastore passwords are in the
  containers' environment (`docker inspect`), readable by root and the
  `docker` group, who can read `.env` anyway. They are on no command line.
