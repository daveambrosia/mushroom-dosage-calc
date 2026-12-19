"""Build a ZIP from the approved runtime paths and validate it before publication."""
import argparse
from pathlib import Path
import stat
import tempfile
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED

ROOT = Path(__file__).resolve().parents[1]
SLUG = "ambrosia-dosage-calculator"


def files():
    paths = Path(__file__).with_name("release-files.txt").read_text().splitlines()
    if not paths or paths != sorted(set(paths)):
        raise ValueError("Expected a sorted, unique release manifest")
    for name in paths:
        if not name or any(p.startswith(".") or not p or "\\" in p for p in name.split("/")):
            raise ValueError(f"Invalid manifest path: {name!r}")
    return paths


def verify(archive):
    expected = {f"{SLUG}/{path}" for path in files()}
    with ZipFile(archive) as package:
        for item in package.infolist():
            if item.orig_filename not in expected:
                raise ValueError(f"Unexpected or duplicate path: {item.orig_filename!r}")
            expected.remove(item.orig_filename)
            if not item.file_size or (item.external_attr >> 16) != (stat.S_IFREG | 0o644):
                raise ValueError(f"Expected nonempty regular file with mode 0644: {item.filename}")
        if expected:
            raise ValueError(f"Missing files: {sorted(expected)}")
        if package.testzip() is not None:
            raise ValueError("ZIP integrity check failed")


def build(source, output):
    # A failed build must leave a previous artifact intact.
    with tempfile.TemporaryDirectory(dir=output.parent) as tmp:
        archive = Path(tmp) / "release.zip"
        with ZipFile(archive, "w", ZIP_DEFLATED) as package:
            for name in files():
                path = source
                for part in name.split("/"):
                    path = path / part
                    if path.is_symlink():
                        raise ValueError(f"Symlink in release path: {path}")
                if not path.is_file() or not path.stat().st_size:
                    raise ValueError(f"Missing or empty runtime file: {name}")
                # Checkout modes vary with the builder's umask.
                info = ZipInfo.from_file(path, f"{SLUG}/{name}")
                info.create_system = 3  # UNIX mode bits, also on non-UNIX builders.
                info.external_attr = (stat.S_IFREG | 0o644) << 16
                package.writestr(info, path.read_bytes(), compress_type=ZIP_DEFLATED)
        verify(archive)
        archive.replace(output)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("archive", type=Path)
    parser.add_argument("--verify", action="store_true")
    args = parser.parse_args()
    if args.verify:
        verify(args.archive)
    else:
        build(ROOT, args.archive)
