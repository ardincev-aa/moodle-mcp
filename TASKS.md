# Текущий план: v0.8.0 Этап 1 — SQL-фильтрация и пагинация find_courses (#11, #38)
**Issue:** #11

> Закрывает Issues #11 (SQL-фильтрация вместо полного скана `course`) и #38 (пагинация offset/limit + total/has_more).
> Порядок: PHP impl → PHP tests → EXPLAIN → Python impl → Python tests → Docs.

- [x] **Шаг 1:** SQL-фильтрация + offset/limit + total/has_more в `find_courses.php`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/find_courses.php` (233 строки), `moodle-code/public/local/mcp/db/services.php` (1 строка — описание WS)
  - **Точка правки:** `find_courses::execute()` — якорь; строки 122–213; `execute_parameters()` 56–77; `execute_returns()` 84–93; `failure()` 222–232; удалить `use context_course;` (строка 27); `db/services.php:72` — описание
  - **Строк изменяется:** ~120 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - Сигнатура: `execute(string $query = '', int $categoryid = 0, int $offset = 0, int $limit = 50): array`
    - `execute_parameters()`: `query` (PARAM_TEXT, ''), `categoryid` (PARAM_INT, 0), `offset` (PARAM_INT, 0), `limit` (PARAM_INT, 50). Clamp: `$offset = max(0, ...)`, `$limit = max(1, min(200, ...))`.
    - `$search = trim($params['query'])`. WHERE собирается массивом `$wheres` + named params:
      1. `'c.id <> :siteid'` → `(int) SITEID`;
      2. если `categoryid > 0`: `'c.category = :categoryid'`;
      3. если `$search !== ''`: `$like = '%' . $DB->sql_like_escape($search) . '%';` и `'( ' . $DB->sql_like($DB->sql_compare_text('c.shortname', 255), ':search1', false) . ' OR ' . $DB->sql_like($DB->sql_compare_text('c.fullname', 255), ':search2', false) . ' )'` с `search1/search2 = $like`;
      4. если `!has_capability('moodle/course:viewhiddencourses', context_system::instance())`: `'c.visible = 1'` (глобальный capability, чтобы COUNT и страница были консистентны).
    - `$where = implode(' AND ', $wheres)`.
    - `$total = $DB->count_records_sql("SELECT COUNT(*) FROM {course} c WHERE $where", $sqlparams)`.
    - `$records = $DB->get_records_sql("SELECT c.id, c.shortname, c.fullname, c.category, c.visible FROM {course} c WHERE $where ORDER BY c.fullname ASC, c.id ASC", $sqlparams, $offset, $limit)`.
    - `$categorynames = $DB->get_records_menu('course_categories', null, '', 'id, name')` — без изменений.
    - Строка курса — как раньше (`id`, `shortname` сырой, `fullname` через `format_string(...,true)`, `categoryid`, `categoryname` через `format_string(...,true)`, `visible` bool). **Удалить** PHP-фильтры: skip `SITEID`, `mb_stripos`, per-course `has_capability(..., context_course::instance(...))` и ручной `break` по `$limit`.
    - Возврат: `success=true`, `courses`, `total` (int), `has_more` (bool) = `($offset + count($courses)) < $total`, `warnings=[]`.
    - `execute_returns()`: добавить `'total' => new external_value(PARAM_INT, ...)`, `'has_more' => new external_value(PARAM_BOOL, ...)` (после `courses`).
    - `failure()`: добавить `'total' => 0`, `'has_more' => false`.
    - `db/services.php:72`: описание → `'Search courses by shortname/fullname (SQL-side filtering, paginated).'`.
    - **Справка по dml (готовые сигнатуры, НЕ вызывать RAG):** `sql_like($fieldname, $param, $casesensitive = true, $accentsensitive = true, $notlike = false, $escapechar = '\\')` — 3-й аргумент `false` = регистронезависимо (PG: `ILIKE`, MySQL: `LIKE` по collation); `sql_compare_text($fieldname, $numchars = 32)` — **явно `255`, иначе на PG усечение до 32 символов**; `sql_like_escape($text, $escapechar = '\\')`; `get_records_sql($sql, array $params, $limitfrom, $limitnum)`; `count_records_sql($sql, array $params)`.
  - **Ядро к проверке (`search_moodle_core`):** нет — `sql_like`/`sql_compare_text`/`sql_like_escape`/`get_records_sql`/`count_records_sql` из `lib/dml/moodle_database.php` **не входят** в `TARGET_PATHS` RAG (известный пробел); сигнатуры даны выше. `has_capability`/`format_string`/`context_system` уже используются в файле — сверка не нужна.
  - **Зависимости:** нет
  - **Проверка:**
    ```bash
    docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/find_courses.php
    docker compose exec -T -w /var/www/moodle moodle phpcbf --standard=moodle public/local/mcp/classes/external/find_courses.php
    docker compose exec -T -w /var/www/moodle moodle phpcs --standard=moodle public/local/mcp/classes/external/find_courses.php
    docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive
    docker compose exec -T -w /var/www/moodle moodle php admin/cli/purge_caches.php
    docker compose exec -T -w /var/www/moodle moodle php public/admin/tool/phpunit/cli/init.php
    docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite
    ```

- [ ] **Шаг 2:** Обновить существующие и добавить новые PHPUnit-тесты find_courses
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/course_query_test.php` (1360 строк; append-mostly, НЕ под `/split-file`)
  - **Точка правки:** `course_query_test::test_find_courses_clamps_limit()` — строки 629–666; новые тесты — вставка после `test_find_courses_hides_hidden_from_student()` (заканчивается на строке 779), до `test_delete_empty_sections_...` (строка 785)
  - **Строк изменяется:** ~110 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - **Обязательно поправить позиционные вызовы** (3-й аргумент теперь `offset`): `find_courses::execute('', 0, 0)` → `find_courses::execute('', 0, 0, 0)`; `find_courses::execute('', 0, 999)` → `find_courses::execute('', 0, 0, 999)`; в `test_find_courses_clamps_limit` заменить `min(100, $expected)` → `min(200, $expected)` (новый max clamp 200).
    - Остальные существующие тесты (`filters_by_shortname_and_fullname`, `category_filter_and_categoryname`, `hides_hidden_from_student`) проходят без изменений семантики (1-арг. вызовы не ломаются).
    - Новые тесты:
      1. `test_find_courses_pagination_offset_and_total()`: создать ≥3 курсов; `execute('', 0, 1, 2)` → `assertCount(2)`, `assertSame(<все не-site курсы>, $result['total'])`, `assertTrue($result['has_more'])`; большой `offset` → `assertFalse($result['has_more'])`.
      2. `test_find_courses_total_excludes_hidden_for_student()`: admin → `total` включает скрытый; student → `total` НЕ включает скрытый и `has_more` согласован.
      3. `test_find_courses_like_escapes_wildcards()`: курс `shortname='FC%Literal'` (data generator пишет в БД напрямую — `%` допустим) + `fullname='Percent FC_Literal'`; `execute('FC%L')` находит курс с литеральным `%`; `execute('FC_L')` находит курс с литеральным `_`; `execute('%')` не падает.
    - В каждом тесте: `resetAfterTest(true)` + `setAdminUser()`/`setUser()`; результат через `external_api::clean_returnvalue(find_courses::execute_returns(), ...)`; ассертить поля `total` (int) и `has_more` (bool).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 1
  - **Проверка:**
    ```bash
    docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/tests/course_query_test.php
    docker compose exec -T -w /var/www/moodle moodle phpcbf --standard=moodle public/local/mcp/tests/course_query_test.php
    docker compose exec -T -w /var/www/moodle moodle phpcs --standard=moodle public/local/mcp/tests/course_query_test.php
    docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite
    ```

- [ ] **Шаг 3:** Замер EXPLAIN нового SQL на PostgreSQL (dev) + фиксация в NOTES.md
  - **Слой:** PHP (верификация, без правок кода)
  - **Файлы:** нет (результат — в `NOTES.md`)
  - **Точка правки:** —
  - **Строк изменяется:** 0
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** прогнать `EXPLAIN ANALYZE` на dev-БД (`db`, PostgreSQL 17, префикс `mdl_`):
    1. Фильтр по категории (должен использовать индекс `mdl_course_cat_ix`, без seq scan по всей таблице):
       `docker compose exec -T db psql -U moodle -d moodle -c "EXPLAIN ANALYZE SELECT id,shortname,fullname,category,visible FROM mdl_course WHERE id <> 1 AND category = 2 ORDER BY fullname ASC, id ASC LIMIT 50 OFFSET 0;"`
    2. LIKE-фильтр (ведущий `%` — seq scan ожидаем и допустим, но ограничен WHERE):
       `docker compose exec -T db psql -U moodle -d moodle -c "EXPLAIN ANALYZE SELECT id,shortname,fullname,category,visible FROM mdl_course WHERE id <> 1 AND (CAST(shortname AS VARCHAR(255)) ILIKE '%math%' OR CAST(fullname AS VARCHAR(255)) ILIKE '%math%') ORDER BY fullname ASC, id ASC LIMIT 50 OFFSET 0;"`
    - Зафиксировать в `NOTES.md`: какие индексы задействованы, где seq scan, вывод по пунктам (для архива v0.8.0).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 1
  - **Проверка:** сам вывод `EXPLAIN ANALYZE` (зафиксировать в `NOTES.md`; сравнить с планом до правки при необходимости)

- [ ] **Шаг 4:** Python-обёртка: offset + limit 50/200 + total/has_more
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py` (872 строки), `mcp-server/src/moodle_mcp/server.py` (860 строк)
  - **Точка правки:** `moodle_client.py`: `FindCoursesResult` (248–253), `MoodleClient.find_courses()` (484–514); `server.py`: `_find_courses_impl()` (283–326), `find_courses` tool (557–569)
  - **Строк изменяется:** ~80 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - `FindCoursesResult`: добавить `total: int`, `has_more: bool` (после `courses`). `CourseSearchEntry` без изменений.
    - `MoodleClient.find_courses(self, query: str = "", category_id: int = 0, offset: int = 0, limit: int = 50) -> FindCoursesResult`; `payload = {"query": query, "categoryid": category_id, "offset": offset, "limit": limit}`.
    - `server._find_courses_impl(settings, query="", category_id=0, offset=0, limit=50, *, moodle_transport=None)`:
      - `int(offset)/int(category_id)`; `offset < 0` → `_failure("offset не может быть отрицательным")`; `limit < 1 or limit > 200` → `_failure("limit должен быть в диапазоне 1..200")` (было 1..100); `category_id < 0` → failure.
      - вызов: `client.find_courses(query, category_id, offset, limit)`.
    - `@mcp.tool() find_courses(query="", category_id=0, offset=0, limit=50)` — обновить docstring (`@return` с `total`/`has_more`).
    - **`_shared.py` НЕ менять**: `_resolve_course_id` зовёт `client.find_courses(query=..., limit=COURSE_ID_LOOKUP_LIMIT)` по keyword-аргументам (offset дефолтный 0), `COURSE_ID_LOOKUP_LIMIT=50` в пределах 1..200.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 1
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [ ] **Шаг 5:** Обновить Python-тесты find_courses
  - **Слой:** Python
  - **Файлы:** `mcp-server/tests/test_moodle_mcp.py` (3264 строки; append-mostly)
  - **Точка правки:** `test_find_courses_success` (1760–1786), `test_find_courses_moodle_api_error` (1789–1802), `test_find_courses_tool_forwards_args` (1805–1823); опц. `_StubCourseClient.find_courses` (1835–1839)
  - **Строк изменяется:** ~90 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - `test_find_courses_success`: вызов → `_find_courses_impl(make_settings(), "math", 7, 0, 5, moodle_transport=...)` (5 теперь `limit`, не `offset`); в handler добавить `assert form["offset"] == "0"`; mock-ответ дополнить `"total": 1, "has_more": False`; ассертить `result["total"] == 1` и `result["has_more"] is False`.
    - `test_find_courses_moodle_api_error`: вызов → `_find_courses_impl(make_settings(), "", 0, 0, 20, moodle_transport=...)` (позиционный `offset=0`).
    - `test_find_courses_tool_forwards_args`: `fake_impl` добавить `offset: int = 0`; captured → 4-tuple; вызов `find_courses("math", 7, 0, 5)`; assert `captured == [("math", 7, 0, 5)]`.
    - `_StubCourseClient.find_courses` (1835): опционально добавить `offset: int = 0` в сигнатуру (не обязательно — `_resolve_course_id` зовёт только `query`/`limit`). Ассерты resolve-тестов (1865 и др.) НЕ меняются.
    - mock-ответы `local_mcp_find_courses` в resolve-тестах (1896, 1943, 1960, 2032) можно не трогать (клиент не валидирует `total`/`has_more` на рантайме).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 4
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [ ] **Шаг 6:** Документация: README + CHANGELOG + ARCHITECTURE + moodle-api-notes
  - **Слой:** Docs
  - **Файлы:** `README.md`, `CHANGELOG.md`, `docs/ARCHITECTURE.md`, `.clinerules/moodle-api-notes.md`
  - **Точка правки:** `README.md:17` (описание `find_courses`); `CHANGELOG.md` (новая секция v0.8.0); `docs/ARCHITECTURE.md:56` (механизм WS); `.clinerules/moodle-api-notes.md:21-23` (раздел `## Поиск курсов`)
  - **Строк изменяется:** ~60 (docs/bookkeeping — лимит «1–2 файла / ≤150 строк» не применяется)
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:**
    - `README.md:17`: `find_courses` — SQL-фильтрация (`sql_like` + `sql_compare_text`), `offset`/`limit` (1..200, default 50), ответ дополнен `total`/`has_more`.
    - `CHANGELOG.md`: секция **v0.8.0 (Unreleased)** — #11 (SQL-фильтрация вместо полного скана `course`), #38 (пагинация `offset`/`limit` + `total`/`has_more`).
    - `docs/ARCHITECTURE.md:56`: механизм `local_mcp_find_courses` — SQL `WHERE` (`id <> SITEID`, `category`, `ILIKE`/`LIKE` через `sql_like`+`sql_compare_text`, `visible=1` при отсутствии глобального `moodle/course:viewhiddencourses`), `COUNT(*)` для `total`, пагинация `offset`/`limit`.
    - `.clinerules/moodle-api-notes.md:21-23` (## Поиск курсов): переписать — аргументы `query`/`categoryid`/`offset`/`limit` (1..200, default 50), SQL-фильтрация, `total`/`has_more`, глобальный `viewhiddencourses`; формат course-строки без изменений.
    - Зафиксировать RAG-пробел: `lib/dml/moodle_database.php` не входит в `TARGET_PATHS` (для будущих dml-сверок).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 2, 5
  - **Проверка:** `git --no-pager diff README.md CHANGELOG.md docs/ARCHITECTURE.md .clinerules/moodle-api-notes.md` (визуальная сверка описаний)

