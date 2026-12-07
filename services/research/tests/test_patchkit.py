"""The hand-off tool must never lose the assistant's work or leak a secret (ADR-0002)."""
import importlib.util
import pathlib
import shutil
import tempfile
import unittest
import zipfile

ROOT = pathlib.Path(__file__).resolve().parents[3]
spec = importlib.util.spec_from_file_location("patchkit", ROOT / "scripts/patchkit.py")
patchkit = importlib.util.module_from_spec(spec)
spec.loader.exec_module(patchkit)


class PatchkitTest(unittest.TestCase):
    def setUp(self):
        self.tmp = pathlib.Path(tempfile.mkdtemp())
        self.lead = self.tmp / "lead/meme-os"
        for rel, text in {"a.txt": "a1", "b.txt": "b1", "dir/c.txt": "c1", "gone.txt": "x"}.items():
            (self.lead / rel).parent.mkdir(parents=True, exist_ok=True)
            (self.lead / rel).write_text(text)
        self.assertEqual(patchkit.main(["full", "--version", "0.1.0", "--date", "D"], root=self.lead), 0)
        self.base = self.tmp / "lead/meme-os-v0.1.0-full-D.zip"
        self.asst = self.tmp / "asst/meme-os"
        with zipfile.ZipFile(self.base) as z:
            z.extractall(self.tmp / "asst")
        # lead's next iteration
        (self.lead / "a.txt").write_text("a2")
        (self.lead / "b.txt").write_text("b2")
        (self.lead / "new.txt").write_text("n")
        (self.lead / "gone.txt").unlink()
        self.assertEqual(patchkit.main(["build", "--id", "002", "--base", str(self.base), "--date", "D"], root=self.lead), 0)
        self.patch = self.tmp / "lead/meme-os-patch-002-D.zip"

    def tearDown(self):
        shutil.rmtree(self.tmp)

    def test_patch_contains_only_changes(self):
        with zipfile.ZipFile(self.patch) as z:
            self.assertEqual(sorted(z.namelist()), ["meme-os/a.txt", "meme-os/b.txt", "meme-os/docs/process/patches/PATCH-002.json", "meme-os/new.txt"])

    def test_clean_apply(self):
        self.assertEqual(patchkit.main(["apply", str(self.patch)], root=self.asst), 0)
        self.assertEqual([(self.asst / f).read_text() for f in ("a.txt", "b.txt", "new.txt", "dir/c.txt")], ["a2", "b2", "n", "c1"])
        self.assertFalse((self.asst / "gone.txt").exists())
        self.assertEqual(patchkit.main(["apply", str(self.patch)], root=self.asst), 0, "applying twice is a no-op")

    def test_local_work_is_never_overwritten(self):
        (self.asst / "a.txt").write_text("assistant fix")
        (self.asst / "gone.txt").write_text("assistant edit")
        self.assertEqual(patchkit.main(["apply", str(self.patch)], root=self.asst), 2)
        self.assertEqual((self.asst / "a.txt").read_text(), "assistant fix")
        self.assertEqual((self.asst / "a.txt.incoming-002").read_text(), "a2")
        self.assertEqual((self.asst / "b.txt").read_text(), "b2", "untouched files are still updated")
        self.assertTrue((self.asst / "gone.txt").exists())
        self.assertEqual(patchkit.main(["return", "--id", "002", "--date", "D"], root=self.asst), 2, "cannot return with unresolved conflicts")

    def test_dry_run_changes_nothing(self):
        self.assertEqual(patchkit.main(["apply", str(self.patch), "--dry-run"], root=self.asst), 0)
        self.assertEqual((self.asst / "a.txt").read_text(), "a1")
        self.assertFalse((self.asst / "new.txt").exists())

    def test_return_archive_never_contains_secrets_or_build_output(self):
        for rel in (".env", "apps/web/.env", "keys/dev-keypair.json", "id.json", "x.pem", "vendor/v.php", "node_modules/m.js",
                    "services/rust/target/t", "apps/web/storage/logs/l.log", "secrets/s.txt"):
            (self.asst / rel).parent.mkdir(parents=True, exist_ok=True)
            (self.asst / rel).write_text("SECRET")
        (self.asst / ".env.example").write_text("ok")
        self.assertEqual(patchkit.main(["return", "--id", "001", "--date", "D"], root=self.asst), 0)
        with zipfile.ZipFile(self.tmp / "asst/meme-os-return-001-D.zip") as z:
            names = z.namelist()
            self.assertIn("meme-os/.env.example", names)
            self.assertIn("meme-os/reports/return-meta.txt", names)
            self.assertFalse([n for n in names if b"SECRET" in z.read(n)])


if __name__ == "__main__":
    unittest.main()
