#!/usr/bin/env python3
"""Печать списка имён функций/методов в PHP или Python файле.

Используется для сверки структурной целостности до/после правки
(см. `.clinerules/db-and-workflow.md` §13). Ловит дублирование и
исчезновение методов — типичные сбои локальных моделей при перезаписи.

Использование:
    python3 .clinerules/tools/list_methods.py <путь-к-файлу.php|.py>

PHP сканируется регулярным выражением по `function <name>(`.
Python разбирается модулем `ast` (функции и методы, включая асинхронные).
Печатает по одному имени на строку в порядке исходника. При дубле имени —
печатает `DUPLICATES: <name>` в stderr и выходит с кодом 1.
"""

from __future__ import annotations

import ast
import re
import sys
from pathlib import Path

PHP_FUNC_RE = re.compile(r"\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(")


def php_methods(source: str) -> list[str]:
    """Вернуть имена функций PHP в порядке появления (анонимные не попадают)."""
    return PHP_FUNC_RE.findall(source)


def python_methods(source: str) -> list[str]:
    """Вернуть имена функций и методов Python в порядке исходника."""
    tree = ast.parse(source)
    names: list[str] = []

    class _Collector(ast.NodeVisitor):
        def visit_FunctionDef(self, node: ast.FunctionDef) -> None:
            names.append(node.name)
            self.generic_visit(node)

        def visit_AsyncFunctionDef(self, node: ast.AsyncFunctionDef) -> None:
            names.append(node.name)
            self.generic_visit(node)

    _Collector().visit(tree)
    return names


def main(argv: list[str]) -> int:
    if len(argv) != 2:
        print(
            "Usage: python list_methods.py <path-to-php-or-py-file>",
            file=sys.stderr,
        )
        return 2
    path = Path(argv[1])
    if not path.is_file():
        print(f"File not found: {path}", file=sys.stderr)
        return 2
    source = path.read_text(encoding="utf-8")
    if path.suffix == ".php":
        names = php_methods(source)
    elif path.suffix == ".py":
        names = python_methods(source)
    else:
        print(f"Unsupported extension: {path.suffix}", file=sys.stderr)
        return 2
    seen: set[str] = set()
    duplicates: list[str] = []
    for name in names:
        if name in seen and name not in duplicates:
            duplicates.append(name)
        seen.add(name)
    if duplicates:
        for name in duplicates:
            print(f"DUPLICATES: {name}", file=sys.stderr)
        return 1
    for name in names:
        print(name)
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv))
