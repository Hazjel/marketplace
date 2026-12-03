import os
import re
import shutil
import subprocess
import tempfile
import textwrap
import unittest
from pathlib import Path


REPO_ROOT = Path(__file__).resolve().parents[2]
SHA = "c" * 40
REPO = "registry.test/hazjel"
IMAGES = [
    "marketplace-api", "marketplace-chat-service", "marketplace-recommendation-service",
    "marketplace-frontend", "marketplace-frontend-seller",
]

# `docker buildx imagetools` over a file that lists the tags in the registry.
# A tag created from sources lists the platforms of those sources; a source
# that does not exist is skipped, as a lenient tool might.
STUB = r"""#!/bin/sh
echo "$*" >> "$STUB/calls"
[ "$1 $2" = "buildx imagetools" ] || exit 2
shift 2
case "$1" in
    inspect)
        line=$(grep "^$2 " "$STUB/registry") || exit 1
        case "$*" in *--format*) echo "${line#* }" ;; esac ;;
    create)
        [ ! -e "$STUB/create_fails" ] || exit 1
        shift
        targets=""
        while [ "$1" = -t ]; do targets="$targets $2"; shift 2; done
        platforms=""
        for source in "$@"; do
            line=$(grep "^$source " "$STUB/registry") || continue
            platforms="$platforms${line#* } "
        done
        [ ! -e "$STUB/merge_keeps_one_platform" ] || platforms="linux/arm64 "
        for target in $targets; do echo "$target $platforms" >> "$STUB/registry"; done ;;
esac
"""


def manifest_script():
    """The `run:` block of the manifest step, taken from the workflow as it is."""
    workflow = (REPO_ROOT / ".github" / "workflows" / "ci.yml").read_text(encoding="utf-8")
    block = re.search(r"- name: Create :<sha> and :main[\s\S]*?\n        run: \|\n((?:          [^\n]*\n|\n)+)", workflow)
    return textwrap.dedent(block.group(1))


@unittest.skipUnless(shutil.which("bash"), "the workflow step is a bash script")
class ImageManifestTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory(prefix="manifests-")
        self.addCleanup(tmp.cleanup)
        self.stub = Path(tmp.name)
        (self.stub / "docker").write_text(STUB, encoding="utf-8", newline="\n")
        (self.stub / "docker").chmod(0o755)
        (self.stub / "step.sh").write_text(manifest_script(), encoding="utf-8", newline="\n")

    def publish(self, pushed):
        """pushed: {image: [arch, ...]} = the per-platform tags the build legs pushed."""
        lines = [f"{REPO}/{image}:{SHA}-{arch} linux/{arch}\n" for image, archs in pushed.items() for arch in archs]
        (self.stub / "registry").write_text("".join(lines), encoding="utf-8", newline="\n")
        env = dict(os.environ, STUB=self.stub.as_posix(), REPO=REPO, GITHUB_SHA=SHA, PATH=f"{self.stub}{os.pathsep}{os.environ['PATH']}")
        # Like GitHub's default shell for `run:`.
        result = subprocess.run(["bash", "-e", (self.stub / "step.sh").as_posix()], env=env, capture_output=True, text=True, timeout=60)
        self.output = result.stdout + result.stderr
        registry = (self.stub / "registry").read_text(encoding="utf-8").splitlines()
        self.tags = {line.split(" ", 1)[0].removeprefix(REPO + "/"): line.split(" ", 1)[1].split() for line in registry}
        return result.returncode

    def test_both_platforms_publish_sha_and_main_as_multi_arch(self):
        self.assertEqual(self.publish({image: ["amd64", "arm64"] for image in IMAGES}), 0, self.output)
        for image in IMAGES:
            for tag in (SHA, "main"):
                self.assertEqual(sorted(self.tags[f"{image}:{tag}"]), ["linux/amd64", "linux/arm64"])
            # The per-platform tags stay for a fallback.
            self.assertIn(f"{image}:{SHA}-amd64", self.tags)

    def test_one_missing_platform_publishes_neither_tag_for_that_image(self):
        for missing in ("amd64", "arm64"):
            with self.subTest(missing=missing):
                present = [arch for arch in ("amd64", "arm64") if arch != missing]
                pushed = {image: ["amd64", "arm64"] for image in IMAGES} | {"marketplace-api": present}
                self.assertNotEqual(self.publish(pushed), 0)
                self.assertIn(f"::error::{REPO}/marketplace-api:{SHA}-{missing} was not pushed", self.output)
                self.assertNotIn(f"marketplace-api:{SHA}", self.tags)
                self.assertNotIn("marketplace-api:main", self.tags)
                # The other images are not held back.
                self.assertEqual(sorted(self.tags["marketplace-frontend:main"]), ["linux/amd64", "linux/arm64"])

    def test_main_is_not_moved_when_the_new_tag_does_not_list_both_platforms(self):
        (self.stub / "merge_keeps_one_platform").touch()
        self.assertNotEqual(self.publish({image: ["amd64", "arm64"] for image in IMAGES}), 0)
        self.assertIn("not both platforms: :main is not moved", self.output)
        self.assertFalse([tag for tag in self.tags if tag.endswith(":main")])

    def test_failed_create_fails_the_step(self):
        (self.stub / "create_fails").touch()
        self.assertNotEqual(self.publish({image: ["amd64", "arm64"] for image in IMAGES}), 0)
        self.assertFalse([tag for tag in self.tags if tag.endswith(":main") or tag.endswith(":" + SHA)])


if __name__ == "__main__":
    unittest.main()
