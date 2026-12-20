#!/usr/bin/env python3
"""Сверка версий Python-сервера и PHP-плагина local_mcp.

Сравнивает ``project.version`` из ``mcp-server/pyproject.toml`` с
``$plugin->release`` из ``moodle-code/public/local/mcp/version.php``.
При расхождении завершается с ненулевым кодом выхода.

Запуск: ``python3 .github/scripts/check_versions.py``.
"""

from __future__ import annotations

import re
import sys
import tomllib
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PYPROJECT = ROOT / "mcp-server" / "pyproject.toml"
VERSION_PHP = ROOT / "moodle-code" / "public" / "local" / "mcp" / "version.php"

RELEASE_RE = re.compile(r"^\$plugin->release\s*=\s*'([^']+)'\s*;", re.MULTILINE)


def read_pyproject_version() -> str:
    """Прочитать версию проекта из pyproject.toml."""
    with PYPROJECT.open("rb") as handle:
        data = tomllib.load(handle)
    project = data.get("project")
    if not isinstance(project, dict):
        raise ValueError(f"секция [project] не найдена в {PYPROJECT}")
    version = project.get("version")
    if not isinstance(version, str) or not version.strip():
        raise ValueError(f"project.version не найден в {PYPROJECT}")
    return version.strip()


def read_plugin_release() -> str:
    """Прочитать $plugin->release из version.php плагина local_mcp."""
    text = VERSION_PHP.read_text(encoding="utf-8")
    match = RELEASE_RE.search(text)
    if match is None:
        raise ValueError(f"$plugin->release не найден в {VERSION_PHP}")
    return match.group(1).strip()


def main() -> int:
    """Сверить версии; вернуть 0 при совпадении и 1 при расхождении/ошибке."""
    try:
        py_version = read_pyproject_version()
        plugin_release = read_plugin_release()
    except (OSError, ValueError, tomllib.TOMLDecodeError) as exc:
        print(f"check_versions: {exc}", file=sys.stderr)
        return 1
    if py_version != plugin_release:
        print(
            "check_versions: версии расходятся: "
            f"pyproject.toml={py_version}, version.php={plugin_release}",
            file=sys.stderr,
        )
        return 1
    print(f"check_versions: OK ({py_version})")
    return 0


if __name__ == "__main__":
    sys.exit(main())
