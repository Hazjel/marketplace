import os
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path


REPO_ROOT = Path(__file__).resolve().parents[2]
OLD = "a" * 40
NEW = "b" * 40
IMAGES = ["api", "chat-service", "recommendation-service", "frontend", "frontend-seller"]
MIGRATE = "docker compose --profile deploy run --rm --no-deps -T migrate"
ROLES = "docker compose --profile deploy run --rm --no-deps -T --entrypoint php migrate -r "
SEED = "docker compose --profile deploy run --rm --no-deps -T --entrypoint php migrate artisan db:seed --class=Database"

# One executable stands in for git, docker, curl, sleep and date (by the name it
# is called as). Every call is appended to $STUB/calls; answers come from files
# in $STUB, so each test only writes the ones it wants to differ from "all
# good". The clock is fake: only `sleep N` and a slow curl move it ($STUB/slow
# holds the seconds a request takes before it fails, capped by its --max-time).
STUB = r"""#!/bin/sh
me=$(basename "$0")
val() { cat "$STUB/$1" 2> /dev/null || echo "$2"; }
tick() { echo $(( $(val clock 1000) + $1 )) > "$STUB/clock"; }
slow() {
    [ -e "$STUB/slow" ] || return 0
    prev=""
    for arg in "$@"; do [ "$prev" != --max-time ] || limit=$arg; prev=$arg; done
    took=$(cat "$STUB/slow")
    [ "$took" -le "$limit" ] || took=$limit
    tick "$took"
    exit 28
}
case "$me $*" in
    "date +%s") val clock 1000; exit 0 ;;
    "date "*) PATH=${PATH#*:} exec date "$@" ;;   # the stub directory is the first entry
esac
echo "$me $*" >> "$STUB/calls"
case "$me $*" in
    "sleep "*) tick "$1" ;;
    "git fetch "*) [ ! -e "$STUB/background_gc" ] || /bin/sleep 3 > /dev/null 2>&1 & ;;
    "git rev-parse origin/main") val main_sha ;;
    "git diff "*) exit "$(val composer_diff_rc 0)" ;;
    "docker network ls "*) val shared_network ""; exit "$(val network_ls_rc 0)" ;;
    "docker pull "*) exit "$(val pull_rc 0)" ;;
    "docker compose "*)
        echo "env COMPOSE_FILE=${COMPOSE_FILE:-} BLUKIOS_STANDALONE_VM=${BLUKIOS_STANDALONE_VM:-} MIGRATE_IMAGE=${MIGRATE_IMAGE:-} APP_VERSION=${APP_VERSION:-}" >> "$STUB/calls"
        case "$*" in
            *" run "*" migrate") exit "$(val migrate_rc 0)" ;;
            *" migrate -r "*) exit "$(val has_roles_rc 0)" ;;      # 0: the roles table has rows, 3: it is empty
            *" migrate artisan db:seed "*) exit "$(val seed_rc 0)" ;;
            "compose up -d --no-build api "*) exit "$(val up_rc 0)" ;;
        esac ;;
    "docker volume ls "*) val vendor_volume marketplace_api_vendor ;;
    "docker volume rm "*) [ -n "$(val vendor_volume present)" ] || { echo "Error: no such volume" >&2; exit 1; } ;;
    "curl "*api.github.com*) val github_body; exit "$(val github_rc 0)" ;;
    "curl "*/api/health) slow "$@"; printf '{"status":"ok","version":"%s","services":{"database":"connected"}}' "$(val health_version)" ;;
    "curl "*seller.blukios.store*) slow "$@"; val seller_version ;;
    "curl "*/build-commit.txt) slow "$@"; val buyer_version ;;
esac
exit 0
"""


def github_run(status, conclusion):
    return f'{{"workflow_runs": [{{"status": "{status}", "conclusion": "{conclusion}", "html_url": "https://example.test/1"}}]}}\n'


@unittest.skipUnless(shutil.which("flock"), "needs flock (util-linux); runs in the CI image")
class DeployPullTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory(prefix="deploy-pull-")
        self.addCleanup(tmp.cleanup)
        self.stub = Path(tmp.name) / "stub"
        self.repo = Path(tmp.name) / "repo"
        self.state = Path(tmp.name) / "state"       # stands in for /var/lib/blukios-deploy
        self.app_storage = self.repo / "api-blue" / "storage" / "app"
        for d in (self.stub, self.state, self.repo / ".git", self.app_storage):
            d.mkdir(parents=True)
        # The real scripts, unmodified, in a checkout-shaped directory.
        for rel in ("scripts/deploy-pull.sh", "deploy/oracle/compose.sh", "ci/github-ci-status.sh"):
            text = (REPO_ROOT / rel).read_text(encoding="utf-8")
            (self.repo / rel).parent.mkdir(parents=True, exist_ok=True)
            (self.repo / rel).write_text(text, encoding="utf-8", newline="\n")
        for name in ("git", "docker", "curl", "sleep", "date"):
            path = self.stub / name
            path.write_text(STUB, encoding="utf-8", newline="\n")
            path.chmod(0o755)
        for name in ("deployed-ok", "deployed-commit"):
            (self.state / name).write_text(OLD + "\n", encoding="utf-8")
        # Default scenario: main moved to NEW, CI green, everything serves NEW.
        self.answer(main_sha=NEW, github_body=github_run("completed", "success"))
        self.answer(health_version=NEW, buyer_version=NEW, seller_version=NEW)

    def answer(self, **files):
        for name, value in files.items():
            (self.stub / name).write_text(str(value), encoding="utf-8", newline="\n")

    def run_script(self, rel, *args):
        env = dict(
            os.environ, STUB=str(self.stub), STATE_DIRECTORY=str(self.state),
            PATH=f"{self.stub}{os.pathsep}{os.environ['PATH']}",
        )
        result = subprocess.run(["sh", str(self.repo / rel), *args], env=env, capture_output=True, text=True, timeout=60)
        calls = self.stub / "calls"
        self.calls = calls.read_text(encoding="utf-8").splitlines() if calls.exists() else []
        calls.unlink(missing_ok=True)
        self.output = result.stdout + result.stderr
        return result.returncode

    def deploy(self, *args):
        return self.run_script("scripts/deploy-pull.sh", *args)

    def state_file(self, name):
        return (self.state / name).read_text(encoding="utf-8").strip()

    def clock(self):
        path = self.stub / "clock"
        return int(path.read_text(encoding="utf-8")) if path.exists() else 1000

    def index(self, prefix):
        hits = [i for i, call in enumerate(self.calls) if call.startswith(prefix)]
        self.assertTrue(hits, f"no call starting with {prefix!r} in:\n" + "\n".join(self.calls))
        return hits[0]

    def assertInOrder(self, *prefixes):
        order = [self.index(prefix) for prefix in prefixes]
        self.assertEqual(order, sorted(order), "\n".join(self.calls))

    def assertNoCall(self, *prefixes):
        hits = [call for call in self.calls if call.startswith(prefixes)]
        self.assertEqual(hits, [], self.output)

    def assertNothingDeployed(self):
        self.assertNoCall("docker pull", "git reset", "docker tag", "docker compose up", "docker compose rm", MIGRATE)
        self.assertEqual(self.state_file("deployed-ok"), OLD)
        self.assertEqual(self.state_file("deployed-commit"), OLD)

    def test_green_run_deploys_and_records_the_commit(self):
        self.assertEqual(self.deploy(), 0, self.output)
        self.assertEqual(self.state_file("deployed-ok"), NEW)
        self.assertEqual(self.state_file("deployed-commit"), NEW)
        pulled = [c.split(" ")[-1] for c in self.calls if c.startswith("docker pull")]
        self.assertEqual(pulled, [f"ghcr.io/hazjel/marketplace-{image}:{NEW}" for image in IMAGES])
        # Images, then the migration with the new image, then the code, then the containers.
        self.assertInOrder(
            "docker pull", MIGRATE, "docker tag", f"git reset --quiet --hard {NEW}",
            "docker compose up -d --no-build api queue reverb scheduler frontend",
            "docker compose up -d --no-build --force-recreate nginx",
        )
        self.assertEqual(
            self.calls[self.index(MIGRATE) + 1],
            "env COMPOSE_FILE=docker-compose.yml:docker-compose.oracle.yml BLUKIOS_STANDALONE_VM=1 "
            f"MIGRATE_IMAGE=ghcr.io/hazjel/marketplace-api:{NEW} APP_VERSION={OLD}",
        )
        # The API container is created for the new commit, which /api/health then reports.
        self.assertTrue(self.calls[self.index("docker compose up -d --no-build api") + 1].endswith(f"APP_VERSION={NEW}"))
        # No migration inside a running container, no look at what is running first.
        self.assertNoCall("docker compose exec", "docker compose ps", "docker volume rm", "docker compose rm")
        # The database has roles (the stub's default): asked once, nothing seeded.
        self.assertInOrder(MIGRATE, ROLES, "docker tag")
        self.assertNoCall(SEED)
        self.assertFalse([c for c in self.calls if "shared-postgres" in c or "shared-mongo" in c or "shared-redis" in c])

    def test_root_writes_nothing_where_the_application_can_write(self):
        self.assertEqual(self.deploy(), 0, self.output)
        self.assertEqual(list(self.app_storage.rglob("*")), [])
        self.assertEqual(sorted(p.name for p in self.state.iterdir()), ["deployed-commit", "deployed-ok", "lock"])

    def test_red_run_deploys_nothing(self):
        self.answer(github_body=github_run("completed", "failure"))
        self.assertEqual(self.deploy(), 0, self.output)
        self.assertNothingDeployed()

    def test_unknown_run_deploys_nothing(self):
        for name, files in {
            "api error": {"github_rc": 22, "github_body": "curl: (22) The requested URL returned error: 403\n"},
            "still running": {"github_body": github_run("in_progress", "null")},
            "cancelled": {"github_body": github_run("completed", "cancelled")},
            "no run": {"github_body": '{"total_count": 0, "workflow_runs": []}\n'},
        }.items():
            with self.subTest(name):
                self.answer(**{"github_rc": 0, **files})
                self.assertEqual(self.deploy(), 0, self.output)
                self.assertNothingDeployed()

    def test_already_deployed_commit_asks_nobody(self):
        self.answer(main_sha=OLD)
        self.assertEqual(self.deploy(), 0, self.output)
        self.assertNoCall("curl")
        self.assertNothingDeployed()

    def test_force_brings_the_recorded_commit_up_again_but_only_if_ci_is_green(self):
        # After `compose down` (cutover) main is still the recorded commit.
        self.answer(main_sha=OLD, health_version=OLD, buyer_version=OLD, seller_version=OLD)
        self.assertEqual(self.deploy("--force"), 0, self.output)
        self.assertInOrder("curl", "docker pull", MIGRATE, "docker compose up -d --no-build api", "docker compose up -d --no-build --force-recreate nginx")
        self.assertEqual(self.state_file("deployed-ok"), OLD)
        # Not green: nothing is deployed, and the operator who typed --force is told so.
        for name, body in {"red": github_run("completed", "failure"), "still running": github_run("in_progress", "null")}.items():
            with self.subTest(name):
                self.answer(github_body=body)
                self.assertEqual(self.deploy("--force"), 1, self.output)
                self.assertIn("Not deploying", self.output)
                self.assertNothingDeployed()

    def test_missing_image_stops_before_anything_changes(self):
        self.answer(pull_rc=1)
        self.assertNotEqual(self.deploy(), 0)
        self.index("docker pull")
        self.calls = [c for c in self.calls if not c.startswith("docker pull")]
        self.assertNothingDeployed()

    def test_failed_migration_leaves_code_marker_and_containers_as_they_were(self):
        self.answer(migrate_rc=1)
        self.assertNotEqual(self.deploy(), 0)
        self.index(MIGRATE)
        self.assertNoCall("git reset", "docker tag", "docker compose up", "docker compose rm", "docker volume rm")
        self.assertEqual(self.state_file("deployed-commit"), OLD)   # what /api/health keeps reporting
        self.assertEqual(self.state_file("deployed-ok"), OLD)

    def test_database_without_roles_gets_roles_and_permissions_before_anything_changes(self):
        self.answer(has_roles_rc=3)
        self.assertEqual(self.deploy(), 0, self.output)
        self.assertInOrder(MIGRATE, ROLES, SEED, "docker tag", f"git reset --quiet --hard {NEW}")
        seed = self.calls[self.index(SEED)]
        self.assertTrue(seed.endswith(r"Seeders\ProductionSeeder --force --no-interaction"), seed)
        self.assertTrue(self.calls[self.index(SEED) + 1].endswith(f"MIGRATE_IMAGE=ghcr.io/hazjel/marketplace-api:{NEW} APP_VERSION={OLD}"))

    def test_unreadable_roles_or_failed_seed_stops_before_anything_changes(self):
        for name, files in {"the roles table cannot be read": {"has_roles_rc": 1}, "seeding fails": {"has_roles_rc": 3, "seed_rc": 1}}.items():
            with self.subTest(name):
                self.answer(**{"seed_rc": 0, **files})
                self.assertNotEqual(self.deploy(), 0)
                self.assertNoCall("git reset", "docker tag", "docker compose up")
                self.assertEqual(self.state_file("deployed-commit"), OLD)
                self.assertEqual(self.state_file("deployed-ok"), OLD)

    def test_second_run_exits_on_the_lock(self):
        # One process (sh execs sleep) that holds the lock until it is killed.
        holder = subprocess.Popen(
            ["sh", "-c", 'exec 9> "$0"; flock 9; echo held; exec sleep 30', str(self.state / "lock")],
            stdout=subprocess.PIPE, text=True,
        )
        self.addCleanup(holder.communicate)
        self.addCleanup(holder.kill)
        self.assertEqual(holder.stdout.readline().strip(), "held")
        self.assertEqual(self.deploy(), 0, self.output)      # the timer: nothing to report, it runs again
        self.assertIn("another deploy is running", self.output)
        self.assertEqual(self.calls, [])
        self.assertEqual(self.state_file("deployed-ok"), OLD)
        self.assertEqual(self.deploy("--force"), 1, self.output)   # typed by hand: told that nothing was done
        self.assertIn("another deploy is running", self.output)
        self.assertEqual(self.calls, [])

    def test_git_background_maintenance_does_not_keep_the_lock(self):
        # `git fetch` leaves a detached child behind; it must not inherit the lock.
        self.answer(background_gc="")
        self.assertEqual(self.deploy(), 0, self.output)
        self.assertEqual(self.deploy(), 0, self.output)
        self.assertNotIn("another deploy is running", self.output)
        self.index("git fetch")

    def test_unhealthy_deploy_fails_and_keeps_the_recorded_commit(self):
        for name in ("health_version", "buyer_version", "seller_version"):
            with self.subTest(name):
                self.answer(health_version=NEW, buyer_version=NEW, seller_version=NEW)
                self.answer(**{name: OLD})
                self.assertNotEqual(self.deploy(), 0)
                self.assertIn("is not serving after 3 minutes", self.output)
                self.assertEqual(self.state_file("deployed-ok"), OLD)

    def test_health_wait_ends_after_180_seconds_however_slow_the_requests_are(self):
        cases = {
            "every request hangs until its timeout": {"slow": 99},
            "every request fails after 3 s": {"slow": 3},      # 180 is not a multiple of 3 + 5: the last sleep must be cut short
            "requests answer at once": {"health_version": OLD},
        }
        for name, files in cases.items():
            with self.subTest(name):
                (self.stub / "slow").unlink(missing_ok=True)
                self.answer(**{"clock": 1000, "health_version": NEW, **files})
                self.assertNotEqual(self.deploy(), 0)
                self.assertIn("is not serving after 3 minutes", self.output)
                self.assertEqual(self.clock() - 1000, 180, self.output)
                timeouts = [int(c.split("--max-time ")[1].split()[0]) for c in self.calls if c.startswith("curl -fs")]
                sleeps = [int(c.split()[1]) for c in self.calls if c.startswith("sleep")]
                self.assertTrue(timeouts and max(timeouts) <= 5 and min(timeouts) >= 1, timeouts)
                self.assertTrue(sleeps and max(sleeps) <= 5 and min(sleeps) >= 1, sleeps)

    def test_refuses_to_run_on_the_old_shared_host(self):
        self.answer(shared_network="0123abcd")
        self.assertNotEqual(self.deploy(), 0)
        self.assertIn("shared-infra-net", self.output)
        self.assertNoCall("git", "curl", "docker compose")
        self.assertNothingDeployed()

    def test_compose_wrapper_guards_every_command(self):
        wrapper = "deploy/oracle/compose.sh"
        self.assertEqual(self.run_script(wrapper, "up", "-d", "shared-postgres"), 0, self.output)
        self.assertEqual(self.calls[-2:], [
            "docker compose up -d shared-postgres",
            f"env COMPOSE_FILE=docker-compose.yml:docker-compose.oracle.yml BLUKIOS_STANDALONE_VM=1 MIGRATE_IMAGE= APP_VERSION={OLD}",
        ])
        for name, files in {
            "shared host": {"shared_network": "0123abcd", "network_ls_rc": 0},
            "docker cannot tell": {"shared_network": "", "network_ls_rc": 1},
        }.items():
            with self.subTest(name):
                self.answer(**files)
                self.assertNotEqual(self.run_script(wrapper, "down"), 0)
                self.assertNoCall("docker compose")

    def test_changed_composer_lock_recreates_the_vendor_volume_before_up(self):
        self.answer(composer_diff_rc=1)
        self.assertEqual(self.deploy(), 0, self.output)
        self.index(f"git diff --quiet {OLD} {NEW} -- api-blue/composer.lock")
        # The images are tagged before anything is stopped.
        self.assertInOrder(
            "docker tag", "docker compose rm -sf api queue reverb scheduler",
            "docker volume rm marketplace_api_vendor", "docker compose up -d",
        )

    def test_run_after_an_interrupted_vendor_refresh_still_brings_the_app_up(self):
        # First run: volume removed, then `up` fails. The recorded commit stays
        # OLD, so the next run sees the composer.lock change again.
        self.answer(composer_diff_rc=1, up_rc=1)
        self.assertNotEqual(self.deploy(), 0)
        self.index("docker volume rm marketplace_api_vendor")
        self.assertEqual(self.state_file("deployed-ok"), OLD)
        # Second run: the volume is already gone.
        self.answer(up_rc=0, vendor_volume="")
        self.assertEqual(self.deploy(), 0, self.output)
        self.assertNoCall("docker volume rm")
        self.index("docker compose up -d --no-build api")
        self.assertEqual(self.state_file("deployed-ok"), NEW)


API_IMAGE = os.environ.get("BLUKIOS_API_IMAGE")


@unittest.skipUnless(API_IMAGE and shutil.which("docker"), "needs Docker and an API image: BLUKIOS_API_IMAGE=ghcr.io/hazjel/marketplace-api:<sha>")
class HasRolesSnippetTests(unittest.TestCase):
    """The stub above answers the roles check itself. This runs the PHP that
    deploy-pull.sh hands the migration container, as it is written there, in a
    real API image, on a throwaway SQLite database inside that container."""

    STEPS = r"""
: > /tmp/roles.sqlite
php -r "$1" > /dev/null 2>&1; echo "no table: $?"
php artisan migrate --force --no-interaction > /tmp/log 2>&1 || { cat /tmp/log; exit 90; }
php -r "$1"; echo "migrated, no roles: $?"
php artisan db:seed "--class=Database\Seeders\ProductionSeeder" --force --no-interaction > /tmp/log 2>&1 || { cat /tmp/log; exit 91; }
php -r "$1"; echo "seeded: $?"
"""

    def test_real_snippet_exits_3_without_roles_and_0_with_them(self):
        script = (REPO_ROOT / "scripts" / "deploy-pull.sh").read_text(encoding="utf-8")
        snippet = re.search(r"^has_roles='(.*)'$", script, flags=re.M).group(1)
        result = subprocess.run(
            ["docker", "run", "--rm", "--entrypoint", "sh", "-e", "DB_CONNECTION=sqlite", "-e", "DB_DATABASE=/tmp/roles.sqlite",
             API_IMAGE, "-c", self.STEPS, "sh", snippet],
            capture_output=True, text=True, timeout=600,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        lines = result.stdout.splitlines()
        self.assertIn("migrated, no roles: 3", lines)   # deploy-pull.sh seeds
        self.assertIn("seeded: 0", lines)               # deploy-pull.sh leaves the data alone
        # Without the table it is neither answer, so the deploy stops.
        self.assertNotIn(lines[0], ("no table: 0", "no table: 3"), result.stdout)


if __name__ == "__main__":
    unittest.main()
