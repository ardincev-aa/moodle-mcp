# Текущий план: Гигиена phpcs 0/0, NIT и финализация v0.8.0 (Issue #48)
**Issue:** #48

> Контекст: `phpcs --standard=moodle` → 72 errors / 83 warnings (16 файлов). Цель — 0/0.
> Уже закрыто ранее: NIT 2 (мёртвые обёртки), NIT 6 (`find_courses` visible), W14 Python-тесты `find_courses`.
> Правило: `error_log()` → `debugging($msg, DEBUG_DEVELOPER)` (паттерн уже в `book_helper.php:85`).
> `MOODLE_INTERNAL` — удалить проверку из 7 автозагружаемых class-файлов (ядро `cm_info.php` без проверки).

- [x] **Шаг 1:** `lang/en/local_mcp.php` — файловый docblock + алфавитная сортировка ключей
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/lang/en/local_mcp.php` (112 строк)
  - **Точка правки:** файл целиком; строки 1–112 (docblock в 17–22; `$string[...]` 19–112)
  - **Строк изменяется:** ~38 (перестановка ~35 ключей + docblock из 3 строк)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** добавить `/** @package local_mcp @copyright 2026 @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later */`; отсортировать ключи `$string` строго по алфавиту (`Moodle.Strings.LangStringOrder`), убрать «Unexpected comment»-строки-разделители, мешающие автофиксу. `lang/ru/` отсутствует — выравнивать нечего.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle phpcs --standard=moodle public/local/mcp/lang/en/local_mcp.php` → 0/0

- [x] **Шаг 2:** `content_helper.php` — error_log, CASE-блоки, inline-комменты, NIT 4
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/content_helper.php` (364 строки)
  - **Точка правки:** `content_helper` — строки 21 (NIT 4), 205 (error_log), 240/250/339 (комменты), 304/321 (CASE)
  - **Строк изменяется:** ~12
  - **Модель:** local
  - **Риск:** medium (NIT 4 — перенос `require_once`)
  - **Контракт:** `error_log(...)` → `debugging(..., DEBUG_DEVELOPER)`; `case X: { ... }` → `case X:` без фигурных скобок; inline-комменты с заглавной буквы. **NIT 4:** `require_once($CFG->libdir . '/weblib.php')` (строка 21, уровень файла) перенести внутрь метода, использующего `html_to_text()`/`html_to_clean_text()` (искать по вызовам этих функций в классе).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `php -l` → `phpcbf --standard=moodle` → `phpcs --standard=moodle public/local/mcp/classes/content_helper.php` → 0/0

- [ ] **Шаг 3:** `create_quiz.php` — error_log, docblock, @param, inline-комменты
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/create_quiz.php` (594 строки)
  - **Точка правки:** `create_quiz` — строки 119/136 (docblock execute_parameters/execute_returns), 155/325 (@param), 193–494 (15× error_log), 236–484 (inline-комменты), 389 (закомм. код)
  - **Строк изменяется:** ~31
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `error_log(...)` → `debugging(..., DEBUG_DEVELOPER)`; в docblock `execute_parameters()`/`execute_returns()` добавить one-line описание; `@param array<int,int> $questionids` → тип привести к объявленному `array` (или убрать generic); inline-комменты с заглавной и точкой; удалить/раскомментировать блок на 389.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `php -l` → `phpcbf` → `phpcs --standard=moodle public/local/mcp/classes/external/create_quiz.php` → 0/0

- [ ] **Шаг 4:** `import_xml.php` — error_log, docblock, длинные строки, комменты, NIT 5
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/import_xml.php` (629 строк)
  - **Точка правки:** `import_xml` — строки 47/61 (docblock), 117–161 (7× error_log), 201–204 (NIT 5), 230/322 (длинные строки), 238–243/349 (комменты)
  - **Строк изменяется:** ~17
  - **Модель:** local
  - **Риск:** medium (NIT 5 — надёжность DOM)
  - **Контракт:** `error_log(...)` → `debugging(..., DEBUG_DEVELOPER)`; docblock + one-line; строки >132 перенести. **NIT 5:** `$root->removeChild($catnode)` (204) → `$catnode->parentNode->removeChild($catnode)` (вложенный `<question type="category">` не кидает `DOMException`).
  - **Ядро к проверке (`search_moodle_core`):** нет (DOMDocument — PHP core)
  - **Зависимости:** нет
  - **Проверка:** `php -l` → `phpcbf` → `phpcs --standard=moodle public/local/mcp/classes/external/import_xml.php` → 0/0; `phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 5:** `populate_course.php` — error_log, docblock, @param, комменты
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (1109 строк)
  - **Точка правки:** `populate_course` — строки 57/143 (docblock), 131 (длинная строка), 181–1021 (18× error_log), 785/966 (комменты), 858/1094 (недостающие @param), 1088 (@param)
  - **Строк изменяется:** ~26
  - **Модель:** local
  - **Риск:** low (точечные правки, не структурные)
  - **Контракт:** `error_log(...)` → `debugging(..., DEBUG_DEVELOPER)`; docblock + one-line; `@param array<int,int> $orderedcmids` → `array`; добавить недостающие `@param` в методах на 858 и 1094; строку 131 перенести. Мёртвые обёртки NIT 2 уже удалены (`a554aa8`) — **не** трогать живые `update_module`/`reorder_section_modules`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `php -l` → `phpcbf` → `phpcs --standard=moodle public/local/mcp/classes/external/populate_course.php` → 0/0; `phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 6:** малые external-файлы — error_log, docblock, MOODLE_INTERNAL
  - **Слой:** PHP
  - **Файлы:** `classes/external/ensure_course.php` (327), `classes/external/find_or_create_category.php` (325), `classes/external/delete_empty_sections.php` (244), `classes/external/upload_draft_file.php` (198)
  - **Точка правки:** `ensure_course` (60/84 docblock, 182/232/252/261 error_log); `find_or_create_category` (53/66 docblock, 165/182/191 error_log); `delete_empty_sections` (36 MOODLE_INTERNAL, 119/135/189 error_log); `upload_draft_file` (35 MOODLE_INTERNAL, 163 error_log)
  - **Строк изменяется:** ~20
  - **Модель:** [CLOUD] (4 связанных файла)
  - **Риск:** low
  - **Контракт:** `error_log(...)` → `debugging(..., DEBUG_DEVELOPER)`; docblock + one-line; удалить `defined('MOODLE_INTERNAL') || die();` (автозагружаемые class-файлы, паритет с ядром).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `php -l` по 4 файлам → `phpcbf` → `phpcs --standard=moodle` по 4 файлам → 0/0; `phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 7:** warning-only файлы + NIT 1 + NIT 3
  - **Слой:** PHP
  - **Файлы:** `classes/external/get_module_content.php` (743), `classes/external/find_courses.php` (330), `classes/external/get_course_structure.php` (544), `db/services.php` (154), `classes/privacy/provider.php` (40), `classes/external/populate/{assign,book,quiz}_helper.php` (79/187/167); тест `tests/populate_course_test.php`
  - **Точка правки:** inline-комменты/длинные строки/закомм. код (`get_module_content` 172–680; `db/services.php` 63/103); `find_courses` (38 MOODLE_INTERNAL, 222 коммент); `privacy/provider.php` (21); helpers (19 MOODLE_INTERNAL ×3); **NIT 1:** `get_course_structure::execute()` (151) — `$includingsystem` → `$includesystem` (паритет с `include_system`); **NIT 3:** `populate\book_helper::add_book_chapters()` (42–90) — добавить `\mod_book\event\chapter_created::create()` (зеркало `sync_book_chapters()`)
  - **Строк изменяется:** ~35
  - **Модель:** [CLOUD] (≥3 файлов + событийная правка)
  - **Риск:** medium (NIT 3 — поведение событий)
  - **Контракт:** `error_log` нет; только warning-чистка (комменты с заглавной/точкой, перенос длинных строк, удалить закомм. код, удалить `defined('MOODLE_INTERNAL')`). **NIT 3:** после `$DB->insert_record('book_chapters', ...)` сгенерировать событие с контекстом `context_module` (паттерн скопировать из `sync_book_chapters()` в том же файле); добавить PHPUnit-тест (по образцу `test_populate_course_book_replace_syncs_chapters_and_events`).
  - **Ядро к проверке (`search_moodle_core`):** `\mod_book\event\chapter_created` (1 RAG-вызов; уже используется в `book_helper::sync_book_chapters` — сверить/скопировать)
  - **Зависимости:** нет
  - **Проверка:** `phpcs --standard=moodle` по всем 7 файлам → 0/0; `phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 8:** `ruff format` в mcp-server
  - **Слой:** Python
  - **Файлы:** `mcp-server/` (8 файлов под автоформат; точный список даёт `ruff format --check .`)
  - **Точка правки:** автоформат (без ручных правок)
  - **Строк изменяется:** ~30 (детерминированный автофикс)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `ruff format .` (8 файлов); `ruff check .` должен остаться «All checks passed». Бизнес-логика и схемы не меняются.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run ruff format --check . && uv run pytest`

- [ ] **Шаг 9:** документация — DEPLOYMENT, moodle-api-notes, счётчики/версии
  - **Слой:** Docs
  - **Файлы:** `docs/DEPLOYMENT.md` (334), `.clinerules/moodle-api-notes.md` (120), `README.md`, `docs/ARCHITECTURE.md`, `CHANGELOG.md`
  - **Точка правки:** `DEPLOYMENT.md:14` («FastMCP» → «MCPServer (mcp ≥ 2.3)»); `moodle-api-notes.md:6` (`version=2026121602`, `release='0.8.0'`), `:16` (+`include_system`); README/ARCHITECTURE/CHANGELOG — сверить версию `0.8.0` и при необходимости добавить итоговые гейты (114 tests / 789 assertions / 166 passed)
  - **Строк изменяется:** ~15
  - **Модель:** [CLOUD] (Docs-слой, bookkeeping)
  - **Риск:** low
  - **Контракт:** `moodle-api-notes.md` оставить ≤120 строк; версии в README/ARCHITECTURE/CHANGELOG уже `0.8.0` (только сверка, хардкод-счётчиков нет).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 1–8 (финальные цифры тестов)
  - **Проверка:** `git status --short` (чисто); `wc -l .clinerules/moodle-api-notes.md` (≤120); визуальная сверка версий

Финальный гейт (после всех шагов): `phpcs --standard=moodle public/local/mcp` → 0/0; `phpunit --testsuite local_mcp_testsuite`; `cd mcp-server && uv run ruff check . && uv run pytest`.
