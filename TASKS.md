# Текущий план: v0.9.0 Этап 1 — безопасность/валидация (#46) и API/права (#47)
**Issue:** #46

> Закрывает Issues #46 (W2, W3, W6, W8, W9, W10) и #47 (W1, W4, W7, W11, W12, W13).
> Целевой Issue для трекера — #46 (первичный); #47 закрывается этим же планом.
> Порядок: PHP-контракты → PHP populate → PHP format/update_quiz → PHP-тесты → Python tools → Python schema/resolve/server+тесты → Docs (W1).

- [x] **Шаг 1:** W3/W12 — `$params = validate_parameters()` + проброс `\required_capability_exception`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/ensure_course.php` (320 строк), `find_or_create_category.php` (320 строк), `import_xml.php` (627 строк), `create_quiz.php` (592 строки)
  - **Точка правки:** `ensure_course::execute()` — строки 119–128 (`validate_parameters` → `$params`), строка 251 (`catch (\moodle_exception)` → вставить `catch (\required_capability_exception $e) { throw $e; }` ПЕРЕД ним); `find_or_create_category::execute()` — строки 88–94; `import_xml::execute()` — строки 89–94; `create_quiz::execute()` — строки 169–178
  - **Строк изменяется:** ~75 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:**
    - Везде: `$params = self::validate_parameters(self::execute_parameters(), [...])` и далее использовать `$params[...]`, а не сырые аргументы. Существующую нормализацию строк (trim) оставить внутри массива `[...]`, читать из `$params`.
    - `ensure_course`: `$params['shortname']`/`['fullname']`/`['categoryid']`/`['summary']`/`['visible']`; `find_or_create_category`: `$params['name']`/`['parentname']`; `import_xml`: `$params['courseid']`/`['xmlcontent']`/`['categoryname']`; `create_quiz`: `$params['courseid']`/`['name']`/`['intro']`/`['section']`/`['questionids']`/`['maxgrade']`.
    - `ensure_course`: `catch (\required_capability_exception $e) { throw $e; }` строго ДО `catch (\moodle_exception $e)` — единый контракт с `populate_course::process_module()` (иначе capability-исключение глохнет в `courseaccessdenied`).
    - Сверено на этапе планирования: `\required_capability_exception` extends `\moodle_exception`; `external_api::validate_parameters()` возвращает массив очищенных параметров (паттерн уже в `populate_course.php:173`, `get_course_structure.php:154`).
  - **Ядро к проверке (`search_moodle_core`):** нет — сигнатуры сверены на этапе планирования.
  - **Зависимости:** нет
  - **Проверка:**
    ```bash
    docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/ensure_course.php
    docker compose exec -T -w /var/www/moodle moodle phpcbf --standard=moodle public/local/mcp/classes/external/ensure_course.php
    docker compose exec -T -w /var/www/moodle moodle phpcs --standard=moodle public/local/mcp/classes/external/ensure_course.php
    ```
    (аналогично для find_or_create_category.php, import_xml.php, create_quiz.php), затем:
    ```bash
    docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite
    ```

- [ ] **Шаг 2:** W2/W13 — верхняя граница `sectionnum` и `\Throwable` в `delete_leftover_modules()`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (1206 строк)
  - **Точка правки:** `execute()` — строка 238 (`$sectionnum = (int) (...)` → проверка `> MAX_SECTION_NUM`); `resolve_and_prepare_section()` — строки 902–927 (guard `range(1, ...)` при `$sectionnum === 0`); `delete_leftover_modules()` — строка 590 (`catch (\moodle_exception)` → `catch (\Throwable)` + `debugging`)
  - **Строк изменяется:** ~45 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - Добавить `private const MAX_SECTION_NUM = 200;` в классе.
    - В `execute()` после строки 238: при `$sectionnum > self::MAX_SECTION_NUM` → `$warnings[] = ['warningcode' => 'populatesectionnotfound', 'item' => 'sections[' . $index . ']', 'message' => get_string('populateerror_sectionnotfound', 'local_mcp')]; continue;`.
    - В `resolve_and_prepare_section()` разделить ветку `$section === false && $sectionnum >= 0` (строка 902): `=== 0` → warning `populatesectionnotfound` + `return ['section' => null, 'failure' => null]` (секция 0 всегда существует; НЕ вызывать `course_create_sections_if_missing`); `> 0` → `course_create_sections_if_missing($course, range(1, (int) $sectionnum));` (`max(1, ...)` убрать — уже `> 0`).
    - `delete_leftover_modules()`: `catch (\moodle_exception $e)` → `catch (\Throwable $e)`; перед `error_log` добавить `debugging('MCPPopulateCourse module delete failure (cmid ' . $cmidtodelete . '): ' . $e->getMessage(), DEBUG_DEVELOPER);`; warning `populatemoddeletefailed` (уже есть — код/сообщение не менять).
  - **Ядро к проверке (`search_moodle_core`):** нет — `course_create_sections_if_missing` уже используется; поведение задокументировано в `.clinerules/moodle-api-notes.md` (§Секции).
  - **Зависимости:** нет
  - **Проверка:**
    ```bash
    docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/populate_course.php
    docker compose exec -T -w /var/www/moodle moodle phpcbf --standard=moodle public/local/mcp/classes/external/populate_course.php
    docker compose exec -T -w /var/www/moodle moodle phpcs --standard=moodle public/local/mcp/classes/external/populate_course.php
    docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite
    ```

- [ ] **Шаг 3:** W4/W6 — убрать двойной `format_string` + `update_quiz()` (validate_context/нормализация/`$moduleinfo`)
  - **Слой:** PHP
  - **Файлы:** `get_course_structure.php` (535 строк), `get_module_content.php` (688 строк), `create_quiz.php` (592 строки)
  - **Точка правки:** `get_course_structure::build_module_structure()` — строка 314; `get_module_content::format_module_name()` — строка 645; `create_quiz::update_quiz()` — строки 343–352 (добавить `validate_context`), строка 400 (убрать `$moduleinfo`)
  - **Строк изменяется:** ~25 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:**
    - `get_course_structure.php:314`: `format_string($cm->get_formatted_name(), true, ['context' => $cm->context])` → `$cm->get_formatted_name()`.
    - `get_module_content.php:645`: `content_helper::html_to_clean_text(format_string($cm->get_formatted_name()))` → `content_helper::html_to_clean_text($cm->get_formatted_name())`.
    - Причина (сверено): `cm_info::get_formatted_name($options = [])` (`course/classes/cm_info.php:802–815`) уже делает `format_string($this->get_name(), true, $options)` — повторный `format_string` даёт двойное экранирование (`&` → `&amp;amp;`).
    - `create_quiz::update_quiz()`: после `$context = \context_course::instance($courseid);` (строка 343) добавить `self::validate_context($context);` перед `require_capability(...)` (строка 352); строка 400 `[$cm, $moduleinfo] = update_moduleinfo($cm, $data, $course);` → `update_moduleinfo($cm, $data, $course);` (`$moduleinfo` и `$cm` далее не используются).
  - **Ядро к проверке (`search_moodle_core`):** нет — `cm_info::get_formatted_name()` сверено на этапе планирования.
  - **Зависимости:** нет
  - **Проверка:**
    ```bash
    docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/get_course_structure.php
    docker compose exec -T -w /var/www/moodle moodle phpcbf --standard=moodle public/local/mcp/classes/external/get_course_structure.php
    docker compose exec -T -w /var/www/moodle moodle phpcs --standard=moodle public/local/mcp/classes/external/get_course_structure.php
    ```
    (аналогично для get_module_content.php, create_quiz.php), затем:
    ```bash
    docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite
    ```

- [ ] **Шаг 4:** PHPUnit-тесты W2/W3/W4 (имя с `&`, граница `sectionnum`, rethrow capability)
  - **Слой:** PHP
  - **Файлы:** `tests/course_query_test.php` (1579 строк), `tests/content_test.php` (973 строки), `tests/populate_course_test.php` (2354 строки) — append-mostly, НЕ под `/split-file`
  - **Точка правки:** `course_query_test.php` — новый тест после `test_ensure_course_category_change_requires_capability()` (~строка 515) и после `test_get_course_structure_basic()` (~строка 166); `content_test.php` — после `test_get_module_content_page_book_label()` (~строка 290); `populate_course_test.php` — после `test_populate_course_creates_missing_explicit_section()` (~строка 1170)
  - **Строк изменяется:** ~110 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - `test_get_course_structure_module_name_ampersand()`: page-модуль `'A & B'` → `get_course_structure::execute($courseid)` → `sections[*].modules[*]['name'] === 'A & B'` (не `&amp;`/`&amp;amp;`).
    - `test_get_module_content_module_name_ampersand()`: тот же модуль → `get_module_content::execute($courseid, [$cmid])` → `modules[0]['name'] === 'A & B'`.
    - `test_ensure_course_required_capability_rethrows()`: пользователь с `moodle/course:update`, без `moodle/course:changecategory`; `ensure_course::execute(...)` с другим `categoryid` → ожидать `\required_capability_exception` (НЕ `success=false` + warning `courseaccessdenied`).
    - `test_populate_course_sectionnum_over_max_warns()`: schema `sectionnum=201` → `success=true`, секция пропущена, в `warnings` есть `populatesectionnotfound`.
    - Каждый тест: `resetAfterTest(true)` + `setAdminUser()`/`setUser()`; результат чистить `external_api::clean_returnvalue(X::execute_returns(), ...)`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 1–3
  - **Проверка:**
    ```bash
    docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite
    ```

- [ ] **Шаг 5:** Python W2/W7/W8 — `course_tools.py` (categoryname, пред-полётное чтение, base64)
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/course_tools.py` (538 строк)
  - **Точка правки:** `_build_or_update_course_impl()` — строка 451 (categoryname); resource-цикл — строки 462–485 (пред-полётное чтение); `_decode_resource_content()` — строка 155 (очистка `\n`/`\r`)
  - **Строк изменяется:** ~45 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - categoryname: `f"{fullname.strip().replace('/', '-')[:80]}/{_QUIZ_CATEGORY_PREFIX}{quiz_index}"` (только fullname чистится от `/`; разделитель `/Quiz N` — путь категории, остаётся).
    - Пред-полёт: первый проход по всем `ResourceModule` собирает `prepared: list[tuple[str, bytes]]` через `_read_resource_file(...)`; при первом же `ToolFailure` → `return` до любого `upload_draft_file()`; второй проход — `upload_draft_file(filename, content)` + подстановка `draftitemid`.
    - `_decode_resource_content()`: `content_base64 = "".join(content_base64.split())` (убирает `\n`/`\r`/пробелы) ПЕРЕД `base64.b64decode(..., validate=True)`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:**
    ```bash
    cd mcp-server && uv run ruff check . && uv run pytest
    ```

- [ ] **Шаг 6:** Python W9/W10/W11 — `course_schema.py` + `_shared.py` + `server.py` + pytest
  - **Слой:** Python
  - **Файлы:** `course_schema.py` (275 строк), `_shared.py` (66 строк), `server.py` (960 строк), `tests/test_moodle_mcp.py` (3439 строк, append-mostly)
  - **Точка правки:** `course_schema.py` — строка 149 (`sectionnum`); `_shared.py::_resolve_course_id()` — строки 54–59 (пагинация); `server.py::_get_course_materials_impl()` — строки 366–367 (cap `max_chars`), `QuizValidationResult` рядом с `QuizXmlResult` (строка 89), `_import_quiz_xml_impl()` — строка 157 (единый errorcode); `tests/test_moodle_mcp.py` — новые тесты в конец файла
  - **Строк изменяется:** ~150 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:**
    - `course_schema.py`: `sectionnum: int = Field(default=-1, ge=-1, le=200)` (`Field` уже импортирован).
    - `_shared.py`: заменить одиночный `client.find_courses(query=raw, limit=COURSE_ID_LOOKUP_LIMIT)` на цикл пагинации: `offset=0; courses=[]; while True: page = client.find_courses(query=raw, limit=COURSE_ID_LOOKUP_LIMIT, offset=offset); courses.extend(page.get("courses", [])); if not page.get("has_more"): break; offset += len(page.get("courses", []))`. Матчинг — по `courses`. (Сигнатура клиента сверена: `find_courses(query, category_id=0, offset=0, limit=50)` → `{success, courses, total, has_more, warnings}`.)
    - `server.py` `_get_course_materials_impl()`: после `if max_chars <= 0` добавить `if max_chars > 200000: return _failure("max_chars не должно превышать 200000")`.
    - `server.py`: ввести `class QuizValidationResult(TypedDict): success: Literal[True]; question_count: int; types: dict[str, int]; warnings: NotRequired[list[str]]`. В `_import_quiz_xml_impl()` локальную валидацию (строки 154–157) оформить через хелпер `-> QuizValidationResult | ToolFailure` с единым `errorcode="quizvalidationfailed"` (сейчас — голый `{"success": False, "error": ...}` без errorcode); все failure-ветки получают консистентный `errorcode`.
    - pytest (в `test_moodle_mcp.py`, все через `httpx.MockTransport`): (1) `sectionnum=201` → `ValidationError`; (2) fullname `"A/B"` → categoryname `"A-B/Quiz 1"`; (3) pre-flight: первый файл есть/второй нет → `functions == []` (нет `upload_draft_file`); (4) base64 с `\n`/`\r` декодируется корректно; (5) `max_chars=200001` → `ToolFailure`; (6) `_import_quiz_xml_impl` с невалидным XML → `errorcode == "quizvalidationfailed"`; (7) `_resolve_course_id`: `has_more=True` на 1-й странице → повторный вызов с `offset=limit`, точное совпадение на 2-й странице резолвится.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 5
  - **Проверка:**
    ```bash
    cd mcp-server && uv run ruff check . && uv run pytest
    ```

- [ ] **Шаг 7:** W1 — задокументировать исключение прямого SQL в `load_existing_question_names()`
  - **Слой:** Docs
  - **Файлы:** `.clinerules/moodle-api-notes.md` (≤ 120 строк)
  - **Точка правки:** раздел «Дедупликация импорта (`local_mcp_import_xml`)»
  - **Строк изменяется:** ~6 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** зафиксировать, что `import_xml::load_existing_question_names()` намеренно использует прямой SQL (`question_bank_entries`/`question_versions`/`question`), т.к. штатный `question_bank::get_finder()->get_questions_from_categories()` (`question/engine/bank.php:632`) возвращает **только `questionid => questionid`** (без имён) и только статус `QUESTION_STATUS_READY`; API, возвращающего map «нормализованное имя → questionid» **включая HIDDEN**, в ядре 5.1 нет. Сырой SQL остаётся (статусы READY+HIDDEN, `ORDER BY q.id DESC`).
  - **Ядро к проверке (`search_moodle_core`):** нет — сверено на этапе планирования.
  - **Зависимости:** нет
  - **Проверка:**
    ```bash
    wc -l .clinerules/moodle-api-notes.md
    ```
