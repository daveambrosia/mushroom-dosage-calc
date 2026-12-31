"""Check the ZIP against a reviewed digest and the matching checkout manifest."""
import argparse
from pathlib import Path
import hashlib
import re
from zipfile import ZipFile

import release


def verify(directory, tag, expected_sha256):
    if not re.fullmatch(r"v(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){2}", tag):
        raise ValueError("Expected a reviewed tag in vX.Y.Z form")
    name = f"{release.SLUG}-{tag}.zip"
    archive = directory / name
    if not 0 < archive.stat().st_size <= 8 * 1024 ** 2:
        raise ValueError("Unexpected ZIP size")
    digest = hashlib.sha256(archive.read_bytes()).hexdigest()
    if digest != expected_sha256:
        raise ValueError("ZIP does not match the expected SHA-256")
    release.verify(archive)
    with ZipFile(archive) as package:
        main = package.read(f"{release.SLUG}/{release.SLUG}.php").decode()
        if f"define( 'ADC_VERSION', '{tag[1:]}' );" not in main.splitlines():
            raise ValueError("Plugin version mismatch")
    print(f"Verified {name}  SHA-256 {digest}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("directory", type=Path)
    parser.add_argument("tag")
    parser.add_argument("expected_sha256", help="Lowercase SHA-256 hex digest from the reviewed build")
    args = parser.parse_args()
    verify(args.directory, args.tag, args.expected_sha256)
