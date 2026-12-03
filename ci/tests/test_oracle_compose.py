import re
import unittest
from pathlib import Path


REPO_ROOT = Path(__file__).resolve().parents[2]


class OracleStackFilesTests(unittest.TestCase):
    """Text checks that need no Docker, so they run in CI."""

    def test_memory_limits_fit_the_vm(self):
        text = (REPO_ROOT / "docker-compose.oracle.yml").read_text(encoding="utf-8")
        limits = [int(m) for m in re.findall(r"^    mem_limit: (\d+)m$", text, flags=re.M)]
        self.assertEqual(len(limits), 13, "one mem_limit per service")
        # 12 GB VM, at least 3 GB left for the OS, page cache and cloudflared.
        # Decimal gigabytes, the stricter reading of "9 GB".
        self.assertLessEqual(sum(limits) * 1024 * 1024, 9_000_000_000)

    def test_no_external_network_and_no_host_ports_for_datastores(self):
        text = (REPO_ROOT / "docker-compose.oracle.yml").read_text(encoding="utf-8")
        self.assertNotIn("external:", text)
        self.assertNotIn("name: shared-infra-net", text)
        # Any ports: key here may only remove ports published by docker-compose.yml.
        self.assertEqual(set(line.strip() for line in text.splitlines() if "ports:" in line), {"ports: !reset []"})


if __name__ == "__main__":
    unittest.main()
