# Текущий план: Удаление пустых секций курса (Issue #4)

Задача: добавить WS ``local_mcp_delete_empty_sections`` (удаление пустых секций,
кроме секции 0) и прокинуть его в MCP-сервер двумя путями: отдельный инструмент
``cleanup_empty_sections`` и флаг ``remove_empty_sections`` в ``build_or_update_course``.

Пустая секция = нет ни одного cm в ``modinfo->sections[sectionnum]`` И
``trim(strip_tags(summary)) === ''``. Секция 0 (General) никогда не удаляется.
Обход строго по убыванию номера секции.

Декомпозиция на 8 атомарных шагов, каждый — строго один слой.
Шаги 6–7 — `[CLOUD]` (файл `server.py` > 400 строк + структурная вставка инструмента
и интеграция в оркестратор); остальные шаги — `local`.

## PHP

- [x] **Шаг 1:** Новый WS-класс `delete_empty_sections` + lang-строки.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/delete_empty_sections.php` (новый, ~210 строк); `moodle-code/public/local/mcp/lang/en/local_mcp.php` (+3 строки)
  - **Точка правки:** новый файл целиком; lang — перед `privacy:metadata`.
  - **Строк изменяется:** ~210 (новый файл ≤250)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - Класс `local_mcp\external\delete_empty_sections extends external_api`.
    - `execute_parameters()`: `courseid` (PARAM_INT), `dryrun` (PARAM_BOOL, VALUE_DEFAULT, false).
    - `execute_returns()`: `success` (PARAM_BOOL), `courseid` (PARAM_INT), `deletedcount` (PARAM_INT), `sections` (external_multiple_structure из `section` PARAM_INT + `name` PARAM_TEXT), `warnings` (external_warnings).
    - `execute(int $courseid, bool $dryrun = false): array`:
      1) `validate_parameters`; `get_course($courseid)` в try/catch → `failure('deletedb'|'deletecourseinvalid', ...)`.
      2) `require_once($CFG->dirroot . '/course/lib.php')`; `$context = \context_course::instance($courseid)`; `self::validate_context($context)`; `require_capability('moodle/course:update', $context)`.
      3) `$modinfo = get_fast_modinfo($course)`; `$sectionmodules = $modinfo->get_sections()`; `$sections = $modinfo->get_section_info_all()`.
      4) Сортировка по `->section` DESC (usort `<=>` в PHP).
      5) Для каждой секции с `section > 0`: пустая если `empty($sectionmodules[$sectionnum])` И `trim(strip_tags((string)$section->summary)) === ''`.
      6) `dryrun=true` → только фиксировать кандидата в `sections[]`, `deletedcount` не инкрементировать.
      7) `dryrun=false` → `course_delete_section($course, $section, false)` в try/catch; `=== false` или `\Throwable` → warning `deletesectionfailed` (alphanumeric) + `error_log`, вызов не ронять; успех → `deletedcount++` + запись в `sections[]`.
      8) `name` из `$section->name`, при пустом — `get_section_name($course, $section)`.
    - warning-коды: `deletecourseinvalid`, `deletedb`, `deletesectionfailed` (без `_`).
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [x] **Шаг 2:** Регистрация WS + bump версии.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/db/services.php`; `moodle-code/public/local/mcp/version.php`
  - **Точка правки:** запись `'local_mcp_delete_empty_sections'` в `$functions` (после `local_mcp_populate_course`) и в `$services['mcp']['functions']`; `version.php:10` bump.
  - **Строк изменяется:** ~10
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `classname => \local_mcp\external\delete_empty_sections::class`, `type => 'write'`, `capabilities => ''` (capability проверяется в `execute()` через `require_capability`), `ajax => false`. `$plugin->version = 2026121105;`.
  - **Зависимости:** шаг 1
  - **Проверка:** `php -l` + `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive` + `purge_caches.php` + `php public/admin/tool/phpunit/cli/init.php`

- [ ] **Шаг 3:** PHPUnit-тесты `delete_empty_sections`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/external_test.php` (1930 строк; append-only)
  - **Точка правки:** импорт `delete_empty_sections` (алфавитно после `create_quiz`), `#[CoversClass]` после `populate_course`, тест-методы в конец класса.
  - **Строк изменяется:** ~140 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** сетап `course_create_sections($course->id, 3)` + пустая секция с пустым summary (оставить без имени/сводки); тесты:
    (1) admin → `deletedcount` корректный, `sections[]` содержит удалённые номера/имена, записи реально исчезли из `course_sections`;
    (2) `dryrun=true` → `deletedcount=0`, `sections[]` непуст, секции остались;
    (3) непустая секция (с модулем `label`) не удаляется; (4) секция 0 не удаляется;
    (5) пользователь без `moodle/course:update` → `\required_capability_exception` (`$this->expectException`).
    Вызовы оборачивать `external_api::clean_returnvalue(delete_empty_sections::execute_returns(), ...)`.
  - **Зависимости:** шаг 2
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

## Python

- [ ] **Шаг 4:** Поле `remove_empty_sections` в `CourseSchema`.
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/course_schema.py` (196 строк)
  - **Точка правки:** `CourseSchema` (строки 104–119) — после `sections`.
  - **Строк изменяется:** ~2
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `remove_empty_sections: bool = False`.
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [ ] **Шаг 5:** Клиент `delete_empty_sections()` в `moodle_client.py`.
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py` (652 строки)
  - **Точка правки:** константа `WS_FUNCTION_DELETE_EMPTY_SECTIONS = "local_mcp_delete_empty_sections"` (после строки 26); TypedDict `DeleteEmptySectionsSection`/`DeleteEmptySectionsResult` (после `PopulateCourseResult`, ~228); метод `delete_empty_sections()` (после `populate_course`, ~578).
  - **Строк изменяется:** ~55 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** payload `{"courseid": courseid, "dryrun": dry_run}`; результат `{success, courseid, deletedcount, sections, warnings}`; делегирует `_post_ws(...)` с `failure_detail="Удаление пустых секций не выполнено"`. Аргумент Python `dry_run` → ключ WS `dryrun`.
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [ ] **Шаг 6:** Инструмент `cleanup_empty_sections` в `server.py`.
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/server.py` (1050 строк)
  - **Точка правки:** импорт `DeleteEmptySectionsResult`; `_delete_empty_sections_impl()` после `_create_quiz_impl` (~684); MCP-инструмент `cleanup_empty_sections` в блок инструментов (после `create_quiz`, ~976).
  - **Строк изменяется:** ~70 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** `_delete_empty_sections_impl(settings, course_id, dry_run, *, moodle_transport)` → `validate_config` → `with build_client(...) as client: resolved = _resolve_course_id(client, course_id); data = client.delete_empty_sections(resolved, dry_run=dry_run)`; `MoodleApiError` → `ToolFailure`. Инструмент `cleanup_empty_sections(course_id: int | str, dry_run: bool = False) -> DeleteEmptySectionsResult | ToolFailure` вызывает `_delete_empty_sections_impl(Settings(), course_id, dry_run)`.
  - **Зависимости:** шаг 5
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [ ] **Шаг 7:** Интеграция `remove_empty_sections` в `_build_or_update_course_impl`.
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/server.py` (1050 строк)
  - **Точка правки:** `BuildCourseResult` (строки 109–121) — поле `sectionsdeleted: NotRequired[int]`; в `_build_or_update_course_impl` после `client.populate_course(...)` (~811) вызов `client.delete_empty_sections(courseid, dry_run=False)` при `schema.remove_empty_sections`; проброс в `summary`.
  - **Строк изменяется:** ~25 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:** только при `bool(schema.remove_empty_sections)`; результат `deletedcount` кладётся в `summary["sectionsdeleted"]`; docstring `build_or_update_course` дополнен упоминанием флага.
  - **Зависимости:** шаги 4, 5
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [ ] **Шаг 8:** Тесты Python.
  - **Слой:** Python
  - **Файлы:** `mcp-server/tests/test_moodle_mcp.py` (1442 строки; append-only)
  - **Точка правки:** импорт `_delete_empty_sections_impl`/`cleanup_empty_sections`/`DeleteEmptySectionsResult`; тесты в новых секциях в конце файла.
  - **Строк изменяется:** ~130 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    (1) `test_cleanup_empty_sections_success` — MockTransport, форма запроса `wsfunction=local_mcp_delete_empty_sections` + `courseid`/`dryrun`;
    (2) `test_cleanup_empty_sections_resolves_shortname` — shortname резолвится через `find_courses` до вызова WS;
    (3) `test_cleanup_empty_sections_moodle_api_error` — `success=false` → `ToolFailure`;
    (4) `test_build_or_update_course_remove_empty_sections` — схема с `remove_empty_sections=True` добавляет вызов `local_mcp_delete_empty_sections` после `populate_course`, в сводке `sectionsdeleted`;
    (5) `test_course_schema_remove_empty_sections_default_false`.
  - **Зависимости:** шаги 6, 7
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`
