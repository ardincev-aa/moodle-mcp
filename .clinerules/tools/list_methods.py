#!/usr/bin/env python3
"""Печать списка полных имён функций/методов (с областью видимости) в PHP/Python.

Используется для сверки структурной целостности до/после правки
(см. `.clinerules/db-and-workflow.md` §13). Ловит дублирование и
исчезновение методов — типичные сбои локальных моделей при перезаписи.

Использование:
    python3 .clinerules/tools/list_methods.py <путь-к-файлу.php|.py>

Семантика имени (важно для multi-class файлов):
- PHP: `Класс::метод` для методов, голое имя — для функций вне класса.
- Python: `Класс.метод` / `Внешний.Внутренний.метод`, голое имя — для функций модуля.
Дубль = одинаковое ПОЛНОЕ имя в одной области (две `__init__` в разных классах —
не дубль; две одноимённые функции модуля — дубль).

Печатает по одному полному имени на строку в порядке исходника. При дубле —
печатает `DUPLICATES: <полное-имя>` в stderr и выходит с кодом 1.
"""

from __future__ import annotations

import ast
import re
import sys
from pathlib import Path

# PHP: объявление класса/интерфейса/трейта/энума и объявление функции.
PHP_CLASS_RE = re.compile(
    r"\b(?:final\s+|abstract\s+|readonly\s+)*"
    r"(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)"
)
PHP_FUNC_RE = re.compile(r"\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(")


def php_methods(source: str) -> list[str]:
    """Полные имена функций PHP в порядке появления.

    Эвристика области: метод относится к ближайшему объявлению `class/interface/
    trait/enum`, предшествующему функции в тексте (PHP не поддерживает вложенные
    классы, поэтому для типичного «один класс на файл» и для последовательных
    классов это корректно). Функции до первого класса — модульного уровня.
    Анонимные функции не попадают.
    """
    events: list[tuple[int, int, str]] = []
    for match in PHP_CLASS_RE.finditer(source):
        events.append((match.start(), 0, match.group(1)))
    for match in PHP_FUNC_RE.finditer(source):
        events.append((match.start(), 1, match.group(1)))
    events.sort(key=lambda item: item[0])

    qualified: list[str] = []
    current_class = ""
    for _pos, kind, name in events:
        if kind == 0:
            current_class = name
        else:
            qualified.append(f"{current_class}::{name}" if current_class else name)
    return qualified


def python_methods(source: str) -> list[str]:
    """Полные имена функций/методов Python (через цепочку классов и функций).

    Область видимости = цепочка классов и вложенных функций-обёрток. Поэтому
    одноимённые вложенные хелперы в разных тестах (`test_a.handler` против
    `test_b.handler`) — не дубли; модульные функции дают голое имя.
    """
    tree = ast.parse(source)
    names: list[str] = []

    class _Collector(ast.NodeVisitor):
        def __init__(self) -> None:
            self.scope: list[str] = []

        def visit_ClassDef(self, node: ast.ClassDef) -> None:
            self.scope.append(node.name)
            self.generic_visit(node)
            self.scope.pop()

        def _record(self, name: str) -> None:
            names.append(".".join([*self.scope, name]))

        def _record_and_descend(self, node: ast.AST, name: str) -> None:
            self._record(name)
            self.scope.append(name)
            self.generic_visit(node)
            self.scope.pop()

        def visit_FunctionDef(self, node: ast.FunctionDef) -> None:
            self._record_and_descend(node, node.name)

        def visit_AsyncFunctionDef(self, node: ast.AsyncFunctionDef) -> None:
            self._record_and_descend(node, node.name)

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
