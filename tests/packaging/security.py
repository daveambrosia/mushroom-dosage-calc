"""Local non-publishing checks for the release boundary."""
import hashlib
import re
from zipfile import ZipFile, ZipInfo
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


class ReleaseSecurity(unittest.TestCase):
    def test_authority(self):
        for path in (ROOT / ".github/workflows").glob("*.yml"):
            text = path.read_text()
            self.assertIn("\npermissions:\n  contents: read", text)
            for action in re.findall(r"uses: ([a-zA-Z]\S*)", text):
                self.assertRegex(action, r"@[a-f0-9]{40}$")
            self.assertEqual(text.count("actions/checkout@"), text.count("persist-credentials: false"))
            if path.name == "release.yml":
                build, publish = text.split("\n  publish:")
                self.assertNotIn("contents: write", build)
                self.assertNotIn("secrets.", text)
                self.assertIn("environment: release", publish)
                self.assertIn("sha256sum --check", publish)
                self.assertNotIn("checkout@", publish)
                self.assertNotIn(".sig", publish)
                self.assertIn('gh release create "$GITHUB_REF_NAME" "$zip" --repo', publish)
            else:
                self.assertNotIn("contents: write", text)

    def test_offline_promotion(self):
        # Run the verification step without access to a GitHub release.
        workflow = (ROOT / ".github/workflows/release.yml").read_text()
        checks = workflow.split("        run: |\n", 1)[1].split("\n      - name:")[0]
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            slug = "ambrosia-dosage-calculator"
            archive = root / f"{slug}-v1.2.3.zip"
            contents = {
                f"{slug}.php": "define( 'ADC_VERSION', '1.2.3' );",
            }
            with ZipFile(archive, "w") as package:
                for name in (ROOT / "bin/release-files.txt").read_text().splitlines():
                    info = ZipInfo(f"{slug}/{name}")
                    info.external_attr = 0o100644 << 16
                    package.writestr(info, contents.get(name, "fixture"))
            digest = hashlib.sha256(archive.read_bytes()).hexdigest()
            env = dict(PATH="/usr/bin:/bin", GITHUB_REPOSITORY="daveambrosia/mushroom-dosage-calc",
                       GITHUB_REF_NAME="v1.2.3", GITHUB_SHA="fixture", DIGEST=digest)

            def verify():
                mock = 'gh() { [[ $1 == api ]] && echo fixture; }\n'
                return subprocess.run(["bash", "-ec", mock + checks], cwd=tmp, env=env,
                                      capture_output=True).returncode

            self.assertEqual(verify(), 0)
            bootstrap = [sys.executable, "-B", ROOT / "bin/verify-release.py",
                         root, "v1.2.3", digest]
            subprocess.run(bootstrap, check=True, capture_output=True)
            for bad in ("0" * 64, "", "sha1:no"):
                self.assertNotEqual(subprocess.run(bootstrap[:-1] + [bad], capture_output=True).returncode, 0)
            env["GITHUB_SHA"] = "different"
            self.assertNotEqual(verify(), 0)
            env["GITHUB_SHA"] = "fixture"
            with archive.open("ab") as stream:
                stream.write(b"changed")
            self.assertNotEqual(verify(), 0)
            self.assertNotEqual(subprocess.run(bootstrap, capture_output=True).returncode, 0)

    def test_inventory(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            for path in ROOT.glob("*/[jc]s*/vendor/*"):
                target = root / path.relative_to(ROOT)
                target.parent.mkdir(parents=True, exist_ok=True)
                shutil.copy(path, target)
            def valid():
                return subprocess.run([sys.executable, ROOT / "bin/components.py"], cwd=root,
                                      capture_output=True).returncode == 0
            self.assertTrue(valid())
            asset = root / "public/js/vendor/qrcode.min.js"
            asset.with_suffix(".extra").touch()
            self.assertFalse(valid())
            asset.with_suffix(".extra").unlink()
            asset.write_bytes(b"changed")
            self.assertFalse(valid())
            asset.unlink()
            self.assertFalse(valid())


if __name__ == "__main__":
    unittest.main()
