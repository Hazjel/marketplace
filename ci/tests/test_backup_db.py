import hashlib
import os
import subprocess
import tarfile
import tempfile
import unittest
from pathlib import Path

from test_github_ci_status import sh_command


REPO_ROOT = Path(__file__).resolve().parents[2]
SECRETS = ("pg-secret-pw", "mongo-secret-pw")

# docker and tar, by the name the stub is called as. docker answers like the
# containers scripts/backup-db.sh talks to; tar is the real one unless the test
# asks for a failure ($STUB/tar_mode: "fail", or "corrupt" = bad archive, exit 0).
STUB = r"""#!/bin/sh
me=$(basename "$0")
echo "$me $*" >> "$STUB/calls"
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
    *" psql "*) echo 5 ;;
    *" mongodump "*)
        cat > "$STUB/mongo_stdin"
        [ ! -e "$STUB/mongo_fails" ] || exit 1
        echo "MONGODUMP" | gzip ;;
esac
exit 0
"""


# GNU tar reads the "C:" of a Windows path as a remote host; the script only runs on Linux.
@unittest.skipUnless(os.name == "posix", "scripts/backup-db.sh is a Linux script; runs in the CI image")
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
        for name in ("docker", "tar"):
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
        self.calls = (self.stub / "calls").read_text(encoding="utf-8")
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
        self.assertFailedRunsKeepThePreviousBackup({"mongodump fails": ("mongo_fails", "")})

    def test_failed_upload_archive_leaves_the_previous_backup_byte_identical(self):
        self.assertFailedRunsKeepThePreviousBackup(
            {"tar fails": ("tar_mode", "fail"), "tar writes a bad archive, exit 0": ("tar_mode", "corrupt")}
        )

if __name__ == "__main__":
    unittest.main()
