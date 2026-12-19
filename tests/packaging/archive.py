"""Exercise the release rules with synthetic files, never local secrets."""
from pathlib import Path
import stat
import sys
import tempfile
import unittest
import warnings
from zipfile import ZipFile, ZipInfo

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "bin"))
import release


class ArchiveTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.source = Path(tmp.name) / "source"
        self.output = Path(tmp.name) / "plugin.zip"
        self.names = release.files()
        for name in self.names:
            path = self.source / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(b"fixture")
            path.chmod(0o644)

    def test_unlisted_files_are_ignored(self):
        for name in [".gitignore", ".env", "dump.sql", "admin/debug.log", ".editor/private"]:
            path = self.source / name
            path.parent.mkdir(exist_ok=True)
            path.touch()
        (self.source / self.names[0]).chmod(0o664)
        (self.source / "link").symlink_to("dump.sql")
        release.build(self.source, self.output)
        with ZipFile(self.output) as archive:
            self.assertEqual(archive.infolist()[0].external_attr >> 16, stat.S_IFREG | 0o644)
            self.assertEqual(archive.namelist(), [f"{release.SLUG}/{n}" for n in self.names])

    def test_invalid_sources_do_not_replace_existing_archive(self):
        self.output.write_bytes(b"previous")
        path = self.source / self.names[0]
        path.unlink()
        for kind in ("missing", "empty", "symlink", "parent symlink"):
            with self.subTest(kind=kind):
                if kind == "empty":
                    path.touch()
                if kind == "symlink":
                    path.unlink()
                    path.symlink_to(self.source / self.names[1])
                if kind == "parent symlink":
                    path.unlink()
                    path.write_bytes(b"fixture")
                    target = path.parent.rename(self.source / "other")
                    path.parent.symlink_to(target, target_is_directory=True)
                with self.assertRaises(ValueError):
                    release.build(self.source, self.output)
                self.assertEqual(self.output.read_bytes(), b"previous")

    def test_reject_modified_archive_before_extraction(self):
        names = [f"{release.SLUG}/{n}" for n in self.names]
        for problem in ("extra", "missing", "duplicate", "unsafe", "link", "empty", "writable"):
            with self.subTest(problem=problem):
                with ZipFile(self.output, "w") as archive:
                    for name in names[1:]:
                        archive.write(self.source / self.names[0], name)
                    if problem != "missing":
                        info = ZipInfo(names[0])
                        mode = stat.S_IFLNK if problem == "link" else stat.S_IFREG
                        info.external_attr = (mode | (0o664 if problem == "writable" else 0o644)) << 16
                        archive.writestr(info, b"" if problem == "empty" else b"fixture")
                    extra = {"extra": ".env", "unsafe": "../outside", "duplicate": names[0]}
                    if problem in extra:
                        with warnings.catch_warnings():
                            warnings.simplefilter("ignore", UserWarning)
                            archive.write(self.source / self.names[0], extra[problem])
                with self.assertRaises(ValueError):
                    release.verify(self.output)


if __name__ == "__main__":
    unittest.main()
