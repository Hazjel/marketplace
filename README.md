# Blukios Marketplace

Multi-vendor e-commerce platform for gadgets and electronics, focused on the
Indonesian market (Bahasa Indonesia UI, Rupiah, local payment and shipping).
Production: **[blukios.store](https://blukios.store)** (buyer) ·
**[seller.blukios.store](https://seller.blukios.store)** (seller + admin).

This repository is **source-available**. No open-source license is granted —
see [License](#license).

---

## Contents

- [Overview](#overview)
- [Features](#features)
- [Repository structure](#repository-structure)
- [Architecture](#architecture)
- [Tech stack](#tech-stack)
- [Local development](#local-development)
- [Environment variables](#environment-variables)
- [Testing](#testing)
- [CI/CD (Jenkins)](#cicd-jenkins)
- [Production deployment](#production-deployment)
- [API & Postman](#api--postman)
- [Monitoring](#monitoring)
- [Security](#security)
- [Mobile app](#mobile-app)
- [Project status & roadmap](#project-status--roadmap)
- [Contributing](#contributing)
- [License](#license)

---

## Overview

One monorepo: three backend services, plus one frontend codebase that builds
into two apps.

| Component | Role |
|---|---|
| `api-blue` | Laravel 12 REST API — auth, catalog, cart, checkout, escrow payments, chat, vouchers |
| `chat-service` | FastAPI assistant "Ri" — Ollama LLM + RAG (Chroma) over the product catalog |
| `recommendation-service` | FastAPI — content-based similarity + collaborative filtering (SVD) |
| `fe-blue` | Vue 3 SPA (frontend) — built twice: **buyer app** (`blukios.store`) and **seller app** (`seller.blukios.store`) from `VITE_APP_TARGET` |

Supporting containers: Laravel Reverb (WebSocket), a database queue worker, a
scheduler, nginx (HTTP ingress), Ollama; PostgreSQL, MongoDB and Redis live
in `/opt/shared-infra`, outside this compose project.

## Features

- Multi-vendor catalog with per-product MongoDB variants (price/stock per variant)
- Server-side cart with localStorage sync on login
- Checkout with Midtrans payment, Komerce shipping rates, voucher redemption
- Escrow: seller funds held as `pending_balance`, released on order completion
- Real-time buyer↔seller chat over Reverb private channels
- AI assistant "Ri" with catalog-grounded answers (RAG)
- Personalised recommendations (content-based + collaborative)
- Seller dashboard, wallet, withdrawals; platform admin backoffice
- Google OAuth, Firebase push notifications
- Full-text search on products and stores
- Leaflet/OpenStreetMap address & store location picker

## Repository structure

```
.
├── api-blue/                 Laravel 12 REST API (PHP 8.2+)
├── fe-blue/                  Vue 3 SPA (Vite 7, Tailwind v4, Pinia)
├── chat-service/             FastAPI "Ri" — Ollama + RAG (Chroma)
├── recommendation-service/   FastAPI — content-based + collaborative (SVD)
├── docker/nginx/             nginx site config (two server blocks)
├── monitoring/               Grafana dashboards, ops scrape job, local Prometheus config, k6 scripts
├── postman/                  Postman collection
├── docker-compose.yml        all services + infra + tools
└── Jenkinsfile               CI/CD pipeline
```

The mobile app lives in a **separate repository** — see [Mobile app](#mobile-app).

## Architecture

### Two-domain frontend (buyer vs seller)

`fe-blue` builds into two apps from one codebase, à la Shopee App vs Seller Centre:

- **`blukios.store`** — buyer app: public marketplace, cart, checkout, personal
  dashboard. Build with `VITE_APP_TARGET=buyer` (default).
- **`seller.blukios.store`** — seller app: store dashboard, product management,
  incoming orders, wallet, buyer chat, plus the platform admin backoffice
  (`/admin/*`). No personal-buyer features. Build with `VITE_APP_TARGET=seller`.

`src/router/index.js` composes routes from three modules — `auth` (shared),
`buyer`, `seller` — and each build renders only two of the three; undeclared
routes 404 and Vite code-splitting keeps unused chunks out of the bundle.

**Cross-domain SSO** — the two origins don't share cookies (auth is pure Sanctum
bearer token), so moving between apps uses a one-time token exchange:
`POST /api/auth/sso/initiate` (needs an active session) → `exchange_token`
(30s TTL, single-use) → full redirect to `{target}/sso/callback?xt=…` →
`POST /api/auth/sso/exchange` → fresh Sanctum token for the target domain.

### Request routing (nginx)

nginx is the primary HTTP application ingress — in a hardened deployment it is
the only port that should be published. (The default `docker-compose.yml` also
publishes Ollama and the Python services to the host, mongo-express on
loopback only, and
`docker-compose.local.yml` adds PostgreSQL, MongoDB and Redis — see
[Security](#security).) Both server blocks proxy
to the same Laravel API:

| Path | Upstream |
|---|---|
| `/` | SPA static files (buyer root or seller root) |
| `/api`, `/sanctum` | PHP-FPM (`api` container) |
| `/app` | Reverb WebSocket (`reverb:8080`) |
| `/ai` | `chat-service:8001` |
| `/recommend` | `recommendation-service:8002` |
| `/storage` | Laravel public storage |
| `/metrics` | Laravel Prometheus exporter |

### Backend patterns (`api-blue`)

- **Repository pattern** — business logic in `app/Repositories/*`, bound to
  interfaces in `RepositoryServiceProvider`; controllers get repositories by
  constructor injection.
- **Standardised responses** — `ResponseHelper::jsonResponse()`:
  `{ success, message, data, statusCode }`. Every model has an API Resource;
  paginated lists wrap in `PaginateResource` with a `meta` block.
- **Form Requests** — validation in `{Resource}{Action}Request` classes;
  messages in Bahasa Indonesia.
- **Idempotency** — `X-Idempotency-Key` header required on transaction creation;
  cached in Redis for 24h.
- Core domain entities predominantly use **UUID v4** primary keys; a few
  supporting tables (`jobs`, `addresses`, `store_followers`) use integer IDs.
  No soft deletes except `users`.
- **Money** — `App\ValueObjects\Money` fixed-point value object (whole rupiah,
  scale 0). Pilot column: `transaction_details.subtotal`. Full calculation
  migration is in progress — see [roadmap](#project-status--roadmap).

## Tech stack

| Layer | Stack |
|---|---|
| API | Laravel 12, PHP 8.2+, Sanctum, Spatie Permission, Reverb, Socialite |
| API data | PostgreSQL 17 (primary), MongoDB 8 (product variants via `mongodb/laravel-mongodb`), Redis (idempotency, cache) |
| Payments / logistics | Midtrans, Komerce (shipping tariffs & tracking) |
| Frontend | Vue 3.5 `<script setup>`, Vite 7, Vue Router 4, Pinia 3, Tailwind CSS v4, CVA, Radix Vue, Axios, Laravel Echo + Pusher JS, Lucide |
| Chat service | FastAPI, Python 3.11, Ollama (`qwen3:1.7b`), ChromaDB (RAG), slowapi, httpx |
| Recommendation service | FastAPI, NumPy/Pandas/scikit-learn, scikit-surprise (SVD), APScheduler |
| Real-time | Laravel Reverb (WebSocket broadcasting) |
| Maps | Leaflet + OpenStreetMap |
| Observability | Prometheus and Grafana (ops stack on the server), k6 |
| CI/CD | Jenkins (declarative pipeline) |
| Code style | Laravel Pint (PSR-12), PHPStan/Larastan level 5, ESLint 9 + Prettier, Ruff |

## Local development

### Prerequisites

- Docker Desktop (Compose v2)
- Node.js `^20.19 || >=22.12`, npm — for the Vue dev server on the host
- PHP 8.2+ and Composer — only if running artisan commands outside the container
- Python 3.11 — only if running the Python services outside Docker

### 1. Root `.env`

Compose requires `APP_KEY` and `INTERNAL_SERVICE_KEY` (`${VAR:?}` — it aborts
without them). Everything else has a local default.

```bash
cp .env.example .env
# set APP_KEY (php artisan key:generate --show, or generate any base64:… key)
# set INTERNAL_SERVICE_KEY to any long random string
```

### 2. Bring up the stack

```bash
docker network create shared-infra-net      # once per machine
docker compose -f docker-compose.yml -f docker-compose.local.yml up -d --build
docker compose exec -T ollama ollama pull qwen3:1.7b   # first run only
```

This starts nginx, the API (PHP-FPM), queue, scheduler, Reverb, both frontends,
chat-service, recommendation-service, Ollama, and — from the second compose
file — local Postgres, MongoDB and Redis.

`docker-compose.yml` alone assumes the datastores already exist outside the
project, on the external network `shared-infra-net`: that is how production
runs, against `/opt/shared-infra`. `docker-compose.local.yml` supplies stand-ins
with the same container names so nothing else has to change. It is deliberately
**not** called `docker-compose.override.yml`, since Compose would then load it
automatically — including on the Jenkins agent, where it would shadow the real
datastores.

> **Note:** mongo-express has no login (it is bound to 127.0.0.1), and the local
> datastores use whatever passwords you put in `.env`. Do **not** deploy this
> overlay. See [Security](#security).

### 3. Run migrations & seed

```bash
docker exec blue-api php artisan migrate --seed
```

`ProductionSeeder` creates roles/permissions only (no demo accounts). Use
`db:seed --class=...` for catalog fixtures in development.

### 4. Frontend dev server (hot reload)

```bash
cd fe-blue
npm install
npm run dev            # buyer app  → http://localhost:5173
npm run dev:seller     # seller app → http://localhost:5174
```

Production frontend is built into the image and served by nginx; the dev server
is host-only.

### Services & URLs (default compose)

| Service | URL / host port |
|---|---|
| Web + API (nginx) | `http://localhost` (`${NGINX_HOST_PORT:-80}`) |
| Vue dev server (buyer / seller) | `http://localhost:5173` / `:5174` |
| PostgreSQL | `localhost:${DB_HOST_PORT:-5432}` — `docker-compose.local.yml` only |
| MongoDB | `localhost:27018` — `docker-compose.local.yml` only |
| Redis | `localhost:6379` — `docker-compose.local.yml` only |
| Ollama | `http://localhost:11435` |
| mongo-express | `http://localhost:8081`, loopback only. On the server: `ssh -L 8081:127.0.0.1:8081 <user>@<host>` |
| Prometheus | `http://localhost:9090` (`docker-compose.local.yml`, profile `monitoring`) |
| Grafana | `http://localhost:3000` (`docker-compose.local.yml`, profile `monitoring`) |
| Jenkins | `http://localhost:8082` — profile `cd` |
| k6 load test | profile `loadtest` |

Profile-gated services: `--profile monitoring` (with `docker-compose.local.yml`),
`--profile loadtest run --rm k6`, `--profile cd up -d jenkins`.

### Common commands

```bash
docker exec blue-api php artisan migrate         # migrations
docker exec blue-api php artisan tinker          # REPL
docker exec blue-api php artisan geo:backfill    # backfill store/address coords
docker exec blue-api vendor/bin/pint             # PHP formatting
docker exec blue-api vendor/bin/phpstan analyse  # static analysis
cd fe-blue && npm run lint && npm run test       # frontend checks
```

## Environment variables

Each service has its own `.env.example`:

- `api-blue/.env.example` — Laravel: DB (PostgreSQL + MongoDB), Redis, Sanctum,
  Midtrans keys, Google OAuth, Reverb, Komerce/RajaOngkir keys,
  `INTERNAL_SERVICE_KEY` (shared secret for `/internal/*`), `FIREBASE_CREDENTIALS`.
- `chat-service/.env.example` — `OLLAMA_BASE_URL`, `OLLAMA_MODEL`,
  `LARAVEL_API_URL`, `CORS_ALLOWED_ORIGINS`, `RATE_LIMIT_PER_MINUTE`, `REDIS_URL`.
- `recommendation-service/.env.example` — `LARAVEL_API_URL`,
  `INTERNAL_SERVICE_KEY` (must match `api-blue`), CF/CBF tuning.

The Compose file supplies inter-container values (internal hostnames, and a
handful of variables from a root `.env` — see `.env.example`). Six variables
are enforced with no fallback, so Compose refuses to start without them:
`APP_KEY`, `INTERNAL_SERVICE_KEY`, `REDIS_USERNAME`, `REDIS_PASSWORD`,
`DB_USERNAME` and `DB_PASSWORD`, plus `DB_MONGO_USERNAME` / `DB_MONGO_PASSWORD`
for the services that talk to Mongo. The rest fall back to local-dev defaults.
The per-service `.env.example` files above are for running a service directly
on the host, not via Compose.

## Testing

| Suite | Command | Notes |
|---|---|---|
| Backend | `docker exec blue-api php artisan test` | PHPUnit; SQLite in-memory + a local MongoDB in CI |
| Backend lint | `vendor/bin/pint --test` | PSR-12 |
| Backend static | `vendor/bin/phpstan analyse` | Larastan level 5 + baseline |
| Frontend | `cd fe-blue && npm run test` | Vitest + Vue Test Utils |
| Frontend lint | `npm run lint` | ESLint 9 |
| Frontend build | `npm run build` | Vite production build |
| Python services | `pytest` in each service dir | + `ruff check` |
| Load test | `docker compose --profile loadtest run --rm k6` | health + chat scenarios |

## CI/CD (Jenkins)

`Jenkinsfile` — a single declarative pipeline, **`pollSCM` every 5 minutes**
(no GitHub webhook — Jenkins is not publicly reachable), `disableConcurrentBuilds`.
It tracks `main`; it does **not** run per-PR checks. On this shared host Jenkins only
deploys: the tests and the production images come from GitHub Actions. Stages:

1. **Detect Changes** — path filter; each service's stage runs only if its files changed
2. **GitHub CI** — waits for the GitHub Actions run of the commit (`ci/github-ci-status.sh`,
   up to 60 min). Passed: the local test stages are skipped and Deploy runs. Failed, or still
   no result after 60 min: the build stops without deploying and without local tests. A run
   that completed as cancelled or skipped stops it the same way at once, without the wait. The
   optional Jenkins credential `github-ci-status-token` (secret text, read-only token) avoids
   the anonymous 60 requests/h API limit this IP shares with other tenants
3. **Local test stages** — only when the build parameter `RUN_LOCAL_TESTS` is ticked (manual
   escape hatch, 2–6 h on this host; stage 2 is then skipped and Deploy builds every image here):
   - **Backend: Install** — `composer install`, `composer audit`
   - **Backend: Lint & Test** — Pint, PHPStan, `artisan test` (SQLite + ephemeral MongoDB)
   - **Frontend: Install & Test** — `npm ci`, ESLint, Vitest, buyer and seller production builds, `npm audit --omit=dev --audit-level=high`
   - **Chat Service: Lint, Audit & Test** — Ruff, pip-audit, pytest, deployment shell regression tests
   - **Recommendation Service: Lint, Audit & Test** — Ruff, pip-audit, pytest
   - **Security: Secret Scan** — gitleaks `v8.30.1` (pinned) with `.gitleaks.toml`; **blocking**,
     any finding stops the build before Deploy. Third-party `vendor/` and `node_modules/` are allowlisted
4. **Deploy** — on `main` only: fetch the tested commit, `artisan migrate --force`,
   pull the changed images built by GitHub Actions (`ghcr.io/hazjel/marketplace-*:<sha>`;
   a failed pull builds that image here), recreate the app containers, verify the deployed SHA, health-check
   `https://blukios.store/api/health`. Buyer and seller images rebuild together when frontend
   content changes or either image is missing. Both public sites must serve the same baked
   `build-commit.txt`; after a frontend rebuild it must match the tested commit. Backend-only
   deployments may reuse a matching older frontend pair. Failed checks leave `deployed-ok` unchanged.

GitHub Actions (`.github/workflows/ci.yml`) runs the same tests on every PR and push to
`main`. It also builds the five production images for `linux/amd64` and `linux/arm64` (the
arm64 legs natively on `ubuntu-24.04-arm`): a PR only builds them, a push to `main` pushes
`ghcr.io/hazjel/marketplace-*:<sha>-<arch>`, and the job `Image manifests` joins them into
a multi-arch index under `:<sha>-staging`. Only when that index lists exactly the two pushed
images is it given the names `:<sha>` and `:main` (an image with a failed leg or a wrong
index gets neither; Jenkins then builds it on the server, the Oracle VM does not deploy that
commit). A failed image leg makes a PR's run red. The frontend images take
their compose build args from repository **variables** (Settings → Secrets and variables →
Actions → Variables): `MIDTRANS_CLIENT_KEY`, `REVERB_APP_KEY`, `BUYER_APP_URL`,
`SELLER_APP_URL`. They are public values baked into the browser bundle, never secrets; a
missing one fails that image leg, and Deploy then builds the image here from the server's `.env`.
Jenkins does not run per-PR, so **a PR's gate is the GitHub checks and the local checks**
(Pint / PHPStan / tests / build) plus review; Jenkins then deploys the merge commit.

The repo ships an optional Jenkins container (`--profile cd`) for running this
pipeline; how the production Jenkins controller is actually hosted is an
operational detail not defined here.

**Pull-based deploy (Oracle VM, no Jenkins).** `scripts/deploy-pull.sh`, started every
5 minutes by `deploy/oracle/blukios-deploy.timer`, replaces stages 2 and 4 on the new VM.
When `origin/main` is not the commit in `/var/lib/blukios-deploy/deployed-ok` and its GitHub
Actions run is green (`ci/github-ci-status.sh`, one request per run), it pulls that commit's
images and runs `artisan migrate --force` from the new API image (its own code and vendor,
nothing mounted). Only after that does it check the commit out, recreate the app containers
and record the commit, once `/api/health` reports it and both frontends serve its
`build-commit.txt` within 180 seconds. A red, running or unknown CI run deploys nothing; a
missing image or a failed migration leaves checkout, version and containers as they were;
one run at a time (`flock`); `--force` redeploys the recorded commit, CI still required
(exit 1 if nothing was done). A database without any role gets roles and permissions
(`ProductionSeeder`) before the application starts.
GitHub stores no secret for the VM, and the deploy state lives where only root can write.
Regression tests: `ci/tests/test_deploy_pull.py`.

## Production deployment

Two paths exist during the move to an Oracle Cloud Always Free VM
([`docs/oracle-migration.md`](docs/oracle-migration.md)):

| | Current server (production until cutover) | Oracle VM (arm64, after cutover) |
|---|---|---|
| Compose | `docker-compose.yml:docker-compose.prod.yml` | `sh deploy/oracle/compose.sh …` (adds `docker-compose.oracle.yml`) |
| Datastores | shared, outside the project (`/opt/shared-infra`) | in the project: `shared-postgres`, `shared-mongo`, `shared-redis` |
| Deploy | Jenkins `Deploy` stage | `scripts/deploy-pull.sh` on a systemd timer |
| Images | `ghcr.io/hazjel/marketplace-*:<sha>` (amd64) | same tags (arm64) |

`docker-compose.oracle.yml` must never be used on the current server: it reuses the
container names of that host's shared datastores. It does not load in a bare
`docker compose` command, and its wrapper `deploy/oracle/compose.sh` refuses to run where
the network `shared-infra-net` exists. Until cutover, Jenkins on the project's
own server is the only path that serves users; `blukios.store` is served
from there through a Cloudflare Tunnel. The old Netlify project from the "bluecommerce"
days (`bluecommerce.netlify.app`) was deleted on 2026-10-03; it still built every push
to this repo and used up the Netlify credits. Any other service connected to this repo
(hosting, preview builds) belongs in this section.

Deploy on the current server is in-place, driven by the `Deploy` stage on `main`:

- `docker compose -p marketplace build/up -d api queue reverb scheduler frontend
  chat-service recommendation-service` + `--force-recreate nginx`, with
  `COMPOSE_FILE=docker-compose.yml:docker-compose.prod.yml` (set the same variable for
  manual compose commands on the server, or the ops-scrape port bindings are dropped).
- Only the application containers are rebuilt per deploy; PostgreSQL / MongoDB / Redis /
  Ollama are long-lived (started once, outside the deploy).
- A failed migration aborts the deploy before any container is touched. On migration
  failure the script skips container recreation. The live checkout and API version marker
  have already changed. (The Oracle VM's `deploy-pull.sh` migrates before it changes either.)
- Every merge to `main` deploys — including docs-only changes (the app
  containers are still rebuilt).
- Post-deploy: the deployed working-tree SHA is checked against the tested commit,
  then the API must return `200` from `/api/health` within 3 minutes or the stage
  fails.

On the Oracle VM the whole stack is one Compose project with a memory limit per service
(8,448 MiB of the VM's 12 GB, 8,576 MiB while a deploy migrates) and no published port
except nginx on `127.0.0.1`. The cutover's data steps are scripts that stop rather than go
on unverified: `deploy/oracle/freeze.sh` (maintenance, drain the queue, stop the workers),
`deploy/oracle/snapshot.sh take | check | restore` (a backup bound to its facts, checked,
restored under the deploy lock and compared). Every
compose command there goes through `sh deploy/oracle/compose.sh`. Run artisan commands as
`sh deploy/oracle/compose.sh exec -u www-data api php artisan …`: a log file created by
root blocks logging for the other containers until the next day.

### Backups

Weekly, Sunday 02:20 (server cron). `scripts/backup-db.sh` dumps Blukios' own Postgres
(`blukios`, custom format) and Mongo (`blukios_mongo`, gzipped archive) databases and
**restores the Postgres dump into a throwaway container** (same image, no network,
removed afterwards; `shared-postgres` is not touched) before it counts. It also archives
the uploaded files (`api-blue/storage/app/public` → `storage.tar.gz`, listed back before
it counts) and writes `SHA256SUMS` over all of it, then checks the staged files against it
once more before they replace the previous backup. Only one backup
is kept, `~/backups/blukios/latest/`: a verified run replaces it, a failed run leaves it,
and two runs never overlap (`flock`). Exit status 3 means the backup is in place but
`ops:backup-done` could not be recorded.
The backup does **not** contain `.env`: keep a copy of `APP_KEY` yourself, without it the
encrypted columns in the dump cannot be read. The same script runs unchanged on the Oracle
VM (same container names).
Then `php artisan ops:backup-done`; `ops:check` emails `OPS_ALERT_EMAIL` once a day
while no backup has succeeded for 170 hours (`OPS_BACKUP_STALE_HOURS`), including when
the cron was never installed.

The owner's laptop keeps the off-server copy: Task Scheduler task "Blukios backup pull"
runs `scripts/pull-backup.ps1` on Mondays 10:00 (or at the next start-up if the laptop
was off), copying `latest/` to `%USERPROFILE%\backups\blukios` (log:
`%USERPROFILE%\backups\blukios-pull.log`). It needs the laptop's SSH key for the
server and Tailscale up. The server is the current one unless `-Remote user@host` (or the
environment variable `BLUKIOS_BACKUP_REMOTE`) names another, as it will after the move.
The laptop's copy is replaced only when every file the server lists in `SHA256SUMS` arrived
and matches; a backup from before that file existed is taken only while the laptop's copy
holds neither uploads nor `SHA256SUMS`, and uploads without `SHA256SUMS` are never taken.
One pull runs at a time. The log says which case it was, and why a copy was refused.

Install on the server once, as the deploy user:

```bash
mkdir -p ~/backups/blukios && chmod 700 ~/backups ~/backups/blukios
cd ~/testingDeploy/marketplace && sh scripts/backup-db.sh   # first run by hand
( crontab -l; echo '20 2 * * 0 cd ~/testingDeploy/marketplace && sh scripts/backup-db.sh >> ~/backups/blukios/backup.log 2>&1' ) | crontab -
```

`scripts/` changes do not trigger a deploy (only app changes do): after changing a
script, `git pull --ff-only` in the production checkout.

Restore (into a scratch database first, never straight over production). The schema
uses the `cube` and `earthdistance` extensions, so restore as a role that can create
them:

```bash
docker exec -i shared-postgres pg_restore -U postgres -d <scratch_db> --no-owner --no-privileges < ~/backups/blukios/latest/postgres.dump
docker exec -i shared-mongo mongorestore -u <user> -p --authenticationDatabase admin   --archive --gzip --nsFrom 'blukios_mongo.*' --nsTo '<scratch_db>.*' < ~/backups/blukios/latest/mongo.archive.gz
```

## API & Postman

- REST, `Authorization: Bearer {sanctum_token}`.
- Standard envelope: `{ success, message, data, statusCode }`.
- Pagination: `?row_per_page=10&page=1`. Search: `?search=keyword` (FULLTEXT).
- Product filters: `min_price`, `max_price`, `min_rating`, `condition`,
  `product_category_id`, `store_id`, `sort_by`, `sort_direction`.
- Rate limits: register/login `6/min`, transactions `10/min`, password reset `5/min`.
- Collection: `postman/collections/Blue Marketplace API (Complete).json`.

## Monitoring

On the server, Prometheus and Grafana belong to the ops stack (`/opt/ops-monitoring`),
not to this Compose project. Blukios only exposes metrics (Laravel `/metrics`, chat
service, recommendation service); ops scrapes them and shows the dashboards in
`monitoring/grafana/dashboards/`. Grafana is at `https://ops.fthstack.my.id`;
Prometheus has no public hostname (SSH tunnel to `127.0.0.1:10014`). Setup, access and
rollback: [`docs/monitoring-on-ops.md`](docs/monitoring-on-ops.md).

`/metrics` and `/ai/metrics` answer 404 to public traffic (nginx checks for the
`CF-Connecting-IP` header Cloudflare adds); scrapers on the host are not affected.

For local development, `docker-compose.local.yml` brings back a Prometheus and Grafana
(`--profile monitoring`). Its Grafana ships `admin` / `admin`, which is only fit for a laptop.

## Security

- `X-Idempotency-Key` enforced on transaction creation.
- Checkout is server-authoritative: buyer id, store id, shipping cost and voucher
  discount are all re-derived/re-validated server-side; client values are ignored.
- Escrow ledger has DB-level uniqueness so a webhook replay can't double-credit.
- gitleaks runs in the Jenkins pipeline on `main` and blocks the deploy on any finding;
  secrets live only in `.env` (gitignored) and `FIREBASE_CREDENTIALS` JSON
  (gitignored).
- Midtrans keys in `.env` are sandbox by default (`MIDTRANS_IS_PRODUCTION=false`).

**Deployment hardening is not automatic — and not yet done.** The committed
`docker-compose.yml` is a local-development configuration:

- PostgreSQL, MongoDB and Redis are no longer part of this compose project;
  they live in `/opt/shared-infra`, all three authenticated, and the
  credentials come from the root `.env` with no defaults
- `docker-compose.local.yml` recreates them for local development only, with
  their ports published to the host — never deploy that overlay
- mongo-express (`BASICAUTH=false`): always on, not behind a profile, published
  on 127.0.0.1 only because it holds the shared-mongo credentials
- Grafana in `docker-compose.local.yml`: `admin` / `admin` (local overlay only)

Only k6 (`loadtest`) and Jenkins (`cd`) are profile-gated in the main Compose file. A deployment must add mandatory credentials, drop the published
infra ports, put the admin tools behind a profile + auth, and rely on a host
firewall. That hardening is a tracked task, not part of this documentation
change.

To report a vulnerability, see [`SECURITY.md`](SECURITY.md) — do not open a public
issue.

## Mobile app

The Flutter mobile app is maintained in a **separate repository**
(`Hazjel/marketplace-mobile`). It is not part of this repo (`flutter-app/` is
gitignored). It consumes the same `api-blue` REST API.

## Project status & roadmap

Actively developed. Production is live and CI-gated. First tagged release:
`v0.1.0`.

- **Done** — two-domain buyer/seller split, escrow payments, server-authoritative
  checkout, variant-aware pricing/stock, cross-DB (PostgreSQL↔MongoDB) compensation,
  RAG chat, collaborative recommendations, Jenkins pipeline, dependency-CVE fixes.
- **Done — money refactor (Sprint B3)** — `App\ValueObjects\Money` fixed-point
  primitive (`B3.1`) and the full calculation migration (`B3.2`): tax, voucher
  discount and admin fee on `Money` with basis-point rates, whole-rupiah price
  validation, FE total parity. All six gaps in `api-blue/docs/money-contract.md`
  §6 closed. The C1-contracted transactional money fields (product price,
  transaction tax/shipping/grand-total/discount, voucher amounts) emit
  whole rupiah as integers, parsed with a checked boundary that fails
  loudly on a fractional legacy value instead of truncating it — see
  `api-blue/docs/money-json-contract.md` for the exact field list and its
  documented exceptions (a percentage voucher rate, the escrow ledger,
  and the un-normalized dashboard/pagination sums).
- **Next — Sprint C (production maturity)**:

  | | |
  |---|---|
  | **C1** | **done** — API contract: whole-rupiah money as JSON integers (`api-blue/docs/money-json-contract.md`), parsed strictly by the mobile app, `/api/health` reports the deployed commit |
  | **C2** | **done** — production infra hardening: `docker-compose.prod.yml`, required DB/Redis/Mongo/Reverb secrets, no `0.0.0.0` ports, blocking gitleaks |
  | **C3** | **done** — payment/order end-to-end verification in sandbox (card, BCA VA, QRIS: Snap → webhook → escrow → release), new money model (no buyer tax, Rp1.000 service fee), seller rejection with refunds |
  | **C4** | **done** — mobile buyer + seller parity: checkout totals and refunds (v1.2.0), all-stores list and the info pages; platform-admin pages stay web-only |
  | **C5** | **done** — observability: email alerts from the app (`ops:check`: queue, failed jobs, Midtrans webhooks, refunds, API 5xx, web/mobile crashes), business-path metrics, JSON logs with a per-request id; see `docs/monitoring-on-ops.md` |
  | **C6** | **done** — real client IP from `CF-Connecting-IP` (per-visitor rate limits and login lockouts), `@unhead/vue` v2, Dependabot alerts on both repos plus the CI audits, password reset/change revokes old tokens, debug routes removed |
  | **C7** | **done** — mobile release engineering: signed APK releases on GitHub (v1.2.x, new signing key); Jenkins job `blukios-mobile-pipeline` runs analyze + test on every push |
  | **C8** | **done** — AI quality measured: the chatbot's RAG index held 70 products for a 6-product catalogue (now pruned each refresh), question routing 9/15 → 16/16 and price parsing on a labeled set (`chat-service/tests/test_intent_eval.py`); collaborative filtering has never had enough data to train (15 interactions, needs 50), so every "for you" request is trending — revisit when real traffic exists |
  | **C9** | `decimal` → `bigint` money-column migration (backfill + rollback + gates) |
  | **C10** | v1 production maturity — weekly DB backups, restore-tested on every run, copied to the owner's laptop, with a staleness alert; load test and SLOs when traffic asks for them |

- **Deferred** — the `decimal(26,2)` money columns stay as-is until **C9**; the
  calculation layer already runs on `Money` regardless of storage type.

## Contributing

See [`CONTRIBUTING.md`](CONTRIBUTING.md). In short: branch off `main`, keep
changes scoped, run Pint / PHPStan / tests locally, open a PR for review, then
merge. Jenkins validates and deploys the merge commit on `main`.

## License

**No license.** This repository is public and source-available, but no rights to
use, copy, modify, or distribute the code are granted. All rights reserved by the
authors. If you need a license, open an issue to ask.
