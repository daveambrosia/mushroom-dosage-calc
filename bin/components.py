"""Check every shipped vendor file. Network access only with --audit."""
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import tempfile

inventory = json.loads(Path(__file__).with_suffix(".json").read_text())
expected = {path: item["sha256"] for path, item in inventory["assets"].items()}
expected["public/js/vendor/LICENSE"] = inventory["notice"]
actual = {str(p): hashlib.sha256(p.read_bytes()).hexdigest()
          for base in ("admin", "public") for p in Path(base).rglob("vendor/**/*")
          if p.is_file() and not p.is_symlink()}
if actual != expected:
    sys.exit("Changed, unlisted or missing vendor files")
manifest = Path(__file__).with_name("release-files.txt").read_text().splitlines()
if set(expected) != {path for path in manifest if "/vendor/" in path}:
    sys.exit("Vendor manifest mismatch")
if "--audit" in sys.argv:
    deps = {}
    for item in inventory["assets"].values():
        deps[item["package"]] = item["version"]
        deps.update(item["embedded"])
    with tempfile.TemporaryDirectory() as tmp:
        Path(tmp, "package.json").write_text(json.dumps({"private": True, "dependencies": deps}))
        subprocess.run(["npm", "install", "--package-lock-only", "--ignore-scripts", "--no-audit"],
                       cwd=tmp, check=True)
        subprocess.run(["npm", "audit", "--ignore-scripts"], cwd=tmp, check=True)
