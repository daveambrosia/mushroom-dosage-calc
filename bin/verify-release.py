"""Offline bootstrap verification. Use an independently trusted checkout and PEM."""
import argparse
from pathlib import Path
import hashlib
import re
import subprocess
import tempfile
from zipfile import ZipFile

import release


def verify(directory, tag, public_key):
    if not re.fullmatch(r"v(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){2}", tag):
        raise ValueError("Expected a reviewed tag in vX.Y.Z form")
    name = f"{release.SLUG}-{tag}.zip"
    archive = directory / name
    signature = directory / (name + ".sig")
    if signature.stat().st_size != 64 or not 0 < archive.stat().st_size <= 8 * 1024 ** 2:
        raise ValueError("Unexpected signature or ZIP size")
    digest = hashlib.sha256(archive.read_bytes()).hexdigest()
    message = f"daveambrosia/mushroom-dosage-calc\n{tag}\n{name}\n{digest}\n"
    with tempfile.TemporaryDirectory() as tmp:
        text = Path(tmp) / "identity"
        text.write_bytes(message.encode("ascii"))
        subprocess.run(["openssl", "pkeyutl", "-verify", "-rawin", "-pubin", "-inkey",
                        public_key, "-in", text, "-sigfile", signature], check=True)
    release.verify(archive)
    with ZipFile(archive) as package:
        main = package.read(f"{release.SLUG}/{release.SLUG}.php").decode()
        if f"define( 'ADC_VERSION', '{tag[1:]}' );" not in main.splitlines():
            raise ValueError("Version mismatch in signed plugin")
    print(f"Verified {name}  SHA-256 {digest}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("directory", type=Path)
    parser.add_argument("tag")
    parser.add_argument("public_key", type=Path)
    args = parser.parse_args()
    verify(args.directory, args.tag, args.public_key)
