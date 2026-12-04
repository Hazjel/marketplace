import hashlib
import os
import re
import shutil
import subprocess
import tempfile
import textwrap
import unittest
from pathlib import Path

from test_backup_db import STUB as BACKUP_STUB


REPO_ROOT = Path(__file__).resolve().parents[2]
SCRIPTS = ("scripts/backup-db.sh", "deploy/oracle/snapshot-facts.sh", "deploy/oracle/snapshot.sh",
           "deploy/oracle/freeze.sh", "deploy/oracle/compose.sh")
SECRETS = ("pg-secret-pw", "mongo-secret-pw")

# docker (and sha256sum, to make a file unreadable) for the cutover helpers.
# Every docker call is logged; answers come from files in $STUB. The queue is
# three numbers in $STUB/queue (pending delayed reserved): a worker started
# with --force empties "pending" unless $STUB/stuck exists; one without --force
# does nothing, like the real worker in maintenance mode.
STUB = r"""#!/bin/sh
me=$(basename "$0")
val() { cat "$STUB/$1" 2> /dev/null || echo "$2"; }
if [ "$me" = sha256sum ]; then
    case "$*" in *public/*) [ ! -e "$STUB/unreadable" ] || { echo "sha256sum: public/x: Input/output error" >&2; exit 7; } ;; esac
    PATH=${PATH#*:} exec sha256sum "$@"   # the stub directory is the first entry
fi
echo "$me $*" >> "$STUB/calls"
case "$*" in
    "network ls "*) val shared_network "" ;;
    *" psql "*transactions*) [ ! -e "$STUB/checkout_count_fails" ] || { echo "psql: FATAL: password authentication failed" >&2; exit 2; }; val recent_checkouts "0 -" ;;
    *" psql "*) [ ! -e "$STUB/psql_fails" ] || exit 1; val table_counts "products 2
users 1" ;;
    *" mongosh "*) [ ! -e "$STUB/mongo_fails" ] || exit 1; val collection_counts "variants 3" ;;
    *" pg_restore "*) cat > "$STUB/restored.dump" ;;
    *" mongorestore "*) cat > "$STUB/restored.archive" ;;
    "inspect "*Health*) echo healthy ;;
    "volume ls "*) val volumes "" ;;
    *"queue:work"*)
        read -r pending delayed reserved < "$STUB/queue"
        case "$*" in *--force*) [ -e "$STUB/stuck" ] || pending=0 ;; esac
        echo "$pending $delayed $reserved" > "$STUB/queue" ;;
    *"queue:monitor"*)
        read -r pending delayed reserved < "$STUB/queue"
        printf '  Queue name ..... Size / Status\n  [redis] default ..... [%s] OK\n  Pending jobs ..... %s\n  Delayed jobs ..... %s\n  Reserved jobs ..... %s\n  Oldest pending job ..... N/A\n' \
            "$pending" "$pending" "$delayed" "$reserved" ;;
    "ps -q "*) val running "" ;;
esac
exit 0
"""


class Checkout(unittest.TestCase):
    """A checkout-shaped temporary directory with the real scripts and stub commands."""

    stub_text = STUB
    stub_names = ("docker", "sha256sum", "sleep")

    def setUp(self):
        tmp = tempfile.TemporaryDirectory(prefix="cutover-")
        self.addCleanup(tmp.cleanup)
        self.tmp = Path(tmp.name)
        self.stub, self.repo, self.state = self.tmp / "stub", self.tmp / "repo", self.tmp / "state"
        self.uploads = self.repo / "api-blue" / "storage" / "app" / "public"
        for d in (self.stub, self.state, self.uploads / "products"):
            d.mkdir(parents=True)
        (self.uploads / ".gitignore").write_text("*\n", encoding="utf-8")
        (self.uploads / "products" / "photo.webp").write_bytes(b"RIFF-not-really-webp")
        for rel in SCRIPTS:
            (self.repo / rel).parent.mkdir(parents=True, exist_ok=True)
            (self.repo / rel).write_text((REPO_ROOT / rel).read_text(encoding="utf-8"), encoding="utf-8", newline="\n")
        (self.repo / ".env").write_text(
            f"DB_USERNAME=blukios_app\nDB_PASSWORD={SECRETS[0]}\nDB_MONGO_USERNAME=blukios_mongo\nDB_MONGO_PASSWORD={SECRETS[1]}\n",
            encoding="utf-8", newline="\n",
        )
        for name in self.stub_names:
            (self.stub / name).write_text(self.stub_text, encoding="utf-8", newline="\n")
            (self.stub / name).chmod(0o755)
        (self.stub / "queue").write_text("0 0 0\n", encoding="utf-8")

    def answer(self, **files):
        for name, value in files.items():
            (self.stub / name).write_text(str(value), encoding="utf-8", newline="\n")

    def run_script(self, rel, *args, **extra_env):
        env = dict(
            os.environ, STUB=str(self.stub), STATE_DIRECTORY=str(self.state), BACKUP_DIR=str(self.tmp / "backups"),
            PATH=f"{self.stub}{os.pathsep}{os.environ['PATH']}",
        ) | extra_env
        env = {name: value for name, value in env.items() if value is not None}   # NAME=None: not set at all
        result = subprocess.run(["sh", str(self.repo / rel), *args], env=env, capture_output=True, text=True, timeout=120)
        calls = self.stub / "calls"
        self.calls = calls.read_text(encoding="utf-8").splitlines() if calls.exists() else []
        calls.unlink(missing_ok=True)
        self.stdout, self.output = result.stdout, result.stdout + result.stderr
        return result.returncode

    def index(self, needle):
        hits = [i for i, call in enumerate(self.calls) if needle in call]
        self.assertTrue(hits, f"no call containing {needle!r} in:\n" + "\n".join(self.calls))
        return hits[0]

    def assertInOrder(self, *needles):
        order = [self.index(needle) for needle in needles]
        self.assertEqual(order, sorted(order), "\n".join(self.calls))

    def assertNoCall(self, *needles):
        self.assertEqual([c for c in self.calls if any(n in c for n in needles)], [], self.output)


@unittest.skipUnless(os.name == "posix", "Linux scripts; run in the CI image")
class SnapshotFactsTests(Checkout):
    FACTS = "deploy/oracle/snapshot-facts.sh"

    def test_prints_rows_documents_and_upload_hashes(self):
        self.assertEqual(self.run_script(self.FACTS), 0, self.output)
        digest = hashlib.sha256(b"RIFF-not-really-webp").hexdigest()
        self.assertEqual(self.stdout.splitlines(), [
            "# postgres: rows per table", "products 2", "users 1",
            "# mongo: documents per collection", "variants 3",
            "# uploads: sha256 and path", f"{digest}  public/products/photo.webp",
        ])
        for secret in SECRETS:
            self.assertNotIn(secret, "\n".join(self.calls) + self.output)

    def test_any_failure_exits_non_zero_and_prints_no_facts_at_all(self):
        for name in ("unreadable", "psql_fails", "mongo_fails"):   # a file that cannot be read, Postgres, Mongo
            with self.subTest(name):
                (self.stub / name).touch()
                self.assertNotEqual(self.run_script(self.FACTS), 0)
                self.assertEqual(self.stdout, "")
                (self.stub / name).unlink()


@unittest.skipUnless(os.name == "posix" and shutil.which("flock"), "Linux scripts; run in the CI image")
class SnapshotTests(Checkout):
    SNAPSHOT = "deploy/oracle/snapshot.sh"
    # backup-db.sh needs the backup stub's docker, tar and mv; the facts it calls need this file's psql and mongosh.
    stub_text = BACKUP_STUB.replace('    *" psql "*)', '    *" psql "*information_schema*) echo "users 5" ;;\n    *" psql "*)')
    stub_names = ("docker", "tar", "mv")

    def setUp(self):
        super().setUp()
        self.assertIn('*" psql "*information_schema*)', self.stub_text)
        (self.stub / "pg_marker").write_text("run 1", encoding="utf-8")
        self.latest = self.tmp / "backups" / "latest"

    def take(self):
        code = self.run_script(self.SNAPSHOT, "take")
        line = [l for l in self.stdout.splitlines() if l.startswith("SNAPSHOT OK")]
        return code, (line[0].split("created_at=")[1].split()[0] if line else None)

    def test_take_binds_the_facts_to_the_backup_it_just_made(self):
        code, created = self.take()
        self.assertEqual(code, 0, self.output)
        self.assertEqual(created, (self.latest / "created_at").read_text(encoding="utf-8").strip())
        listed = (self.latest / "SHA256SUMS").read_text(encoding="utf-8")
        self.assertIn("  facts.txt\n", listed)
        self.assertIn(hashlib.sha256((self.latest / "facts.txt").read_bytes()).hexdigest(), listed)
        self.assertIn("users 5", (self.latest / "facts.txt").read_text(encoding="utf-8"))

    def test_take_names_the_directory_it_wrote_which_is_under_HOME_by_default(self):
        home = self.tmp / "home" / "ubuntu"
        self.assertEqual(self.run_script(self.SNAPSHOT, "take", BACKUP_DIR=None, SUDO_USER=None, HOME=str(home)), 0, self.output)
        latest = home / "backups" / "blukios" / "latest"
        self.assertIn(f" dir={latest}\n", self.stdout)
        self.assertTrue((latest / "facts.txt").exists())

    @unittest.skipUnless(hasattr(os, "geteuid") and os.geteuid() == 0, "needs root, as under sudo; runs in the CI image")
    def test_take_through_sudo_stops_instead_of_writing_where_the_copy_does_not_read(self):
        # What `sudo sh -c '... snapshot.sh take'` hands the script on the VM:
        # root, root's HOME, and the login user's name in SUDO_USER. That user's
        # backups/blukios (the weekly backup) is what the copy step would read.
        roots_home = self.tmp / "home" / "root"
        sudo = {"BACKUP_DIR": None, "SUDO_USER": "ubuntu", "HOME": str(roots_home)}
        self.assertNotEqual(self.run_script(self.SNAPSHOT, "take", **sudo), 0)
        self.assertIn("STOP: started through sudo", self.output)
        self.assertNotIn("SNAPSHOT OK", self.output)
        self.assertNoCall("pg_dump")
        self.assertFalse((roots_home / "backups").exists())
        # A directory given on purpose is taken, also under sudo.
        self.assertEqual(self.run_script(self.SNAPSHOT, "take", **(sudo | {"BACKUP_DIR": str(self.tmp / "backups")})), 0, self.output)
        self.assertIn(f" dir={self.latest}\n", self.stdout)

    def test_take_stops_when_the_backup_fails_and_an_older_one_is_still_in_latest(self):
        self.assertEqual(self.take()[0], 0, self.output)
        old = (self.latest / "created_at").read_text(encoding="utf-8")
        (self.stub / "mongo_fails").touch()
        code, created = self.take()
        self.assertNotEqual(code, 0)
        self.assertIsNone(created)
        self.assertIn("STOP: backup-db.sh exit 1: no new backup", self.output)
        self.assertEqual((self.latest / "created_at").read_text(encoding="utf-8"), old)

    def test_take_accepts_exit_3_and_says_so(self):
        (self.stub / "notify_fails").touch()
        code, created = self.take()
        self.assertEqual(code, 0, self.output)
        self.assertIsNotNone(created)
        self.assertIn("backup-db.sh exit 3: the new backup is in place", self.output)

    def test_take_stops_when_latest_was_not_made_by_this_run(self):
        self.assertEqual(self.take()[0], 0, self.output)
        (self.latest / "created_at").write_text("2026-11-08T02:35:00+07:00\n", encoding="utf-8")
        # A backup script that reports success without publishing anything.
        (self.repo / "scripts" / "backup-db.sh").write_text("#!/bin/sh\nexit 0\n", encoding="utf-8", newline="\n")
        code, created = self.take()
        self.assertNotEqual(code, 0)
        self.assertIsNone(created)
        self.assertIn("before this run started", self.output)

    def copy(self):
        code, created = self.take()
        self.assertEqual(code, 0, self.output)
        target = self.tmp / "restore"
        shutil.copytree(self.latest, target)
        return target, created

    def test_check_accepts_only_that_backup_whole(self):
        target, created = self.copy()
        self.assertEqual(self.run_script(self.SNAPSHOT, "check", str(target), created), 0, self.output)
        damage = {
            "another backup's created_at": lambda copy: self.run_script(self.SNAPSHOT, "check", str(copy), "2026-11-08T02:35:00+07:00"),
            "a changed dump": lambda copy: ((copy / "postgres.dump").write_text("other", encoding="utf-8"), self.run_script(self.SNAPSHOT, "check", str(copy), created))[1],
            "facts changed after the backup": lambda copy: ((copy / "facts.txt").write_text("users 6\n", encoding="utf-8"), self.run_script(self.SNAPSHOT, "check", str(copy), created))[1],
        }
        for number, (name, run) in enumerate(damage.items()):
            with self.subTest(name):
                copy = self.tmp / f"restore-{number}"       # its own copy: one kind of damage each
                shutil.copytree(target, copy)
                self.assertNotEqual(run(copy), 0)
                self.assertIn("STOP:", self.output)

    def test_check_refuses_a_backup_without_facts(self):
        self.assertEqual(self.run_script("scripts/backup-db.sh"), 0, self.output)   # the weekly form, no facts
        created = (self.latest / "created_at").read_text(encoding="utf-8").strip()
        self.assertNotEqual(self.run_script(self.SNAPSHOT, "check", str(self.latest), created), 0)
        self.assertIn("does not list facts.txt", self.output)


@unittest.skipUnless(os.name == "posix" and shutil.which("flock") and hasattr(os, "geteuid") and os.geteuid() == 0, "needs root, as on the VM; runs in the CI image")
class SnapshotRestoreTests(Checkout):
    SNAPSHOT = "deploy/oracle/snapshot.sh"
    CREATED = "2026-12-04T02:20:00+07:00"

    def setUp(self):
        super().setUp()
        # A backup directory as snapshot.sh take leaves it, for the data the stub "databases" report.
        self.dir = self.tmp / "restore-20261204T022000"
        self.dir.mkdir()
        self.assertEqual(self.run_script("deploy/oracle/snapshot-facts.sh"), 0, self.output)
        (self.dir / "facts.txt").write_text(self.stdout, encoding="utf-8", newline="\n")
        (self.dir / "postgres.dump").write_text("PGDUMP", encoding="utf-8")
        (self.dir / "mongo.archive.gz").write_text("MONGO", encoding="utf-8")
        (self.dir / "created_at").write_text(self.CREATED + "\n", encoding="utf-8")
        subprocess.run(["tar", "-czf", str(self.dir / "storage.tar.gz"), "-C", str(self.uploads.parent), "public"], check=True)
        names = ["postgres.dump", "mongo.archive.gz", "storage.tar.gz", "created_at", "facts.txt"]
        lines = [f"{hashlib.sha256((self.dir / n).read_bytes()).hexdigest()}  {n}\n" for n in names]
        (self.dir / "SHA256SUMS").write_text("".join(lines), encoding="utf-8", newline="\n")
        # What is on the "VM" before the restore: rehearsal uploads, and volumes.
        (self.uploads / "products" / "photo.webp").unlink()
        (self.uploads / "rehearsal.webp").write_bytes(b"left over from the rehearsal")
        self.answer(volumes="marketplace_postgres_data")

    def restore(self, created=None):
        return self.run_script(self.SNAPSHOT, "restore", str(self.dir), created or self.CREATED)

    def assertUntouched(self):
        self.assertNoCall("compose", "volume rm", "pg_restore", "mongorestore")
        self.assertTrue((self.uploads / "rehearsal.webp").exists())
        self.assertNotIn("RESTORE OK", self.output)

    def test_restores_the_checked_backup_and_compares_it_with_its_facts(self):
        self.assertEqual(self.restore(), 0, self.output)
        self.assertIn(f"RESTORE OK created_at={self.CREATED}", self.output)
        self.assertInOrder(
            "compose down", "volume rm marketplace_postgres_data",
            "compose up -d shared-postgres shared-mongo shared-redis", "pg_restore", "mongorestore", "psql",
        )
        self.assertEqual((self.stub / "restored.dump").read_text(encoding="utf-8"), "PGDUMP")
        self.assertEqual((self.stub / "restored.archive").read_text(encoding="utf-8"), "MONGO")
        self.assertEqual((self.uploads / "products" / "photo.webp").read_bytes(), b"RIFF-not-really-webp")
        self.assertFalse((self.uploads / "rehearsal.webp").exists())
        self.assertNoCall("compose up -d --no-build", "compose up -d api")   # the application stays stopped
        for secret in SECRETS:
            self.assertNotIn(secret, "\n".join(self.calls))

    def test_touches_nothing_unless_the_directory_is_that_backup_whole(self):
        cases = {
            "another backup's created_at": lambda: self.restore("2026-11-08T02:35:00+07:00"),
            "a damaged dump": lambda: ((self.dir / "postgres.dump").write_text("cut", encoding="utf-8"), self.restore())[1],
        }
        for name, run in cases.items():
            with self.subTest(name):
                self.assertNotEqual(run(), 0)
                self.assertUntouched()

    def test_does_nothing_while_a_deploy_holds_the_lock(self):
        holder = subprocess.Popen(
            ["sh", "-c", 'exec 9> "$0"; flock 9; echo held; exec sleep 30', str(self.state / "lock")],
            stdout=subprocess.PIPE, text=True,
        )
        self.addCleanup(holder.communicate)
        self.addCleanup(holder.kill)
        self.assertEqual(holder.stdout.readline().strip(), "held")
        self.assertNotEqual(self.restore(), 0)
        self.assertIn("holds", self.output)
        self.assertUntouched()

    def test_refuses_on_the_shared_host_before_anything_is_removed(self):
        self.answer(shared_network="0123abcd")
        self.assertNotEqual(self.restore(), 0)
        self.assertNoCall("docker compose", "volume rm", "pg_restore")
        self.assertTrue((self.uploads / "rehearsal.webp").exists())

    def test_stops_when_the_restored_data_does_not_match_the_facts(self):
        self.answer(table_counts="products 2\nusers 0")     # what the "database" reports after the restore
        self.assertNotEqual(self.restore(), 0)
        self.assertIn("differs from the backup's facts.txt", self.output)
        self.assertNotIn("RESTORE OK", self.output)


@unittest.skipUnless(os.name == "posix", "Linux scripts; run in the CI image")
class FreezeTests(Checkout):
    FREEZE = "deploy/oracle/freeze.sh"

    def test_freezes_producers_then_drains_then_stops_the_worker(self):
        self.answer(queue="1 0 0")      # one job already waiting when the freeze starts
        self.assertEqual(self.run_script(self.FREEZE), 0, self.output)
        self.assertIn("FROZEN: queue empty", self.output)
        self.assertInOrder("artisan down", "stop blue-scheduler", "queue:work --force --stop-when-empty", "queue:monitor", "stop blue-queue", "transactions")
        self.assertEqual((self.stub / "queue").read_text(encoding="utf-8").strip(), "0 0 0")

    def test_worker_is_not_stopped_while_anything_is_left_in_the_queue(self):
        for name, files in {"a job that will not finish": {"queue": "1 0 0", "stuck": ""}, "a delayed job": {"queue": "0 1 0"}, "a job in flight": {"queue": "0 0 1"}}.items():
            with self.subTest(name):
                (self.stub / "stuck").unlink(missing_ok=True)
                self.answer(**files)
                self.assertEqual(self.run_script(self.FREEZE), 1, self.output)
                self.assertIn("STOP: the queue is not empty", self.output)
                self.assertNoCall("stop blue-queue", "transactions")

    def test_stops_if_a_worker_came_back(self):
        self.answer(running="0123abcd")
        self.assertEqual(self.run_script(self.FREEZE), 1, self.output)
        self.assertIn("running again", self.output)

    def test_checkouts_in_the_last_day_are_reported_with_their_own_exit_status(self):
        self.answer(recent_checkouts="2 2026-12-04 09:15:00")
        self.assertEqual(self.run_script(self.FREEZE), 4, self.output)
        self.assertIn("2 checkout(s) in the last 24 hours, the latest at 2026-12-04 09:15:00", self.output)
        self.index("stop blue-queue")     # frozen all the same
        for secret in SECRETS:
            self.assertNotIn(secret, "\n".join(self.calls) + self.output)

    def test_unreadable_checkout_count_is_frozen_but_not_cleared_to_go_on(self):
        (self.stub / "checkout_count_fails").touch()
        self.assertEqual(self.run_script(self.FREEZE), 5, self.output)      # not psql's own status, which reads as "not frozen"
        self.assertIn("STOP: frozen, but the checkouts of the last 24 hours could not be counted", self.output)
        self.assertNotIn("FROZEN:", self.output)
        self.index("stop blue-queue")


# docker and redis-cli for the runbook's export of idempotency results.
# docker: `exec [-e NAME[=value]]... shared-redis sh -c SCRIPT` runs SCRIPT
# here. redis-cli: database 1 is the lines of $STUB/keys, and --pattern is
# matched as the glob it is.
REDIS_STUB = r"""#!/bin/sh
me=$(basename "$0")
echo "$me $*" >> "$STUB/calls"
if [ "$me" = docker ]; then
    shift
    while [ "$1" = -e ]; do case "$2" in *=*) export "$2" ;; esac; shift 2; done
    shift
    exec "$@"
fi
for last; do :; done
case " $* " in
    *" --scan --pattern "*) while read -r key; do case "$key" in $last) echo "$key" ;; esac; done < "$STUB/keys" ;;
    *" pttl "*) echo 86000000 ;;
    *" --no-raw dump "*) printf '"\\x00\\x05first\\x0c\\x00"\n' ;;
esac
"""


def idempotency_export():
    """The export command of the runbook's "Idempotency results in Redis" section, as it is written there."""
    runbook = (REPO_ROOT / "docs" / "oracle-migration.md").read_text(encoding="utf-8")
    block = re.search(r"^ *docker exec [^\n]*shared-redis sh -c '[^\n]*\n(?:[^\n]*\n)*? *done' > ~/idempotency\.redis\n", runbook, flags=re.M)
    return textwrap.dedent(block.group(0))


@unittest.skipUnless(os.name == "posix", "a shell command for the servers; run in the CI image")
class IdempotencyCarryOverTests(unittest.TestCase):
    OURS = "blukios:blukios-cache-idempotency:17:6f1c-retry"
    # The shared instance keeps other services' keys in the same database.
    OTHERS = ("asynq:idempotency:tenant-b:9", "othershop:othershop-cache-idempotency:17:6f1c-retry")

    def export(self, **extra_env):
        tmp = tempfile.TemporaryDirectory(prefix="idempotency-")
        self.addCleanup(tmp.cleanup)
        stub, home = Path(tmp.name) / "stub", Path(tmp.name) / "home"
        stub.mkdir()
        home.mkdir()
        for name in ("docker", "redis-cli"):
            (stub / name).write_text(REDIS_STUB, encoding="utf-8", newline="\n")
            (stub / name).chmod(0o755)
        keys = [self.OURS, *self.OTHERS, "blukios:blukios-cache-queue:heartbeat"]
        (stub / "keys").write_text("".join(f"{key}\n" for key in keys), encoding="utf-8", newline="\n")
        env = dict(os.environ, STUB=str(stub), HOME=str(home), PATH=f"{stub}{os.pathsep}{os.environ['PATH']}") | extra_env
        result = subprocess.run(["sh", "-c", idempotency_export()], env=env, capture_output=True, text=True, timeout=60)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.calls = (stub / "calls").read_text(encoding="utf-8")
        return (home / "idempotency.redis").read_text(encoding="utf-8").splitlines()

    def test_export_takes_blukios_results_and_no_other_services_keys(self):
        self.assertEqual(self.export(), [f'RESTORE {self.OURS} 86000000 "\\x00\\x05first\\x0c\\x00" REPLACE'])
        for other in self.OTHERS:
            self.assertNotIn(other, self.calls)     # not even read

    def test_admins_password_reaches_redis_through_the_environment_only(self):
        lines = self.export(auth="-e REDISCLI_AUTH -e REDIS_USER=redis-admin", REDISCLI_AUTH="admin-secret-pw")
        self.assertEqual(len(lines), 1)
        self.assertIn("redis-cli --user redis-admin -n 1 --scan", self.calls)
        self.assertNotIn("admin-secret-pw", self.calls)


if __name__ == "__main__":
    unittest.main()
