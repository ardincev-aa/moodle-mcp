"""Public diagnostics must never include scanner payloads."""

import json
import runpy
from pathlib import Path

SCRIPT = Path(__file__).resolve().parents[2] / ".github/scripts/security_baseline.py"
baseline = runpy.run_path(str(SCRIPT))
SECRET = "private-test-marker"


def public(row):
    summary = {"commit": "abc", "scope": "baseline", "results": [row]}
    output = baseline["public_summary"](summary)
    assert SECRET not in json.dumps(output)
    return output["results"][0]


def audit(rc, data):
    return public(baseline["summarize"]("pip-audit", rc, data))


def test_blocked_reports():
    for rc, report, code in (
        (127, None, "AUDIT_FAILED"),
        (1, None, "AUDIT_FAILED"),
        (0, {}, "INVALID_REPORT"),
        (0, {"dependencies": [None]}, "INVALID_REPORT"),
        (0, {"dependencies": [{"name": SECRET, "version": "1"}]}, "INVALID_REPORT"),
        (0, {"dependencies": [{"skip_reason": SECRET}]}, "INCOMPLETE_AUDIT"),
    ):
        row = audit(rc, report)
        assert row["status"] == "BLOCKED"
        assert row["code"] == code


def test_audit_results():
    dep = {"name": SECRET, "version": "1", "vulns": []}
    report = {"dependencies": [dep]}
    assert audit(0, report)["status"] == "NO_FINDINGS"
    assert audit(1, report)["code"] == "EXIT_MISMATCH"
    dep["vulns"] = [{"id": SECRET}]
    assert audit(1, report)["status"] == "FINDINGS"
    assert audit(0, report)["code"] == "EXIT_MISMATCH"
    dep["vulns"] = [None]
    assert audit(1, report)["code"] == "INVALID_REPORT"


def test_export_and_unknown_codes():
    row = {"tool": "uv-export", "status": "BLOCKED", "exit": 1, "reason": SECRET}
    assert public(dict(row, code="EXPORT_FAILED"))["code"] == "EXPORT_FAILED"
    assert "code" not in public(dict(row, code=SECRET))
