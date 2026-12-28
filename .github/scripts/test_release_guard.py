"""Release guard regression tests; all refs are in a disposable local Git repo."""

import subprocess
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import release_guard as guard


class ReleaseGuardTest(unittest.TestCase):
    def test_ci_requires_exact_successful_main_push(self) -> None:
        sha = "a" * 40
        green = {"head_sha": sha, "head_branch": "main", "event": "push",
                 "status": "completed", "conclusion": "success"}
        guard.require_ci([green], sha)
        with self.assertRaises(ValueError):
            guard.require_ci([], sha)
        for key, value in (("head_sha", "b" * 40), ("head_branch", "feature"),
                           ("event", "pull_request"), ("status", "in_progress"),
                           ("conclusion", "failure")):
            with self.subTest(key=key), self.assertRaises(ValueError):
                guard.require_ci([{**green, key: value}], sha)

    def test_invalid_tag_and_sha(self) -> None:
        for tag in ("main", "refs/tags/v1.2.3", "v1.2.3/x", "v1.2.3;echo test"):
            with self.subTest(tag=tag), self.assertRaises(ValueError):
                guard.validate_tag(tag)
        with self.assertRaises(ValueError):
            guard.validate_sha("abc")

    def test_component_versions(self) -> None:
        with patch("check_versions.read_pyproject_version", return_value="0.12.0"):
            with patch("check_versions.read_plugin_release", return_value="0.12.0"):
                self.assertEqual(guard.version_tag(), "v0.12.0")
            with patch("check_versions.read_plugin_release", return_value="0.11.0"):
                with self.assertRaises(ValueError):
                    guard.version_tag()

    def test_tag_move_and_annotated_tag(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            repo = Path(directory)
            def git(*args: str) -> str:
                return subprocess.run(
                    ["git", "-C", str(repo), *args], check=True,
                    capture_output=True, text=True,
                ).stdout.strip()

            git("init", "-q")
            git("config", "user.email", "release-test@example.invalid")
            git("config", "user.name", "Release guard test")
            git("commit", "--allow-empty", "-qm", "A")
            a = git("rev-parse", "HEAD")
            git("tag", "v1.2.3")
            git("tag", "-am", "annotated", "v1.2.4")
            guard.require_tag(str(repo), "v1.2.3", a)
            guard.require_tag(str(repo), "v1.2.4", a)
            git("commit", "--allow-empty", "-qm", "B")
            git("tag", "-f", "v1.2.3")
            with self.assertRaises(ValueError):
                guard.require_tag(str(repo), "v1.2.3", a)
            git("tag", "-d", "v1.2.4")
            with self.assertRaises(subprocess.CalledProcessError):
                guard.require_tag(str(repo), "v1.2.4", a)


if __name__ == "__main__":
    unittest.main()
