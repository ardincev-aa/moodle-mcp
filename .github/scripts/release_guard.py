#!/usr/bin/env python3
"""Fail-closed release checks shared by build, gate and publisher."""

import argparse
import json
import re
import subprocess
import sys

import check_versions

TAG_RE = re.compile(r"v[0-9]+\.[0-9]+\.[0-9]+")
SHA_RE = re.compile(r"[0-9a-f]{40}")


def validate_tag(tag: str) -> str:
    if not TAG_RE.fullmatch(tag):
        raise ValueError("expected release tag vX.Y.Z")
    return tag


def validate_sha(sha: str) -> str:
    if not SHA_RE.fullmatch(sha):
        raise ValueError("expected full commit SHA")
    return sha


def resolve_tag(remote: str, tag: str) -> str:
    ref = "refs/tags/" + validate_tag(tag)
    result = subprocess.run(
        ["git", "ls-remote", "--exit-code", remote, ref, ref + "^{}"],
        check=True, capture_output=True, text=True,
    )
    refs = dict(line.split("\t")[::-1] for line in result.stdout.splitlines())
    if ref not in refs:
        raise ValueError("release tag not found")
    return validate_sha(refs.get(ref + "^{}", refs[ref]))


def require_tag(remote: str, tag: str, sha: str) -> None:
    if resolve_tag(remote, tag) != validate_sha(sha):
        raise ValueError("release tag no longer points to verified commit")


def require_ci(runs: list[dict[str, object]], sha: str) -> None:
    validate_sha(sha)
    if not runs:
        raise ValueError("no main push CI for verified commit")
    run = runs[0]
    expected = {
        "head_sha": sha, "head_branch": "main", "event": "push",
        "status": "completed", "conclusion": "success",
    }
    if any(run.get(key) != value for key, value in expected.items()):
        raise ValueError("latest main push CI for verified commit is not successful")


def check_ci(repository: str, sha: str) -> None:
    validate_sha(sha)
    result = subprocess.run(
        ["gh", "api", "--method", "GET",
         f"repos/{repository}/actions/workflows/ci.yml/runs",
         "-f", f"head_sha={sha}", "-f", "branch=main",
         "-f", "event=push", "-f", "per_page=1"],
        check=True, capture_output=True, text=True,
    )
    require_ci(json.loads(result.stdout)["workflow_runs"], sha)


def version_tag() -> str:
    py_version = check_versions.read_pyproject_version()
    if py_version != check_versions.read_plugin_release():
        raise ValueError("PHP and Python versions disagree")
    return validate_tag("v" + py_version)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    resolve = commands.add_parser("resolve")
    resolve.add_argument("remote")
    resolve.add_argument("tag")
    verify = commands.add_parser("verify-tag")
    verify.add_argument("remote")
    verify.add_argument("tag")
    verify.add_argument("sha")
    ci = commands.add_parser("verify-ci")
    ci.add_argument("repository")
    ci.add_argument("sha")
    version = commands.add_parser("version")
    version.add_argument("--tag")
    args = parser.parse_args()
    try:
        if args.command == "resolve":
            print(resolve_tag(args.remote, args.tag))
        elif args.command == "verify-tag":
            require_tag(args.remote, args.tag, args.sha)
        elif args.command == "verify-ci":
            check_ci(args.repository, args.sha)
        else:
            tag = version_tag()
            if args.tag is not None and validate_tag(args.tag) != tag:
                raise ValueError("release tag and component versions disagree")
            print(tag)
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError) as exc:
        print(f"release guard: {exc}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
