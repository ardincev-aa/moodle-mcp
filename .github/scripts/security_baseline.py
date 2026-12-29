#!/usr/bin/env python3
"""Запуск security baseline без вывода исходников и секретов в логи CI."""
import argparse
import collections
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[2]
TIMEOUT = 300


def run(command, cwd, log):
    # Не выводим stderr/stdout сканера: они могут содержать секреты и исходники.
    with log.open("wb") as stream:
        try:
            return subprocess.run(
                command, cwd=cwd, stdout=stream, stderr=subprocess.STDOUT,
                timeout=TIMEOUT, check=False,
            ).returncode
        except subprocess.TimeoutExpired:
            return 124
        except OSError:
            return 127


def read_report(path):
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return None


def summarize(name, rc, data):
    result = {"tool": name, "exit": rc, "status": "BLOCKED"}
    if name == "semgrep":
        if rc != 0 or not isinstance(data, dict):
            return result
        findings = data.get("results")
        errors = data.get("errors")
        paths = data.get("paths")
        scanned = paths.get("scanned") if isinstance(paths, dict) else None
        if not all(isinstance(v, list) for v in (findings, errors, scanned)):
            return result
        result.update(
            scanned=len(scanned), errors=len(errors), findings=len(findings),
            severity=dict(collections.Counter(
                f.get("extra", {}).get("severity", "UNKNOWN") for f in findings
            )),
        )
        result["locations"] = [
            {"rule": f.get("check_id"), "file": f.get("path"),
             "line": f.get("start", {}).get("line")}
            for f in findings[:20]
        ]
        if errors or not scanned:
            return result
    elif name == "gitleaks":
        if rc not in (0, 10) or not isinstance(data, list):
            return result
        result.update(findings=len(data), rules=dict(collections.Counter(
            f.get("RuleID", "UNKNOWN") for f in data
        )))
        if (rc == 10) != bool(data):
            return result
    elif name == "pip-audit":
        if rc not in (0, 1) or (rc == 1 and data is None):
            return dict(result, code="AUDIT_FAILED")
        result["code"] = "INVALID_REPORT"
        if not isinstance(data, dict):
            return result
        deps = data.get("dependencies")
        if not isinstance(deps, list) or not deps:
            return result
        for dep in deps:
            if not isinstance(dep, dict):
                return result
            if "skip_reason" in dep:
                continue
            if not all(isinstance(dep.get(k), str) and dep[k] for k in ("name", "version")):
                return result
            if not isinstance(dep.get("vulns"), list) or any(
                not isinstance(v, dict) or not isinstance(v.get("id"), str) or not v["id"]
                for v in dep["vulns"]
            ):
                return result
        findings = [
            {"package": d.get("name"), "version": d.get("version"),
             "id": v.get("id"), "fix_versions": v.get("fix_versions", [])}
            for d in deps if "skip_reason" not in d for v in d.get("vulns", [])
        ]
        skipped = sum("skip_reason" in d for d in deps)
        result.update(dependencies=len(deps), skipped=skipped,
                      findings=len(findings), vulnerabilities=findings[:20])
        if skipped:
            return dict(result, code="INCOMPLETE_AUDIT")
        if (rc == 1) != bool(findings):
            return dict(result, code="EXIT_MISMATCH")
        del result["code"]
    else:
        return result
    result["status"] = "FINDINGS" if result["findings"] else "NO_FINDINGS"
    return result


def public_summary(summary):
    # Публичный CI: только агрегаты, без путей, правил, CVE и имен пакетов.
    fields = ("tool", "exit", "status", "scanned", "errors", "findings",
              "dependencies", "skipped")
    codes = ("EXPORT_FAILED", "AUDIT_FAILED", "INVALID_REPORT",
             "INCOMPLETE_AUDIT", "EXIT_MISMATCH")
    results = []
    for result in summary["results"]:
        row = {k: result[k] for k in fields if k in result}
        if result.get("code") in codes:
            row["code"] = result["code"]
        results.append(row)
    return {"commit": summary["commit"], "scope": summary["scope"], "results": results}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--staged", action="store_true",
                        help="Только Gitleaks по staged diff; findings блокируют коммит")
    parser.add_argument("--public-summary", action="store_true",
                        help="Только агрегаты в stdout; подробная сводка остаётся локально")
    args = parser.parse_args()
    public = args.public_summary or os.environ.get("GITHUB_ACTIONS") == "true"

    os.umask(0o077)
    base = Path.home() / ".local/state/moodle-mcp/security"
    base.mkdir(parents=True, exist_ok=True)
    out = Path(tempfile.mkdtemp(prefix="run.", dir=base))
    print(f"Local reports: {out}", flush=True)
    try:
        commit = subprocess.check_output(
            ["git", "rev-parse", "HEAD"], cwd=ROOT, text=True,
            stderr=subprocess.DEVNULL, timeout=10,
        ).strip()
        dirty = bool(subprocess.check_output(
            ["git", "status", "--porcelain"], cwd=ROOT, text=True,
            stderr=subprocess.DEVNULL, timeout=10,
        ).strip())
        shallow = subprocess.check_output(
            ["git", "rev-parse", "--is-shallow-repository"], cwd=ROOT, text=True,
            stderr=subprocess.DEVNULL, timeout=10,
        ).strip() == "true"
    except (OSError, subprocess.SubprocessError):
        print("BLOCKED: Git metadata unavailable")
        return 2

    results = []
    if not args.staged:
        rc = run([
            "semgrep", "scan", "--config", "p/python", "--config", "p/php",
            "--config", "p/security-audit", "--metrics=off",
            "--exclude", "tests", "--exclude", ".env*",
            "--json", "--output", str(out / "semgrep.json"),
            "mcp-server/src", "moodle-code/public/local/mcp",
        ], ROOT, out / "semgrep.log")
        results.append(summarize("semgrep", rc, read_report(out / "semgrep.json")))

    if shallow and not args.staged:
        results.append({"tool": "gitleaks", "status": "BLOCKED", "reason": "shallow clone"})
    else:
        rc = run([
            "gitleaks", "git", "--staged" if args.staged else "--log-opts=HEAD",
            "--redact=100", "--no-banner", "--exit-code=10", "--report-format=json",
            "--report-path", str(out / "gitleaks.json"), ".",
        ], ROOT, out / "gitleaks.log")
        results.append(summarize("gitleaks", rc, read_report(out / "gitleaks.json")))

    if not args.staged:
        rc = run([
            "uv", "export", "--locked", "--no-dev", "--no-emit-project",
            "--no-hashes", "--output-file", str(out / "requirements.txt"),
        ], ROOT / "mcp-server", out / "uv-export.log")
        if rc == 0:
            rc = run([
                "pip-audit", "-r", str(out / "requirements.txt"), "--no-deps",
                "--disable-pip", "--format", "json", "--output", str(out / "pip-audit.json"),
            ], ROOT, out / "pip-audit.log")
            results.append(summarize("pip-audit", rc, read_report(out / "pip-audit.json")))
        else:
            results.append({"tool": "uv-export", "status": "BLOCKED",
                            "code": "EXPORT_FAILED", "exit": rc})

    summary = {"commit": commit, "worktree_dirty": dirty,
               "scope": "staged" if args.staged else "baseline",
               "results": results}
    # Только поля allowlist, без сообщений сканеров, Secret/Match и code snippets.
    output = json.dumps(summary, ensure_ascii=False, indent=2)
    (out / "summary.json").write_text(output + "\n", encoding="utf-8")
    print(json.dumps(public_summary(summary), ensure_ascii=False, indent=2) if public else output)
    if any(r["status"] == "BLOCKED" for r in results):
        return 2
    if args.staged and any(r["status"] == "FINDINGS" for r in results):
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
