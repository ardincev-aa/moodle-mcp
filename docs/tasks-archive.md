# Архив завершённых шагов `TASKS.md`

Сюда переносятся выполненные (`[x]`) шаги при перезаписи `TASKS.md` (`/plan-tasks`), чтобы прогресс не терялся (`.clinerules/db-and-workflow.md` §15). Формат: дата → краткий итог шага (без кусков кода).

<!-- append-only: новые записи сверху -->

## 2026-12-13 → релиз v0.4.3 (#33, #34)

- **Шаг 1 (#33, PHP):** `find_or_create_category::execute()` — двухпроходный поиск категорий (точное совпадение имени → ключ `category_name_key()`); хелпер `category_name_key()` = `core_text::strtolower(trim(str_replace(NBSP, ' ', $name)))`.
- **Шаг 2 (#33, PHP):** PHPUnit `test_find_or_create_category_collation_equivalence()` — регистр, `PAD SPACE`, `U+00A0` эквивалентны, пунктуация и внутренние пробелы значимы.
- **Шаг 3 (#34, PHP):** `create_quiz::update_quiz()` — применение `$maxgrade` через `\mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->update_quiz_maximum_grade()` после `recompute_quiz_sumgrades()`.
- **Шаг 4 (#34, PHP):** PHPUnit `test_populate_course_quiz_replace_applies_maxgrade()` — `quiz.grade` и `grade_items.grademax` следуют `maxgrade` в режиме `replace`, `cmid` сохраняется.
- **Шаг 5 (Docs):** `moodle-api-notes.md` — коллационные факты MySQL 8.4 и `update_quiz_maximum_grade`; `NOTES.md` сброшен к шаблону.
- **Релиз v0.4.3 (Docs):** версии `2026121301`/`0.4.3` (`version.php`, `pyproject.toml`, `__init__.py`, `uv.lock`), CHANGELOG/README/ARCHITECTURE; гейты dev (PostgreSQL 17) и staging (MySQL 8.4) — `OK (67 tests, 508 assertions)` оба; Python — `ruff` ок, `pytest` 108 passed.
- **W1 (Docs, коммит 3e59741):** команды запуска PHPUnit в `AGENTS.md`, `.clinerules/db-and-workflow.md` §4 и воркфлоу приведены к `--testsuite local_mcp_testsuite` (dev и staging).
