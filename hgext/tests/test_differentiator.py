# This software may be used and distributed according to the terms of the
# GNU General Public License version 2 or any later version.

"""Run the `differentiator` extension in the installed `hg`.

These tests catch Mercurial upgrades that break the template keyword APIs the
extension relies on. The `fakeconduit` extension stands in for `bin/conduit`.
"""

import os
import pathlib
import subprocess
import tempfile
import unittest

TESTS = pathlib.Path(__file__).resolve().parent
EXTENSION = TESTS.parent / "differentiator.py"
FAKE_CONDUIT = TESTS / "fakeconduit.py"
PHABRICATOR_URI = "https://phabricator.test/"
# Matches the local repository in `fakeconduit`.
LOCAL_REPO_ID = 42


class DifferentiatorTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        # The extension takes the repository ID from the directory name.
        self.repo = pathlib.Path(tmp.name) / str(LOCAL_REPO_ID)
        # An empty `HGRCPATH` keeps the image's `.hgrc` from loading its copy
        # of the extension.
        self.env = {
            **os.environ,
            "PHABRICATOR_URI": PHABRICATOR_URI,
            "HGRCPATH": "",
            "HGPLAIN": "1",
            "HGUSER": "test",
        }
        self.hg("init", str(self.repo))

    def hg(self, *args):
        return subprocess.run(
            ["hg", *args],
            env=self.env,
            capture_output=True,
            text=True,
            check=True,
        ).stdout

    def render_description(self, message):
        """Commit `message` and render it through `{desc}`."""
        (self.repo / "file").write_text(message)
        self.hg("commit", "-R", str(self.repo), "-A", "-m", message)
        try:
            return self.hg(
                "--config", f"extensions.differentiator={EXTENSION}",
                "--config", f"extensions.fakeconduit={FAKE_CONDUIT}",
                "-R", str(self.repo),
                "log", "-r", ".", "-T", "{desc}",
            )
        except subprocess.CalledProcessError as e:
            self.fail(e.stderr)

    def test_description_without_revision_is_unchanged(self):
        message = "Bug 1 - Fix a thing"
        self.assertEqual(self.render_description(message), message)

    def test_revision_from_this_repository_is_unchanged(self):
        message = f"Bug 1 - Fix a thing\n\nDifferential Revision: {PHABRICATOR_URI}D1"
        self.assertEqual(self.render_description(message), message)

    def test_revision_from_another_repository_is_rewritten(self):
        message = f"Bug 1 - Fix a thing\n\nDifferential Revision: {PHABRICATOR_URI}D2"
        self.assertEqual(
            self.render_description(message),
            "Bug 1 - Fix a thing\n\n"
            "Original commit seen on OTHER.\n\n"
            f"Differential Revision: {PHABRICATOR_URI}D500000",
        )


if __name__ == "__main__":
    unittest.main()
