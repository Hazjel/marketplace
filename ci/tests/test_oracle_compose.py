import json
import os
import re
import shutil
import subprocess
import unittest
from pathlib import Path


REPO_ROOT = Path(__file__).resolve().parents[2]
OVERLAY = REPO_ROOT / "docker-compose.oracle.yml"
SERVICES = {
    "shared-postgres", "shared-mongo", "shared-redis", "api", "queue", "scheduler", "reverb", "nginx",
    "frontend", "frontend-seller", "chat-service", "recommendation-service", "ollama",
}
# 12 GB VM, at least 3 GB left for the OS, page cache and cloudflared. Decimal
# gigabytes, the stricter reading of "9 GB".
MEMORY_BUDGET = 9_000_000_000
REDIS_PASSWORD = "dummy-redis-password-0123"


def docker_compose_works():
    try:
        return subprocess.run(["docker", "compose", "version"], capture_output=True, timeout=30).returncode == 0
    except (OSError, subprocess.TimeoutExpired):
        return False


class OracleOverlayTextTests(unittest.TestCase):
    """Checks of the overlay file alone: they need no Docker, so they run in CI."""

    def setUp(self):
        self.text = OVERLAY.read_text(encoding="utf-8")
        # service name -> its block, for the services this file defines or overrides
        blocks = re.split(r"^  ([a-z-]+):(?: .*)?\n", self.text.split("\nservices:\n")[1].split("\nvolumes:\n")[0], flags=re.M)
        self.blocks = dict(zip(blocks[1::2], blocks[2::2]))

    def limit(self, service):
        found = re.findall(r"^    mem_limit: (\d+)m$", self.blocks[service], flags=re.M)
        self.assertEqual(len(found), 1, f"{service}: exactly one mem_limit")
        return int(found[0]) * 1024 * 1024

    def test_every_service_has_a_limit_and_they_fit_the_vm_also_during_a_deploy(self):
        self.assertLessEqual(SERVICES, set(self.blocks))
        # A deploy runs the one-off migration container next to the whole stack.
        self.assertLessEqual(sum(self.limit(service) for service in SERVICES | {"migrate"}), MEMORY_BUDGET)
        self.assertIn('profiles: ["deploy"]', self.blocks["migrate"])

    def test_no_external_network_and_no_host_ports_for_datastores(self):
        self.assertNotIn("external:", self.text)
        self.assertNotIn("name: shared-infra-net", self.text)
        # Any ports: key here may only remove ports published by docker-compose.yml.
        self.assertEqual(set(line.strip() for line in self.text.splitlines() if "ports:" in line), {"ports: !reset []"})

    def test_file_does_not_load_without_the_wrapper_s_variable(self):
        self.assertRegex(self.text, r"(?m)^x-standalone-vm-only: \$\{BLUKIOS_STANDALONE_VM:\?")

    def test_redis_password_is_not_a_process_argument(self):
        command = self.blocks["shared-redis"].split("    command:\n")[1].split("    environment:\n")[0]
        self.assertNotIn("${REDIS_PASSWORD", command)      # not expanded by Compose into the command
        self.assertNotIn("--requirepass", command)         # not an argument of redis-server
        self.assertIn('"$$REDIS_PASSWORD" > /tmp/redis.conf', command)
        self.assertIn("exec docker-entrypoint.sh redis-server /tmp/redis.conf", command)

    def test_api_version_comes_from_the_environment_not_from_a_file_the_app_owns(self):
        self.assertIn("APP_VERSION: ${APP_VERSION:-}", self.blocks["api"])
        self.assertNotIn("volumes:", self.blocks["api"])

    def test_migration_runs_from_the_image_without_the_checkout(self):
        self.assertIn("volumes: !override []", self.blocks["migrate"])
        self.assertIn("image: ${MIGRATE_IMAGE:-marketplace-api}", self.blocks["migrate"])


@unittest.skipUnless(shutil.which("docker") and docker_compose_works(), "needs docker compose; run on a workstation")
class OracleMergedConfigTests(unittest.TestCase):
    """The merged result of docker-compose.yml + the overlay, per service."""

    @classmethod
    def render(cls, extra_env, *args):
        env = {k: v for k, v in os.environ.items() if k not in ("COMPOSE_FILE", "BLUKIOS_STANDALONE_VM")}
        for key in ("APP_KEY", "INTERNAL_SERVICE_KEY", "DB_PASSWORD", "DB_MONGO_PASSWORD", "REVERB_APP_SECRET", "MIDTRANS_SERVER_KEY"):
            env[key] = "dummy"
        env.update(REDIS_USERNAME="default", REDIS_PASSWORD=REDIS_PASSWORD, DB_USERNAME="blukios_app", DB_MONGO_USERNAME="blukios_mongo")
        env.update(extra_env)
        return subprocess.run(
            ["docker", "compose", "--env-file", os.devnull, "-f", "docker-compose.yml", "-f", "docker-compose.oracle.yml", *args, "config", "--format", "json"],
            cwd=REPO_ROOT, env=env, capture_output=True, text=True, timeout=120,
        )

    @classmethod
    def setUpClass(cls):
        result = cls.render({"BLUKIOS_STANDALONE_VM": "1"})
        assert result.returncode == 0, result.stderr
        cls.config = json.loads(result.stdout)

    def test_exactly_the_thirteen_services_each_with_a_limit_within_budget(self):
        services = self.config["services"]
        self.assertEqual(set(services), SERVICES)
        self.assertLessEqual(sum(int(service["mem_limit"]) for service in services.values()), MEMORY_BUDGET)

    def test_deploy_profile_adds_only_the_migrator_and_still_fits_the_budget(self):
        result = self.render({"BLUKIOS_STANDALONE_VM": "1"}, "--profile", "deploy")
        self.assertEqual(result.returncode, 0, result.stderr)
        services = json.loads(result.stdout)["services"]
        self.assertEqual(set(services), SERVICES | {"migrate"})
        self.assertLessEqual(sum(int(service["mem_limit"]) for service in services.values()), MEMORY_BUDGET)

    def test_queue_worker_uses_the_same_cache_store_as_api_and_scheduler(self):
        stores = {name: self.config["services"][name]["environment"].get("CACHE_STORE") for name in ("api", "scheduler", "queue")}
        self.assertEqual(stores, {"api": "redis", "scheduler": "redis", "queue": "redis"})

    def test_only_nginx_publishes_a_port_and_only_on_loopback(self):
        published = {name: service["ports"] for name, service in self.config["services"].items() if service.get("ports")}
        self.assertEqual(list(published), ["nginx"])
        self.assertEqual([(p["host_ip"], p["published"], p["target"]) for p in published["nginx"]], [("127.0.0.1", "80", 80)])

    def test_no_network_is_external(self):
        self.assertEqual([name for name, network in self.config["networks"].items() if network.get("external")], [])
        self.assertNotIn("shared-infra-net", json.dumps(self.config["networks"]))

    def test_redis_password_is_in_no_command(self):
        commands = {name: json.dumps([service.get("command"), service.get("entrypoint"), service.get("healthcheck")]) for name, service in self.config["services"].items()}
        self.assertEqual([name for name, command in commands.items() if REDIS_PASSWORD in command], [])

    def test_bare_compose_with_the_overlay_is_refused(self):
        result = self.render({})
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("deploy/oracle/compose.sh", result.stderr)

    def test_migrate_service_has_the_api_environment_and_no_mounts(self):
        result = self.render({"BLUKIOS_STANDALONE_VM": "1", "MIGRATE_IMAGE": "example.test/api:candidate"}, "--profile", "deploy")
        self.assertEqual(result.returncode, 0, result.stderr)
        migrate = json.loads(result.stdout)["services"]["migrate"]
        self.assertEqual(migrate["image"], "example.test/api:candidate")
        self.assertFalse(migrate.get("volumes"))
        self.assertEqual(migrate["environment"]["DB_HOST"], "shared-postgres")
        self.assertEqual(migrate["user"], "www-data")


if __name__ == "__main__":
    unittest.main()
