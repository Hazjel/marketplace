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
BOTH = ["linux/amd64", "linux/arm64"]

# `docker buildx imagetools` over a file that is the registry: one line per tag,
#   <tag> <digest> [<platform>@<digest> ...]
# A tag without entries is a plain image manifest (what a build leg pushes); for
# those the real tool cannot range over .Manifest.Manifests and fails, and so
# does this stub. `create` from tags builds an index of what the sources point
# at (a missing source is skipped, as a lenient tool might); `create` from
# repo@digest gives that same manifest another name.
STUB = r"""#!/bin/sh
echo "$*" >> "$STUB/calls"
[ "$1 $2" = "buildx imagetools" ] || exit 2
shift 2
line_of() { grep "^$1 " "$STUB/registry" | tail -n 1; }
case "$1" in
    inspect)
        tag=$2
        line=$(line_of "$2") || exit 1
        [ -n "$line" ] || exit 1
        set -- $line "$@"
        digest=$2
        entries=$(echo "$line" | cut -d' ' -f3-)
        case "$*" in
            *"range .Manifest.Manifests"*) [ -n "$entries" ] || { echo "ERROR: can't evaluate field Manifests" >&2; exit 1; }; echo "$entries" ;;
            *".Manifest.Digest"*)
                echo "$digest"
                # Someone pushes something else under the staging name right after its digest was read.
                case "$tag" in *-staging) [ ! -e "$STUB/staging_moves_after_check" ] ||
                    echo "$tag sha256:pushed-later linux/amd64@sha256:not-checked linux/arm64@sha256:not-checked-either" >> "$STUB/registry" ;; esac ;;
        esac ;;
    create)
        [ ! -e "$STUB/create_fails" ] || exit 1
        shift
        targets=""
        while [ "$1" = -t ]; do targets="$targets $2"; shift 2; done
        case "$1" in
            *@*)    # another name for an existing manifest
                line=$(grep " ${1#*@}" "$STUB/registry" | head -n 1)
                [ -n "$line" ] || exit 1
                rest=$(echo "$line" | cut -d' ' -f2-) ;;
            *)      # an index of the sources
                entries=""
                for source in "$@"; do
                    line=$(line_of "$source")
                    [ -n "$line" ] || continue
                    own=$(echo "$line" | cut -d' ' -f2)
                    inner=$(echo "$line" | cut -d' ' -f3-)
                    if [ -n "$inner" ]; then entries="$entries $inner"; else entries="$entries $(cat "$STUB/platform_of/${own#sha256:}")@$own"; fi
                done
                [ ! -e "$STUB/merge_keeps_one_platform" ] || entries=" $(echo $entries | cut -d' ' -f2)"
                [ ! -e "$STUB/merge_points_elsewhere" ] || entries=" linux/amd64@sha256:someone-else linux/arm64@sha256:someone-else-too"
                rest="sha256:index-of$(echo "$entries" | cksum | cut -d' ' -f1)$entries" ;;
        esac
        for target in $targets; do echo "$target $rest" >> "$STUB/registry"; done ;;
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
        (self.stub / "platform_of").mkdir()
        (self.stub / "docker").write_text(STUB, encoding="utf-8", newline="\n")
        (self.stub / "docker").chmod(0o755)
        (self.stub / "step.sh").write_text(manifest_script(), encoding="utf-8", newline="\n")

    def publish(self, pushed, legs_are_indexes=False):
        """pushed: {image: [arch, ...]} = the per-platform tags the build legs pushed."""
        lines = []
        for image, archs in pushed.items():
            for arch in archs:
                digest = f"sha256:{image}-{arch}"
                (self.stub / "platform_of" / f"{image}-{arch}").write_text(f"linux/{arch}", encoding="utf-8")   # no ":" in a file name
                if legs_are_indexes:     # the tag is an index with one entry
                    lines.append(f"{REPO}/{image}:{SHA}-{arch} sha256:wrapper-{image}-{arch} linux/{arch}@{digest}\n")
                else:                    # the tag is the image manifest itself
                    lines.append(f"{REPO}/{image}:{SHA}-{arch} {digest}\n")
        (self.stub / "registry").write_text("".join(lines), encoding="utf-8", newline="\n")
        env = dict(os.environ, STUB=self.stub.as_posix(), REPO=REPO, GITHUB_SHA=SHA, PATH=f"{self.stub}{os.pathsep}{os.environ['PATH']}")
        # Like GitHub's default shell for `run:`.
        result = subprocess.run(["bash", "-e", (self.stub / "step.sh").as_posix()], env=env, capture_output=True, text=True, timeout=60)
        self.output = result.stdout + result.stderr
        self.digests, self.platforms = {}, {}
        for line in (self.stub / "registry").read_text(encoding="utf-8").splitlines():
            tag, digest, *entries = line.split()
            tag = tag.removeprefix(REPO + "/")
            self.digests[tag] = digest
            self.platforms[tag] = sorted(entry.split("@")[0] for entry in entries)
        return result.returncode

    def published(self, image):
        return [tag for tag in (f"{image}:{SHA}", f"{image}:main") if tag in self.digests]

    def test_both_platforms_publish_sha_and_main_as_the_verified_index(self):
        for shape in (False, True):
            with self.subTest(legs_are_indexes=shape):
                self.assertEqual(self.publish({image: ["amd64", "arm64"] for image in IMAGES}, shape), 0, self.output)
                for image in IMAGES:
                    staged = self.digests[f"{image}:{SHA}-staging"]
                    for tag in (f"{image}:{SHA}", f"{image}:main"):
                        self.assertEqual(self.platforms[tag], BOTH)
                        self.assertEqual(self.digests[tag], staged)     # the very index that was checked
                    self.assertIn(f"{image}:{SHA}-amd64", self.digests)  # the per-platform tags stay

    def test_one_missing_platform_publishes_neither_tag_for_that_image(self):
        for missing in ("amd64", "arm64"):
            with self.subTest(missing=missing):
                present = [arch for arch in ("amd64", "arm64") if arch != missing]
                pushed = {image: ["amd64", "arm64"] for image in IMAGES} | {"marketplace-api": present}
                self.assertNotEqual(self.publish(pushed), 0)
                self.assertIn(f"::error::{REPO}/marketplace-api:{SHA}-{missing} was not pushed", self.output)
                self.assertEqual(self.published("marketplace-api"), [])
                # The other images are not held back.
                self.assertEqual(self.platforms["marketplace-frontend:main"], BOTH)

    def test_no_public_tag_exists_when_the_staged_index_is_not_the_two_pushed_images(self):
        for flaw in ("merge_keeps_one_platform", "merge_points_elsewhere"):
            with self.subTest(flaw):
                (self.stub / flaw).touch()
                self.assertNotEqual(self.publish({image: ["amd64", "arm64"] for image in IMAGES}), 0)
                self.assertIn("not the two images the legs pushed", self.output)
                for image in IMAGES:
                    self.assertEqual(self.published(image), [])        # neither :<sha> nor :main
                    self.assertIn(f"{image}:{SHA}-staging", self.digests)   # only the name nothing pulls
                (self.stub / flaw).unlink()

    def test_public_tags_are_the_checked_index_by_digest_not_whatever_staging_names_later(self):
        (self.stub / "staging_moves_after_check").touch()
        self.assertEqual(self.publish({image: ["amd64", "arm64"] for image in IMAGES}), 0, self.output)
        registry = (self.stub / "registry").read_text(encoding="utf-8").splitlines()
        for image in IMAGES:
            staged = [line.split()[1] for line in registry if line.startswith(f"{REPO}/{image}:{SHA}-staging ")]
            self.assertEqual(staged[1:], ["sha256:pushed-later"])       # the staging name did move
            for tag in (f"{image}:{SHA}", f"{image}:main"):
                self.assertEqual(self.digests[tag], staged[0])          # the index that was checked
                self.assertEqual(self.platforms[tag], BOTH)

    def test_failed_create_fails_the_step(self):
        (self.stub / "create_fails").touch()
        self.assertNotEqual(self.publish({image: ["amd64", "arm64"] for image in IMAGES}), 0)
        for image in IMAGES:
            self.assertEqual(self.published(image), [])


if __name__ == "__main__":
    unittest.main()
