import hashlib
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path


REPO_ROOT = Path(__file__).resolve().parents[2]
SCRIPT = REPO_ROOT / "scripts" / "pull-backup.ps1"
# The three formats a server's latest/ has had or could have:
OLD = ("postgres.dump", "mongo.archive.gz", "created_at")                         # main before this branch
UPLOADS_ONLY = OLD + ("storage.tar.gz",)                                          # uploads, but nothing to check them with
VERIFIED = UPLOADS_ONLY + ("SHA256SUMS",)                                         # what scripts/backup-db.sh writes now

# Stands in for scp.exe: copies the "server's" latest/ to the destination.
# SCP_FAIL: exit 1. SCP_HOLD: keep one copied file open, so that the directory
# can still be read but not moved into place afterwards (the publish step fails).
SCP_STUB = r"""
Add-Content -Path (Join-Path $env:SCP_STUB_DIR 'argv') -Value ($args -join ' ')
if ($env:SCP_FAIL) { exit 1 }
Copy-Item (Join-Path $env:SCP_STUB_DIR 'server\*') $args[-1]
if ($env:SCP_HOLD) { $global:held = [System.IO.File]::Open((Join-Path $args[-1] 'created_at'), 'Open', 'Read', 'Read') }
exit 0
"""


@unittest.skipUnless(os.name == "nt" and shutil.which("powershell"), "pull-backup.ps1 runs on the owner's Windows laptop; no PowerShell in CI")
class PullBackupTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory(prefix="pull-backup-")
        self.addCleanup(tmp.cleanup)
        self.stub = Path(tmp.name) / "stub"
        self.home = Path(tmp.name) / "home"       # a synthetic laptop profile
        self.server = self.stub / "server"
        for d in (self.server, self.home):
            d.mkdir(parents=True)
        (self.stub / "scp.ps1").write_text(SCP_STUB, encoding="utf-8")
        self.copy = self.home / "backups" / "blukios"

    def serve(self, marker, files=VERIFIED, extra=(), without=()):
        """Puts a backup on the "server". extra: more files, listed in SHA256SUMS; without: listed but not sent."""
        shutil.rmtree(self.server)
        self.server.mkdir()
        names = [name for name in files if name != "SHA256SUMS"] + list(extra)
        for name in names:
            (self.server / name).write_bytes(f"{name} of {marker}".encode())
        if "SHA256SUMS" in files:
            lines = [f"{hashlib.sha256((self.server / name).read_bytes()).hexdigest()}  {name}\n" for name in names]
            (self.server / "SHA256SUMS").write_text("".join(lines), encoding="utf-8", newline="\n")
        for name in without:
            (self.server / name).unlink()

    def pull(self, **extra_env):
        env = dict(os.environ, USERPROFILE=str(self.home), SCP_STUB_DIR=str(self.stub), PATH=f"{self.stub}{os.pathsep}{os.environ['PATH']}")
        env.pop("BLUKIOS_BACKUP_REMOTE", None)
        env.update(extra_env)
        result = subprocess.run(
            ["powershell", "-NoProfile", "-ExecutionPolicy", "Bypass", "-File", str(SCRIPT), "-Remote", "ubuntu@vm.example"],
            env=env, capture_output=True, text=True, timeout=120,
        )
        self.output = result.stdout + result.stderr
        log = self.home / "backups" / "blukios-pull.log"
        self.log = log.read_text(encoding="utf-8-sig").splitlines() if log.exists() else []
        return result.returncode

    def held(self):
        """What the laptop holds: {file: content}."""
        return {p.name: p.read_text(encoding="utf-8") for p in sorted(self.copy.iterdir())}

    def assertKept(self, before, reason):
        self.assertEqual(self.held(), before)
        self.assertIn("NOT replaced", self.log[-1])
        self.assertIn(reason, self.log[-1])
        self.assertFalse(Path(str(self.copy) + ".previous").exists())

    def test_verified_backup_replaces_the_copy(self):
        self.serve("week 1")
        self.assertEqual(self.pull(), 0, self.output)
        self.serve("week 2", extra=("facts.txt",))      # a cutover backup carries one more listed file
        self.assertEqual(self.pull(), 0, self.output)
        self.assertEqual(self.held()["postgres.dump"], "postgres.dump of week 2")
        self.assertEqual(self.held()["facts.txt"], "facts.txt of week 2")
        self.assertIn("verified against SHA256SUMS, with uploads", self.log[-1])
        self.assertIn("ubuntu@vm.example:backups/blukios/latest/*", (self.stub / "argv").read_text(encoding="utf-8-sig"))

    def test_incomplete_or_damaged_backup_does_not_replace_the_copy(self):
        self.serve("week 1")
        self.assertEqual(self.pull(), 0, self.output)
        before = self.held()
        cases = {
            "storage.tar.gz did not arrive": (lambda: self.serve("week 2", without=("storage.tar.gz",)), "storage.tar.gz is missing"),
            "storage.tar.gz is damaged": (lambda: (self.serve("week 2"), (self.server / "storage.tar.gz").write_bytes(b"cut short")), "storage.tar.gz does not match SHA256SUMS"),
            "postgres.dump is damaged": (lambda: (self.serve("week 2"), (self.server / "postgres.dump").write_bytes(b"cut short")), "postgres.dump does not match SHA256SUMS"),
            "another listed file did not arrive": (lambda: self.serve("week 2", extra=("facts.txt",), without=("facts.txt",)), "facts.txt is missing"),
            "scp fails": (lambda: self.serve("week 2"), "scp failed"),
        }
        for name, (arrange, reason) in cases.items():
            with self.subTest(name):
                arrange()
                self.assertEqual(self.pull(**({"SCP_FAIL": "1"} if name == "scp fails" else {})), 1, self.output)
                self.assertKept(before, reason)

    def test_format_never_goes_down_and_unchecked_uploads_are_never_taken(self):
        # Nothing held yet: only the old format (which has no uploads to damage) or a verified backup is taken.
        self.serve("uploads nobody can check", UPLOADS_ONLY)
        self.assertEqual(self.pull(), 1, self.output)
        self.assertFalse(self.copy.exists())
        self.serve("old server, week 0", OLD)
        self.assertEqual(self.pull(), 0, self.output)
        self.assertIn("OLD FORMAT: not verified, WITHOUT uploads", self.log[-1])
        # Old format held: unchecked uploads still do not replace it.
        before = self.held()
        self.serve("uploads nobody can check", UPLOADS_ONLY)
        self.assertEqual(self.pull(), 1, self.output)
        self.assertKept(before, "uploads archive without SHA256SUMS")
        # A copy that already holds uploads without SHA256SUMS (as the first version of this branch
        # wrote them) is not replaced by a backup that has none.
        self.serve("made by the first version of this branch", UPLOADS_ONLY)
        shutil.rmtree(self.copy)
        shutil.copytree(self.server, self.copy)
        before = self.held()
        self.serve("old server again", OLD)
        self.assertEqual(self.pull(), 1, self.output)
        self.assertKept(before, "old-format backup")
        self.assertIn("storage.tar.gz", self.held())
        # Up is always fine; from a verified copy nothing but a verified backup is taken.
        self.serve("week 1")
        self.assertEqual(self.pull(), 0, self.output)
        before = self.held()
        for files, reason in ((OLD, "old-format backup"), (UPLOADS_ONLY, "uploads archive without SHA256SUMS")):
            with self.subTest(files=files):
                self.serve("a step down", files)
                self.assertEqual(self.pull(), 1, self.output)
                self.assertKept(before, reason)

    def test_failed_publish_puts_the_previous_copy_back(self):
        self.serve("week 1")
        self.assertEqual(self.pull(), 0, self.output)
        before = self.held()
        self.serve("week 2")
        self.assertEqual(self.pull(SCP_HOLD="1"), 1, self.output)
        self.assertEqual(self.held(), before)
        self.assertIn("could not move the new copy into place", self.log[-1])

    def test_run_after_a_swap_interrupted_halfway_restores_the_copy_first(self):
        self.serve("week 1")
        self.assertEqual(self.pull(), 0, self.output)
        before = self.held()
        self.copy.rename(str(self.copy) + ".previous")     # interrupted between the two moves
        self.assertEqual(self.pull(SCP_FAIL="1"), 1, self.output)
        self.assertEqual(self.held(), before)

    def test_second_pull_does_not_touch_what_a_running_pull_is_working_on(self):
        self.serve("week 1")
        self.assertEqual(self.pull(), 0, self.output)
        before = self.held()
        # The other pull: it holds the lock, has moved the copy aside and is still downloading.
        partial = Path(str(self.copy) + ".partial")
        partial.mkdir()
        (partial / "postgres.dump").write_text("half of the other pull's download", encoding="utf-8")
        self.serve("week 2")
        with open(str(self.copy) + ".lock", "w"):
            self.assertEqual(self.pull(), 1, self.output)
        self.assertIn("another pull is running", self.log[-1])
        self.assertEqual((partial / "postgres.dump").read_text(encoding="utf-8"), "half of the other pull's download")
        self.assertEqual(self.held(), before)
        self.assertEqual((self.stub / "argv").read_text(encoding="utf-8-sig").count("\n"), 1)   # scp ran for week 1 only


if __name__ == "__main__":
    unittest.main()
