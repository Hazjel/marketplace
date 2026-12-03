import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path


REPO_ROOT = Path(__file__).resolve().parents[2]
OLD = "a" * 40
NEW = "b" * 40

# One executable stands in for git, docker, curl and sleep (by the name it is
# called as). Every call is appended to $STUB/calls; answers come from files in
# $STUB, so each test only writes the ones it wants to differ from "all good".
STUB = r"""#!/bin/sh
me=$(basename "$0")
echo "$me $*" >> "$STUB/calls"
val() { cat "$STUB/$1" 2> /dev/null || echo "$2"; }
case "$me $*" in
    "git fetch "*) [ ! -e "$STUB/background_gc" ] || /bin/sleep 3 > /dev/null 2>&1 & ;;
    "git rev-parse origin/main") val main_sha ;;
    "git diff "*) exit "$(val composer_diff_rc 0)" ;;
    "docker network inspect shared-infra-net") exit "$(val old_host_rc 1)" ;;
    "docker pull "*) exit "$(val pull_rc 0)" ;;
    "docker compose ps -q --status running api") val api_container abc123 ;;
    "docker compose exec "*" migrate "*) exit "$(val migrate_rc 0)" ;;
    "curl "*api.github.com*) val github_body; exit "$(val github_rc 0)" ;;
    "curl "*/api/health) printf '{"status":"ok","version":"%s","services":{"database":"connected"}}' "$(val health_version)" ;;
    "curl "*seller.blukios.store*) val seller_version ;;
    "curl "*/build-commit.txt) val buyer_version ;;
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
        self.state = self.repo / "api-blue" / "storage" / "app"
        for d in (self.stub, self.repo / ".git", self.repo / "scripts", self.repo / "ci", self.state):
            d.mkdir(parents=True)
        # The real scripts, unmodified, in a checkout-shaped directory.
        for rel in ("scripts/deploy-pull.sh", "ci/github-ci-status.sh"):
            text = (REPO_ROOT / rel).read_text(encoding="utf-8")
            (self.repo / rel).write_text(text, encoding="utf-8", newline="\n")
        for name in ("git", "docker", "curl", "sleep"):
            path = self.stub / name
            path.write_text(STUB, encoding="utf-8", newline="\n")
            path.chmod(0o755)
        (self.state / "deployed-ok").write_text(OLD + "\n", encoding="utf-8")
        # Default scenario: main moved to NEW, CI green, everything serves NEW.
        self.answer(main_sha=NEW, github_body=github_run("completed", "success"))
        self.answer(health_version=NEW, buyer_version=NEW, seller_version=NEW)

    def answer(self, **files):
        for name, value in files.items():
            (self.stub / name).write_text(str(value), encoding="utf-8", newline="\n")

    def deploy(self):
        env = dict(os.environ, STUB=str(self.stub), PATH=f"{self.stub}{os.pathsep}{os.environ['PATH']}")
        result = subprocess.run(
            ["sh", str(self.repo / "scripts" / "deploy-pull.sh")],
            env=env, capture_output=True, text=True, timeout=60,
        )
        calls = self.stub / "calls"
        self.calls = calls.read_text(encoding="utf-8").splitlines() if calls.exists() else []
        calls.unlink(missing_ok=True)
        self.output = result.stdout + result.stderr
        return result.returncode

    def recorded(self):
        return (self.state / "deployed-ok").read_text(encoding="utf-8").strip()

    def index(self, prefix):
        hits = [i for i, call in enumerate(self.calls) if call.startswith(prefix)]
        self.assertTrue(hits, f"no call starting with {prefix!r} in:\n" + "\n".join(self.calls))
        return hits[0]

    def assertNoCall(self, *prefixes):
        hits = [call for call in self.calls if call.startswith(prefixes)]
        self.assertEqual(hits, [], self.output)

    def assertNothingDeployed(self):
        self.assertNoCall("docker pull", "git reset", "docker tag", "docker compose")
        self.assertEqual(self.recorded(), OLD)

    def test_green_run_deploys_and_records_the_commit(self):
        self.assertEqual(self.deploy(), 0, self.output)
        self.assertEqual(self.recorded(), NEW)
        self.assertEqual((self.state / "deployed-commit").read_text(encoding="utf-8").strip(), NEW)
        pulled = [c.split(":")[-1] for c in self.calls if c.startswith("docker pull")]
        self.assertEqual(pulled, [NEW] * 5)
        # Images first, then the code, then the migration, then the containers.
        order = [
            self.index("docker pull"),
            self.index(f"git reset --quiet --hard {NEW}"),
            self.index("docker compose exec -T -u www-data api php artisan migrate --force"),
            self.index("docker tag"),
            self.index("docker compose up -d --no-build api queue reverb scheduler frontend"),
            self.index("docker compose up -d --no-build --force-recreate nginx"),
        ]
        self.assertEqual(order, sorted(order), "\n".join(self.calls))
        self.assertNoCall("docker volume rm", "docker compose rm")
        self.assertFalse([c for c in self.calls if "shared-postgres" in c or "shared-mongo" in c or "shared-redis" in c])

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

    def test_missing_image_stops_before_the_checkout_changes(self):
        self.answer(pull_rc=1)
        self.assertNotEqual(self.deploy(), 0)
        self.assertNoCall("git reset", "docker tag", "docker compose")
        self.assertEqual(self.recorded(), OLD)

    def test_failed_migration_leaves_the_containers_untouched(self):
        self.answer(migrate_rc=1)
        self.assertNotEqual(self.deploy(), 0)
        self.index("docker compose exec -T -u www-data api php artisan migrate")
        self.assertNoCall("docker tag", "docker compose up", "docker compose rm", "docker volume")
        self.assertEqual(self.recorded(), OLD)

    def test_second_run_exits_on_the_lock(self):
        lock = self.repo / ".git" / "deploy-pull.lock"
        # One process (sh execs sleep) that holds the lock until it is killed.
        holder = subprocess.Popen(
            ["sh", "-c", 'exec 9> "$0"; flock 9; echo held; exec sleep 30', str(lock)],
            stdout=subprocess.PIPE, text=True,
        )
        self.addCleanup(holder.communicate)
        self.addCleanup(holder.kill)
        self.assertEqual(holder.stdout.readline().strip(), "held")
        self.assertEqual(self.deploy(), 0, self.output)
        self.assertIn("another deploy is running", self.output)
        self.assertEqual(self.calls, [])
        self.assertEqual(self.recorded(), OLD)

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
                self.assertEqual(self.recorded(), OLD)

    def test_refuses_to_run_on_the_old_shared_host(self):
        self.answer(old_host_rc=0)
        self.assertNotEqual(self.deploy(), 0)
        self.assertIn("shared-infra-net", self.output)
        self.assertNoCall("git", "curl")
        self.assertNothingDeployed()

    def test_changed_composer_lock_recreates_the_vendor_volume_before_up(self):
        self.answer(composer_diff_rc=1)
        self.assertEqual(self.deploy(), 0, self.output)
        self.index(f"git diff --quiet {OLD} {NEW} -- api-blue/composer.lock")
        order = [
            self.index("docker compose rm -sf api queue reverb scheduler"),
            self.index("docker volume rm marketplace_api_vendor"),
            self.index("docker compose up -d"),
        ]
        self.assertEqual(order, sorted(order), "\n".join(self.calls))


if __name__ == "__main__":
    unittest.main()
