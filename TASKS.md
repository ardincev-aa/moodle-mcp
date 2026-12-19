# Текущий план: Патч-релиз — исправление issues #56–#63

> Один патч-релиз закрывает 8 багов/UX-дефектов. Целевые issues: #56, #57, #58, #59, #60, #61, #62, #63.

## Этап 0 — Общий рефакторинг (точки-хабы, каждая закрывает свою группу)

- [x] **Шаг 0:** Compatibility pin `mcp[cli]` + версионно-независимый тест схемы тула
  - **Слой:** Python
  - **Файлы:** `mcp-server/pyproject.toml` (42 строки), `mcp-server/tests/test_moodle_mcp.py` (4821)
  - **Точка правки:** `pyproject.toml` — строка 7 (`"mcp[cli]>=2.3"`); `test_generate_tool_schema_uses_structured_questions()` — строки 491–502
  - **Строк изменяется:** ~10
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** зафиксировать `mcp[cli]>=2.3,<2.5` (убрать открытую верхнюю границу — на `mcp 2.4.0` падает `test_generate_tool_schema_uses_structured_questions` из-за `"title": "Questions"`). Тест сделать версионно-независимым: вместо точного `properties["questions"] == {...}` проверять `properties["questions"]["type"] == "array"` и `properties["questions"]["items"]["$ref"] == "#/$defs/QuizQuestionSpec"` (убрать жёсткую проверку `"title": "Questions"`).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest` (базовый прогон 100% зелёный до старта правок #56–#63)

- [x] **Шаг 1:** #59 — единый helper извлечения `message`/`warningcode` из `warnings` в клиенте WS
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py` (935 строк), `mcp-server/tests/test_update_module.py` (313)
  - **Точка правки:** `MoodleClient._post_ws()` — якорь; строки 930–933 — подсказка
  - **Строк изменяется:** ~20
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** helper `_failure_from_warnings(warnings, failure_detail) -> MoodleApiError`: при `warnings[0]`-словаре `error = f"{failure_detail}: {warnings[0]['message']}"`, `errorcode = warnings[0]['warningcode']`; иначе fallback `str(w)`. Ветка `if not data.get("success")` (930) вызывает helper вместо `"; ".join(str(w) for w in warnings[:5])`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest tests/test_update_module.py tests/test_moodle_mcp.py`

- [x] **Шаг 2:** #60 — warning о пустом `feedback` у `shortanswer`
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/quiz_xml.py` (351), `mcp-server/tests/test_moodle_mcp.py` (4821)
  - **Точка правки:** `quiz_xml._check_shortanswer()` — якорь; строки 241–269 — подсказка
  - **Строк изменяется:** ~15
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** после проверки `usecase`/fraction пройти по `question.findall("answer")`: если `_plain_text(answer.find("feedback")).strip()==""` → `warnings.append(f"вопрос shortanswer '{label}': у варианта ответа '...' пустой feedback")`. `generate_quiz_xml` уже вызывает `validate_quiz_xml` → правило едино для обоих инструментов.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest tests/test_moodle_mcp.py`

- [x] **Шаг 3:** #57/#61/#62 (Python) — `UpdateModuleSchema` optional + отправка только явно заданных полей
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/course_tools.py` (645), `mcp-server/tests/test_update_module.py` (313)
  - **Точка правки:** `UpdateModuleSchema` — строки 336–355; `_update_module_impl()` — строки 400–410
  - **Строк изменяется:** ~45
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** `name: str | None = Field(default=None, min_length=1)` (пустая `name=""` отклоняется Pydantic-валидатором → `ToolFailure`, а не уходит в PHP no-op); `intro/content/externalurl: str | None = None`; `display: int | None = Field(default=None, ge=0, le=6)`; `visible: int | None = Field(default=None, ge=0, le=1)`. `_update_module_impl()` добавляет ключ в `payload` только если `field in schema.model_fields_set and getattr(schema, field) is not None` — явная пустая строка `""` ОТПРАВЛЯЕТСЯ (это «очистить» для `intro`/`content`); `cmid` и `draftitemid=0` — всегда; главы `chapters[k][*]` — только при `"chapters" in model_fields_set`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest tests/test_update_module.py`

## Этап 1 — Python MCP-сервер (server.py + course_schema.py)

- [x] **Шаг 4:** #56 — обрезка первого/единственного модуля по остатку `max_chars`
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/server.py` (1041), `mcp-server/tests/test_moodle_mcp.py` (4821)
  - **Точка правки:** `_build_materials_text()` — строки 247–285; `_get_course_materials_impl()` — строки 438–457
  - **Строк изменяется:** ~55
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** `_build_materials_text` дополнительно возвращает мап «частично обрезанных» модулей (cmid → скорректированный `content` + `truncated=True`); первый блок обрезается по остатку `max(0, max_chars - included_len)` с маркером `[TRUNCATED: ...]`; `omitted_cmids` — только полностью пропущенные. `_get_course_materials_impl()` после сборки обновляет `modules[i].content`/`modules[i].truncated` и корневой `truncated`; `returned_chars == len(materials)`, `total_chars` — полный объём.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest tests/test_moodle_mcp.py`

- [ ] **Шаг 5:** #58 (путь A) — валидатор дублей непустых `idnumber` в `CourseSchema` → `ToolFailure`
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/course_schema.py` (373), `mcp-server/tests/test_moodle_mcp.py` (4821)
  - **Точка правки:** `CourseSchema` — строки 227–234 (+ `@model_validator`)
  - **Строк изменяется:** ~30
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `@model_validator(mode="after")` на `CourseSchema`: собрать все непустые (после `strip`) `idnumber` из `modules` всех `sections`; дубль → `ValueError("duplicate idnumber '...'")`. В `_build_or_update_course_impl()` это уже ловится как `ValidationError` → `ToolFailure` (до сетевых вызовов). `None`/`""` дублями не считаются. Это **единственная** защита для MCP `build_or_update_course`; PHP-предпроверка (шаг 9) покрывает только прямой REST `local_mcp_populate_course`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest tests/test_moodle_mcp.py`

## Этап 2 — PHP-плагин local_mcp

- [ ] **Шаг 6:** #57/#61/#62 (транспорт) — `null`-дефолты в WS и проброс `null` без кастов
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/update_module.php` (211), `moodle-code/public/local/mcp/classes/local/module_updater.php` (126)
  - **Точка правки:** `update_module::execute_parameters()` — строки 56–88; `update_module::execute()` — строки 121–144; `module_updater::update()` — строки 81–92
  - **Строк изменяется:** ~40
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** `name/intro/content/externalurl/visible/display` → `new external_value(..., VALUE_DEFAULT, null)`; `chapters` остаётся `VALUE_DEFAULT, []`; `idnumber` остаётся `VALUE_DEFAULT, ''` (пустое уже игнорируется). `execute(..., ?string $name = null, ?string $intro = null, ?string $content = null, ?string $externalurl = null, ?int $display = null, ?int $visible = null)`. `module_updater::update()` пробрасывает `null` **без** кастов: `'name' => $params['name']`, `'intro' => $params['intro']`, `'visible' => $params['visible']` (убрать `(string)`/`(int)`).
  - **Ядро к проверке (`search_moodle_core`):** паттерн опционального параметра `external_value(PARAM_*, ..., VALUE_DEFAULT, null)`; **round-trip `""` vs `null`** через `external_api::validate_parameters()` для `PARAM_TEXT`/`PARAM_RAW` — гарантировать, что явно переданный `intro=""` (очистка поля по #61) **не схлопывается в `null`**, а отсутствующий ключ даёт именно `null`; `get_coursemodule_from_id()` (уже используется)
  - **Зависимости:** шаг 3
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/update_module.php && php -l public/local/mcp/classes/local/module_updater.php`; затем `phpcbf`/`phpcs --standard=moodle` (точечно); `vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 7:** #57/#61/#62 (ядро) — merge «null → БД, "" → очистить» + `set_coursemodule_visible()`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate/module_processor.php` (432)
  - **Точка правки:** `module_processor::update_module()` — якорь; строки 288–400 — подсказка
  - **Строк изменяется:** ~65
  - **Модель:** local
  - **Риск:** high
  - **Контракт:** чтение текущих `$data->name`, `$data->intro`, `$data->page`, `$data->externalurl` выполняется **строго сразу после `get_moduleinfo_data()` (строка 334), до любых перезаписей полей `$data` входящими параметрами**. Семантика: `name` — `null`/`''` → текущее из `$data->name` (имя не бывает пустым); `intro` — `null` → текущее, `''` → очистить; `content` — `null` → текущее из `$data->page`, `''` → очистить (НЕ подставлять `$name`); `externalurl` — `null`/`''` → текущее из `$data->externalurl`; `chapters=[]` → не синкать; `display` — `null` → текущий, `0..6` → задать. `populatenamerequired`/`populateurlrequired` — только если и входящее, и текущее значения пусты. После `update_moduleinfo()` (386): при `$visible !== null && (int)$visible !== (int)$cm->visible` → `set_coursemodule_visible((int)$cm->id, (int)$visible, 1, false)`.
  - **Ядро к проверке (`search_moodle_core`):** `set_coursemodule_visible($cmid,$visible,$visibleoncoursepage=1,bool $rebuildcache=true): bool` (course/lib.php:697, `rebuildcache=false` — кэш чистит вызывающий); `get_moduleinfo_data($cm,$course)` → `[$cm,$context,$module,$data,$cw]`; `update_moduleinfo($cm,$data,$course)` → `[$cm,$moduleinfo]`
  - **Зависимости:** шаг 6
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/populate/module_processor.php`; `phpcbf`/`phpcs --standard=moodle`; `vendor/bin/phpunit --testsuite local_mcp_testsuite`
  - **⚠️ Порядок кэша:** `rebuild_course_cache()` вызывается ПОСЛЕ `module_processor::update_module()` на обоих call-сайтах — `module_updater.php:102` и `populate_course.php:401` (сверить номера строк при правке; `set_coursemodule_visible` с `rebuildcache=false` оставляет кэш «грязным» до этого внешнего сброса).

- [ ] **Шаг 8:** #63 — учитывать изменение `summary` секции
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (1223)
  - **Точка правки:** `populate_course::resolve_and_prepare_section()` — якорь; строки 1096–1124 — подсказка
  - **Строк изменяется:** ~15
  - **Модель:** local (точечный багфикс одного метода)
  - **Риск:** low
  - **Контракт:** условие обновления дополнить `|| content_helper::collation_key((string)$section->summary) !== content_helper::collation_key($summary)`; снять guard `if ($summary !== '')` (строка 1110) — всегда `$sectiondata->summary = $summary`, чтобы пустой summary очищал поле; `course_update_section()` вызывается при любом отличии.
  - **Ядро к проверке (`search_moodle_core`):** `course_update_section($courseorid,$section,$data): void` (course/lib.php:1050 → `formatactions::section()->update()`)
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/populate_course.php`; `phpcs`; `vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 9:** #58 (путь B) — предпроверка дублей `idnumber` внутри payload (прямой REST WS)
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (1223)
  - **Точка правки:** `populate_course::collect_claimed_idnumbers()` — якорь; строки 557–575 (+ предпроверка в `execute()` ~254)
  - **Строк изменяется:** ~40
  - **Модель:** local (точечный багфикс одного метода + предпроверка)
  - **Риск:** medium
  - **Контракт:** предпроверка **только внутри входящего payload (`intra-payload`)**, детерминированный обход `sections` → `modules` **в порядке следования**: первый модуль с непустым `idnumber` остаётся, второй и последующие с тем же `modname|mb_strtolower(trim(idnumber))` пропускаются и добавляют `$warnings[] = ['warningcode'=>'populateidnumberdup', 'item'=>..., 'message'=>get_string('populateerror_idnumberdup','local_mcp')]`. Матчинг по существующим модулям (`populateidnumberdup` на 798) не менять. Пустые/`None` не дубли.
  - **Ядро к проверке (`search_moodle_core`):** нет (DML поверх существующего)
  - **Зависимости:** шаг 5 (Python-путь A — первая линия для MCP `build_or_update_course`)
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/populate_course.php`; `phpcs`; `vendor/bin/phpunit --testsuite local_mcp_testsuite`

## Этап 3 — Документация и верификация

- [ ] **Шаг 10:** Синхронизация `docs/API.md` + `CHANGELOG.md`
  - **Слой:** Docs
  - **Файлы:** `docs/API.md`, `CHANGELOG.md`
  - **Строк изменяется:** ~60
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** зафиксировать: (а) `#58` дубль `idnumber` → MCP `build_or_update_course` = `ToolFailure` (`ValidationError`), прямой REST `local_mcp_populate_course` = warning `populateidnumberdup` + пропуск дубля; (б) `#57/#61/#62` — `UpdateModuleSchema` optional, `visible: int | None = None`, семантика `null` (не передано → из БД) vs `""` (явно пусто → очистить для `intro`/`content`); (в) `#56` — `max_chars` обрезает первый модуль; (г) `#60` — warning о пустом `feedback` у `shortanswer`; (д) **compatibility pin `mcp[cli]>=2.3,<2.5`** (примечание о версии MCP SDK). `CHANGELOG.md` — запись патч-релиза (v0.10.2, issues #56–#63) + фиксация pin `mcp>=2.3,<2.5`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 0–9
  - **Проверка:** ревью diff (markdown)

- [ ] **Шаг 11:** Регрессионный чек-лист #56–#63 на обеих СУБД + архив
  - **Слой:** Docs
  - **Файлы:** `docs/tasks-archive.md`
  - **Строк изменяется:** ~25
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** перенос выполненных `[x]` шагов в `docs/tasks-archive.md`; чек-лист: PHPUnit `local_mcp_testsuite` на PostgreSQL 17 (dev) и MySQL 8.4 (staging). Ручная сверка на `localhost:8081` (`update_module`): (1) вызов `update_module(..., visible=0)` → проверить `list_course_materials`, что модуль скрыт (`visible: 0`); (2) последующий вызов `update_module` только с `idnumber` без `visible` → проверить, что модуль остался скрытым (дефолт `None` не меняет видимость). Плюс `list_course_materials`/`build_or_update_course` по #56/#58/#63.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 10
  - **Проверка:** `docker compose -f docker-compose.staging.yml exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`
