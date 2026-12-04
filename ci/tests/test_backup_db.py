import hashlib
import os
import shutil
import subprocess
import tarfile
import tempfile
import unittest
from pathlib import Path

from test_github_ci_status import sh_command


REPO_ROOT = Path(__file__).resolve().parents[2]
SECRETS = ("pg-secret-pw", "mongo-secret-pw")

# docker, tar and mv, by the name the stub is called as. docker answers like
# the containers scripts/backup-db.sh talks to; tar is the real one unless the
# test asks for a failure ($STUB/tar_mode: "fail", or "corrupt" = bad archive,
# exit 0); mv is the real one unless $STUB/publish_fails exists, which fails the
# rename of .partial to latest; sha256sum is the real one, and with
# $STUB/corrupt_after_hash it damages the uploads archive right after hashing it.
STUB = r"""#!/bin/sh
me=$(basename "$0")
echo "$me $*" >> "$STUB/calls"
if [ "$me" = mv ]; then
    case "$1 $2" in */.partial\ */latest) [ ! -e "$STUB/publish_fails" ] || exit 1 ;; esac
    PATH=${PATH#*:} exec mv "$@"
fi
if [ "$me" = sha256sum ]; then
    PATH=${PATH#*:} sha256sum "$@"
    rc=$?
    case "$1" in -c) ;; *) [ ! -e "$STUB/corrupt_after_hash" ] || printf x >> storage.tar.gz ;; esac
    exit "$rc"
fi
if [ "$me" = tar ]; then
    mode=$(cat "$STUB/tar_mode" 2> /dev/null || true)
    case "$mode $*" in
        "fail -czf "*) exit 2 ;;
        "corrupt -czf "*) echo "not a gzip stream" > "$2"; exit 0 ;;
    esac
    PATH=${PATH#*:} exec tar "$@"   # the stub directory is the first entry
fi
case "$*" in
    *" pg_dump "*) echo "PGDUMP of $(cat "$STUB/pg_marker")" ;;
    "inspect "*) echo postgres:17-alpine ;;
    *" pg_restore "*) cat > "$STUB/restored" ;;
    *" psql "*) cat "$STUB/restored_users" 2> /dev/null || echo 5 ;;
    *" mongodump "*)
        cat > "$STUB/mongo_stdin"
        [ ! -e "$STUB/mongo_fails" ] || exit 1
        [ ! -e "$STUB/mongo_garbage" ] || { echo "not a gzip stream"; exit 0; }
        echo "MONGODUMP" | gzip ;;
    *" ops:backup-done") [ ! -e "$STUB/notify_fails" ] || exit 1 ;;
esac
exit 0
"""


# GNU tar reads the "C:" of a Windows path as a remote host; the script only runs on Linux.
@unittest.skipUnless(os.name == "posix" and shutil.which("flock"), "scripts/backup-db.sh is a Linux script; runs in the CI image")
class BackupDbTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory(prefix="backup-db-")
        self.addCleanup(tmp.cleanup)
        self.stub = Path(tmp.name) / "stub"
        self.repo = Path(tmp.name) / "repo"
        self.backups = Path(tmp.name) / "backups"
        uploads = self.repo / "api-blue" / "storage" / "app" / "public" / "products"
        for d in (self.stub, self.repo / "scripts", uploads):
            d.mkdir(parents=True)
        (uploads / "photo.webp").write_bytes(b"RIFF-not-really-webp")
        script = (REPO_ROOT / "scripts" / "backup-db.sh").read_text(encoding="utf-8")
        (self.repo / "scripts" / "backup-db.sh").write_text(script, encoding="utf-8", newline="\n")
        (self.repo / ".env").write_text(
            f'DB_USERNAME=blukios_app\nDB_PASSWORD="{SECRETS[0]}"\n'
            f"DB_MONGO_USERNAME=blukios_mongo\nDB_MONGO_PASSWORD={SECRETS[1]}\n",
            encoding="utf-8", newline="\n",
        )
        for name in ("docker", "tar", "mv", "sha256sum"):
            path = self.stub / name
            path.write_text(STUB, encoding="utf-8", newline="\n")
            path.chmod(0o755)
        (self.stub / "pg_marker").write_text("run 1", encoding="utf-8")

    def backup(self):
        env = dict(
            os.environ, STUB=self.stub.as_posix(), BACKUP_DIR=self.backups.as_posix(),
            PATH=f"{self.stub}{os.pathsep}{os.environ['PATH']}",
        )
        result = subprocess.run(
            [sh_command(), (self.repo / "scripts" / "backup-db.sh").as_posix()],
            env=env, capture_output=True, text=True, timeout=120,
        )
        calls = self.stub / "calls"
        self.calls = calls.read_text(encoding="utf-8") if calls.exists() else ""
        self.output = result.stdout + result.stderr
        return result.returncode

    def digests(self):
        latest = self.backups / "latest"
        return {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in sorted(latest.iterdir())}

    def test_dumps_both_databases_and_records_success(self):
        self.assertEqual(self.backup(), 0, self.output)
        latest = self.backups / "latest"
        self.assertEqual((latest / "postgres.dump").read_text(encoding="utf-8"), "PGDUMP of run 1\n")
        self.assertTrue((latest / "mongo.archive.gz").stat().st_size > 0)
        self.assertTrue((latest / "created_at").read_text(encoding="utf-8").strip())
        # The restore drill got the dump, and only then was success recorded.
        self.assertEqual((self.stub / "restored").read_text(encoding="utf-8"), "PGDUMP of run 1\n")
        self.assertIn("exec -u www-data blue-api php artisan ops:backup-done", self.calls)
        self.assertFalse((self.backups / ".partial").exists())
        # Credentials reach docker by variable name or on stdin, never as arguments.
        for secret in SECRETS:
            self.assertNotIn(secret, self.calls + self.output)
        self.assertIn(SECRETS[1], (self.stub / "mongo_stdin").read_text(encoding="utf-8"))

    def test_backs_up_the_uploaded_files(self):
        self.assertEqual(self.backup(), 0, self.output)
        with tarfile.open(self.backups / "latest" / "storage.tar.gz") as archive:
            member = archive.extractfile("public/products/photo.webp")
            self.assertEqual(member.read(), b"RIFF-not-really-webp")
        for path in (self.backups / "latest").iterdir():   # umask 077
            self.assertEqual(path.stat().st_mode & 0o077, 0, path.name)

    def assertFailedRunsKeepThePreviousBackup(self, failures):
        self.assertEqual(self.backup(), 0, self.output)
        before = self.digests()
        (self.stub / "pg_marker").write_text("run 2", encoding="utf-8")   # the next dump differs
        for name, (file, content) in failures.items():
            with self.subTest(name):
                (self.stub / "calls").unlink()
                (self.stub / file).write_text(content, encoding="utf-8")
                self.assertNotEqual(self.backup(), 0, self.output)
                self.assertEqual(self.digests(), before)
                self.assertNotIn("ops:backup-done", self.calls)
                self.assertFalse((self.backups / ".partial").exists())
                (self.stub / file).unlink()
        # And the next good run replaces it.
        self.assertEqual(self.backup(), 0, self.output)
        self.assertNotEqual(self.digests()["postgres.dump"], before["postgres.dump"])

    def test_failed_dump_leaves_the_previous_backup_byte_identical(self):
        self.assertFailedRunsKeepThePreviousBackup({
            "mongodump fails": ("mongo_fails", ""),
            "mongodump exits 0 with output that is not gzip": ("mongo_garbage", ""),
            "the restore drill brings back no users": ("restored_users", "0"),
        })

    def test_file_changed_after_it_was_hashed_is_not_published(self):
        self.assertFailedRunsKeepThePreviousBackup({"uploads archive damaged after SHA256SUMS was written": ("corrupt_after_hash", "")})

    def test_failed_upload_archive_leaves_the_previous_backup_byte_identical(self):
        self.assertFailedRunsKeepThePreviousBackup(
            {"tar fails": ("tar_mode", "fail"), "tar writes a bad archive, exit 0": ("tar_mode", "corrupt")}
        )

    def test_failed_publish_puts_the_previous_backup_back(self):
        # The last step: latest -> .previous, .partial -> latest. The second rename fails.
        self.assertFailedRunsKeepThePreviousBackup({"rename to latest fails": ("publish_fails", "")})
        self.assertFalse((self.backups / ".previous").exists())

    def test_run_after_a_swap_killed_halfway_restores_the_previous_backup_first(self):
        self.assertEqual(self.backup(), 0, self.output)
        before = self.digests()
        (self.backups / "latest").rename(self.backups / ".previous")   # killed between the two renames
        (self.stub / "mongo_fails").touch()                             # and this run fails as well
        self.assertNotEqual(self.backup(), 0)
        self.assertEqual(self.digests(), before)

    def test_second_run_exits_while_another_holds_the_lock(self):
        self.assertEqual(self.backup(), 0, self.output)
        before = self.digests()
        (self.backups / ".partial").mkdir()
        (self.backups / ".partial" / "postgres.dump").write_text("the other run is writing this", encoding="utf-8")
        holder = subprocess.Popen(
            ["sh", "-c", 'exec 9> "$0"; flock 9; echo held; exec sleep 30', (self.backups / ".lock").as_posix()],
            stdout=subprocess.PIPE, text=True,
        )
        self.addCleanup(holder.communicate)
        self.addCleanup(holder.kill)
        self.assertEqual(holder.stdout.readline().strip(), "held")
        (self.stub / "calls").unlink()
        self.assertEqual(self.backup(), 1, self.output)
        self.assertIn("backup lain sedang berjalan", self.output)
        self.assertEqual(self.calls, "")
        self.assertTrue((self.backups / ".partial" / "postgres.dump").exists())
        self.assertEqual(self.digests(), before)

    def test_failed_notification_is_reported_apart_from_the_backup_which_is_in_place(self):
        self.assertEqual(self.backup(), 0, self.output)
        (self.stub / "pg_marker").write_text("run 2", encoding="utf-8")
        (self.stub / "notify_fails").touch()
        self.assertEqual(self.backup(), 3, self.output)
        self.assertIn("backup SUDAH terpasang, tetapi ops:backup-done gagal", self.output)
        self.assertEqual((self.backups / "latest" / "postgres.dump").read_text(encoding="utf-8").strip(), "PGDUMP of run 2")
        self.assertFalse((self.backups / ".partial").exists() or (self.backups / ".previous").exists())

    def test_sha256sums_lists_every_file_with_its_digest(self):
        self.assertEqual(self.backup(), 0, self.output)
        listed = dict(reversed(line.split()) for line in (self.backups / "latest" / "SHA256SUMS").read_text(encoding="utf-8").splitlines())
        self.assertEqual(sorted(listed), ["created_at", "mongo.archive.gz", "postgres.dump", "storage.tar.gz"])
        digests = self.digests()
        self.assertEqual(listed, {name: digests[name] for name in listed})

if __name__ == "__main__":
    unittest.main()
