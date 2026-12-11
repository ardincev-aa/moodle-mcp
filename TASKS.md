# Текущий план: Issue #2 — `find_courses` + авторезолв курса по `shortname`

Задача: добавить PHP WS `local_mcp_find_courses`, Python-инструмент `find_courses`, а также резолв `course_id`
из `shortname` в `list_course_materials` / `get_course_materials` (Issue #2).

Декомпозиция на 6 атомарных шагов (3 × PHP, 3 × Python), каждый — строго один слой и 1–2 файла.
Шаги 1–4 и 6 — `local`; шаг 5 — `[CLOUD]` (меняются сигнатуры публичных MCP-инструментов, файл `server.py` > 400 строк).

- [x] **Шаг 1:** PHP WS `local_mcp_find_courses` (новый read-класс) + строки локализации.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/find_courses.php` (новый, ≤250 строк), `moodle-code/public/local/mcp/lang/en/local_mcp.php` (84 строки)
  - **Точка правки:** весь новый файл (класс `find_courses extends external_api`); в lang — добавить 1 строку перед `privacy:metadata` (строка 83)
  - **Строк изменяется:** ~235 (новый файл ~233 + 1 lang-строка)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - namespace `local_mcp\external`; `use core_external\{external_api, external_function_parameters, external_multiple_structure, external_single_structure, external_value, external_warnings};` + `use dml_exception;`
    - `execute_parameters(): external_function_parameters` → `query` (PARAM_TEXT, VALUE_DEFAULT `''`), `categoryid` (PARAM_INT, VALUE_DEFAULT `0`), `limit` (PARAM_INT, VALUE_DEFAULT `20`)
    - `execute_returns(): external_single_structure` → `success` (PARAM_BOOL), `courses` (external_multiple_structure из single: `id` PARAM_INT, `shortname` PARAM_TEXT, `fullname` PARAM_TEXT, `categoryid` PARAM_INT, `categoryname` PARAM_TEXT, `visible` PARAM_BOOL), `warnings` (external_warnings)
    - `execute(string $query = '', int $categoryid = 0, int $limit = 20): array`
    - Логика (кросс-БД, без SQL `LIKE`): `$limit = max(1, min(100, $limit));` → `$fields = 'id, shortname, fullname, category, visible';` → если `$categoryid > 0` читать `$DB->get_records('course', ['category' => $categoryid], 'fullname ASC', $fields)`, иначе `$DB->get_records('course', null, 'fullname ASC', $fields)`; пропускать `id == SITEID`; фильтр PHP `mb_stripos()` по `shortname`/`fullname` при `$query !== ''`; видимость `$row->visible || has_capability('moodle/course:viewhiddencourses', \context_course::instance($row->id))`; `categoryname` из одного `$DB->get_records_menu('course_categories', null, '', 'id, name')`; обрезка до `$limit`; обёртка `try/catch (dml_exception)` → `failure()`
    - `shortname` возвращать сырым `(string)$row->shortname` (для точного case-insensitive матчинга в `_resolve_course_id`), `fullname` — `format_string($row->fullname, true)`, `categoryname` — сырое имя
    - Хелперы: `protected static function course_structure(): external_single_structure`, `protected static function failure(string $code, string $message): array`
    - Warning-код строго `PARAM_ALPHANUM` без `_`: `findcoursesdb`; lang-ключ `findcourseserror_db` → `get_string('findcourseserror_db', 'local_mcp')`
    - Lang-строка: `$string['findcourseserror_db'] = 'A database error occurred while searching for courses. Check the server logs for details.';`
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [x] **Шаг 2:** Регистрация WS + bump версии плагина.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/db/services.php` (110 строк), `moodle-code/public/local/mcp/version.php` (13 строк)
  - **Точка правки:** `services.php` — добавить `local_mcp_find_courses` в `$functions` (после строки 64) и в `$services['mcp']['functions']` (после строки 100); `version.php` — `$plugin->version` (строка 10)
  - **Строк изменяется:** ~12
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - `'local_mcp_find_courses' => ['classname' => \local_mcp\external\find_courses::class, 'methodname' => 'execute', 'classpath' => '', 'description' => 'Search courses by shortname/fullname (PHP-side filtering, cross-DB safe).', 'type' => 'read', 'ajax' => false]` — без `capabilities` (контроль доступа в `execute()`, как у `get_course_structure`)
    - Добавить `'local_mcp_find_courses'` в список `$services['mcp']['functions']`
    - `version.php`: `$plugin->version = 2026121102;` (bump YYYYMMDDXX)
  - **Зависимости:** шаг 1
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive` && `docker compose exec -T -w /var/www/moodle moodle php admin/cli/purge_caches.php` && `docker compose exec -T -w /var/www/moodle moodle php public/admin/tool/phpunit/cli/init.php`

- [x] **Шаг 3:** PHPUnit-тест `find_courses`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/external_test.php` (1618 строк; append-only, под `/split-file` не подпадает)
  - **Точка правки:** добавить `use local_mcp\external\find_courses;` (после строки 28) и `#[CoversClass(find_courses::class)]` (после строки 44); новые тест-методы перед финальной `}` (строка 1617)
  - **Строк изменяется:** ~110
  - **Модель:** local
  - **Риск:** medium
  - **Контракт (тест-кейсы):**
    - `test_find_courses_filters_by_shortname_and_fullname()`: создать 2 курса, `execute('short-query')` возвращает только совпадение по `shortname`; `execute('')` возвращает все (кроме site course)
    - `test_find_courses_clamps_limit()`: `execute('', 0, 0)` и `execute('', 0, 999)` → в выдаче 1..100 записей
    - `test_find_courses_category_filter_and_categoryname()`: создать курс в категории, `execute('', $catid)` → только курсы категории, `categoryname` заполнен
    - `test_find_courses_hides_hidden_from_student()`: скрытый курс (`visible=0`) не виден студенту (нет `moodle/course:viewhiddencourses`), виден админу
    - warning-коды на `success=true` пусты; `warningcode` только `[a-zA-Z0-9]+`
    - Вызовы обёрнуты в `external_api::clean_returnvalue(find_courses::execute_returns(), ...)`
  - **Зависимости:** шаг 1, 2
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

- [x] **Шаг 4:** Клиентский метод `find_courses` в `moodle_client.py`.
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py` (600 строк)
  - **Точка правки:** добавить `WS_FUNCTION_FIND_COURSES = "local_mcp_find_courses"` (после строки 26); `CourseSearchEntry`/`FindCoursesResult` TypedDict (после `EnsureCourseResult`, строки 177–184); метод `find_courses()` (после `get_module_content`, строка 384)
  - **Строк изменяется:** ~70
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - `class CourseSearchEntry(TypedDict): id: int; shortname: str; fullname: str; categoryid: int; categoryname: str; visible: bool`
    - `class FindCoursesResult(TypedDict): success: Literal[True]; courses: list[CourseSearchEntry]; warnings: NotRequired[list[object]]`
    - `def find_courses(self, query: str = "", category_id: int = 0, limit: int = 20) -> FindCoursesResult` — payload `{"query": query, "categoryid": category_id, "limit": limit}` (ключ WS — `categoryid`, аргумент метода — `category_id`)
    - Возврат через `cast(FindCoursesResult, self._post_ws(WS_FUNCTION_FIND_COURSES, payload, failure_detail="Поиск курсов не выполнен"))`
    - Докстринг в стиле остальных методов (Args/Returns/Raises)
  - **Зависимости:** нет (клиент независим; WS `local_mcp_find_courses` нужен для интеграционного прогона — шаги 1–2)
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 5:** Инструмент `find_courses` + `_resolve_course_id` + подключение `course_id: int | str` в `list_course_materials`/`get_course_materials`.
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/server.py` (958 строк)
  - **Точка правки:** `_resolve_course_id()` — новый хелпер (после `_failure()`, строка 278); `_find_courses_impl()` — новый (после `_list_course_materials_impl`, строка 469); инструмент `find_courses` (после `get_course_materials`, строка 823); изменение сигнатур `list_course_materials` (строки 796–805) и `get_course_materials` (строки 808–823) + их impl (строки 437–469 и 472–539)
  - **Строк изменяется:** ~160 (суммарно по точечным правкам)
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:**
    - `def _resolve_course_id(client: MoodleClient, course_id: int | str) -> int`:
      - `isinstance(course_id, int)` или `str(course_id).strip().isdigit()` → `int(course_id)`
      - иначе (shortname): `res = client.find_courses(query=str(course_id), limit=50)`; отобрать `c["shortname"].strip().lower() == str(course_id).strip().lower()`; ровно 1 → вернуть `c["id"]`; 0 → `raise MoodleApiError("Курс с shortname '…' не найден")`; >1 → `raise MoodleApiError("Найдено N курсов с shortname '…', уточните идентификатор")`
    - `def _find_courses_impl(settings, query: str = "", category_id: int = 0, limit: int = 20, *, moodle_transport=None) -> FindCoursesResult | ToolFailure` — валидация `limit` (1..100), `settings.validate_config()`, `with build_client(...) as client: data = client.find_courses(query, category_id, limit)`, маппинг `MoodleApiError` → `ToolFailure` (+ `errorcode`)
    - `@mcp.tool() def find_courses(query: str = "", category_id: int = 0, limit: int = 20)` → `_find_courses_impl(Settings(), query, category_id, limit)`
    - Сигнатуры инструментов меняются: `list_course_materials(course_id: int | str)` и `get_course_materials(course_id: int | str, cmids, max_chars=...)`; impl-функции: `_list_course_materials_impl(settings, course_id: int | str, ...)` и `_get_course_materials_impl(settings, course_id: int | str, ...)` — внутри `with build_client(...) as client: resolved = _resolve_course_id(client, course_id); data = client.get_course_structure(resolved)` (аналогично `get_module_content`); ошибка резолва (`MoodleApiError`) → `ToolFailure`
    - Импорт: `FindCoursesResult` добавить в `from moodle_mcp.moodle_client import (...)`
    - ⚠️ После этого шага `pytest` даёт ровно 2 ожидаемых падения (`test_server_registers_seven_tools` — инструментов стало 8; `test_list_course_materials_invalid_courseid` — `"abc"` теперь трактуется как shortname) — закрываются шагом 6
  - **Отклонение от контракта (зафиксировано шагом 5):** публичное имя параметра инструментов осталось `courseid` (а не `course_id`) — переименование сломало бы существующих MCP-клиентов и тесты `test_*_courseid` из шага 6; расширен только тип: `courseid: int | str`. Константа лимита резолва — `COURSE_ID_LOOKUP_LIMIT = 50`.
  - **Зависимости:** шаг 4 (клиент `find_courses`), шаги 1–2 (WS на сервере для интеграционного прогона)
  - **Проверка:** `cd mcp-server && uv run ruff check .` → OK; `uv run pytest` → 2 ожидаемых падения (см. выше), исправляются шагом 6

- [x] **Шаг 6:** Обновление и добавление Python-тестов.
  - **Слой:** Python
  - **Файлы:** `mcp-server/tests/test_moodle_mcp.py` (1176 строк; append-mostly, под `/split-file` не подпадает)
  - **Точка правки:** импорты `_find_courses_impl`, `_resolve_course_id`, `find_courses` (строки 30–40); `test_server_registers_seven_tools` → 8 инструментов (строки 1056–1070); `test_list_course_materials_invalid_courseid` → переписать под shortname-резолв (строки 529–539); новые тесты в конце файла (после строки 1176)
  - **Строк изменяется:** ~190
  - **Модель:** local
  - **Риск:** medium
  - **Контракт (тест-кейсы):**
    - Обновить `test_server_registers_seven_tools` (переименовать/список): добавить `"find_courses"` в ожидаемый набор
    - Переписать `test_list_course_materials_invalid_courseid`: числовая строка `"2"` резолвится как `int` (без `find_courses`), нечисловая `"abc"` → вызов `find_courses` (mock отдаёт `{"success": True, "courses": [...]}`)
    - `test_find_courses_success()` — форма `wsfunction == "local_mcp_find_courses"`, `query`/`categoryid`/`limit` в payload, проброс `courses`
    - `test_find_courses_moodle_api_error()` — `success=false` → `ToolFailure`
    - `test_resolve_course_id_int()` / `test_resolve_course_id_numeric_string()` / `test_resolve_course_id_shortname_exact_match()` / `test_resolve_course_id_shortname_ambiguous()` (2 совпадения → ошибка) / `test_resolve_course_id_shortname_not_found()`
    - `test_list_course_materials_resolves_shortname()` / `test_get_course_materials_resolves_shortname()` — `course_id` строкой → внутри `find_courses`, затем `get_course_structure`/`get_module_content` с int id
  - **Зависимости:** шаг 4, 5
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`
  - **Отклонение от контракта (зафиксировано шагом 6):** вместо переписывания `test_list_course_materials_invalid_courseid` под два случая создан `test_list_course_materials_numeric_string_courseid` (числовая строка без `find_courses`), кейсы с shortname вынесены в отдельные тесты `test_list_course_materials_resolves_shortname` / `test_list_course_materials_shortname_not_found` / `test_get_course_materials_resolves_shortname`; `test_server_registers_seven_tools` переименован в `test_server_registers_eight_tools`. Итог: 67 passed.
