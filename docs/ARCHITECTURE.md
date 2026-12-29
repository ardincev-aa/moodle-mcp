# Архитектура Moodle MCP

Документ описывает внутреннее устройство системы и поток данных. Целевая платформа — **Moodle 5.3+** (проверено на 5.3.2). Полные контракты API — `docs/API.md`; локальное окружение — `docs/LOCAL_DEV.md`; production — `docs/DEPLOYMENT.md`.

## 1. Общая схема

```text
+-------------------+    MCP (stdio / http)   +-----------------------+
|   AI Client       | <---------------------> |   Python MCP Server   |
| (Cline / Harness) |   структурированные     |    (mcp >=2.4.1,<2.5) |
|  = LLM-контент    |   вопросы / XML         |   сборка + валидация  |
+-------------------+                         +-----------+-----------+
                                                          | Moodle REST API
                                                          v
                                            +-----------------------------+
                                            |        Moodle 5.3+          |
                                            |   local_mcp plugin          |
                                            +-------------+---------------+
                                                          v
                                            +-----------------------------+
                                            |  mod_qbank / qformat_xml    |
                                            |  PostgreSQL 17 / MySQL 8.4  |
                                            +-----------------------------+
```

- Содержание вопросов формирует агент-клиент (LLM на стороне клиента): MCP-сервер не вызывает внешнюю LLM, а только собирает и валидирует XML и вызывает REST API Moodle.
- Транспорт MCP: по умолчанию `stdio`; для удалённого доступа/Docker — `streamable-http` (`MCP_TRANSPORT`/`MCP_HOST`/`MCP_PORT`/`MCP_PATH`/`MCP_MAX_REQUEST_BODY_SIZE`; вне loopback обязателен `MCP_AUTH_TOKEN`).

## 2. Компоненты

### 2.1. Python MCP-сервер (`mcp-server/`)

SDK `mcp` (`MCPServer`), синхронный клиент Moodle REST `httpx.Client` (POST с данными формы, в тестах можно передать `httpx.MockTransport`), конфигурация `pydantic-settings` (`Settings`: `MOODLE_URL`, `MOODLE_TOKEN`, `MOODLE_SERVICE`). Транспорт настраивается `parse_transport_args()` (`stdio` по умолчанию, `streamable-http`; лимит тела `MCP_MAX_REQUEST_BODY_SIZE`, по умолчанию 25 МиБ — под файлы ≤ 15 МБ в base64).

**MCP-инструменты (11):**

| Инструмент | Назначение |
|---|---|
| `generate_quiz_xml` | Сборка `<quiz>` XML из структурированных вопросов (`multichoice`, `truefalse`, `shortanswer`). `fraction`/подписи выставляет сервер (инверсия feedback структурно невозможна), лимит 30 вопросов, CDATA с безопасным разрывом `]]>`, санитайзер HTML (`ALLOWED_HTML_TAGS`, «голый» `&`, плейсхолдеры `<порт>`). Постобработка тем же валидатором, что `validate_quiz_xml`. |
| `validate_quiz_xml` | Well-formed XML (`xml.etree.ElementTree`); **структурный контракт** как в `docs/API.md` §1.2: локальное имя корня ровно `quiz` (без namespace/префикса); `<question>` — только прямые дети `<quiz>`; минимум один вопрос с `type` ≠ `category`. Отказ структуры — `QuizXmlError` → `valid: false`. **Семантика** (после структуры): `truefalse` — пара `100`/`0` и отсутствие инверсии feedback; `shortanswer` — `<usecase>` 0\|1 и ответ с `fraction="100"`; CJK рядом с кириллицей/латиницей; warnings: пустой feedback, смешение алфавитов в слове, неэкранированные `<...>` вне whitelist. |
| `import_quiz_xml` | POST `local_mcp_import_xml` (`courseid`, `xmlcontent`, `categoryname`). |
| `create_quiz` | Создание `mod_quiz` и привязка вопросов; `intro` санитизируется `course_schema.sanitize_html_fragment()` (`nh3.clean()` по whitelist). |
| `list_course_materials` | Дерево `sections[] -> modules[]` без контента (`supported`, `char_count_estimate`, `visible`, `idnumber`, `is_system`, `url`); `qbank` скрыт по умолчанию (`include_system=true`). |
| `get_course_materials` | Пакетное чтение очищенного текста/Markdown по `cmids` + обрезка под `max_chars` (60000; `[TRUNCATED: ...]`, `omitted_cmids`). |
| `build_or_update_course` | Идемпотентный цикл: `find_or_create_category` → `ensure_course` → импорт inline-XML quiz → `populate_course` (см. §4). |
| `find_courses` | Поиск/пагинация (`offset`/`limit` 1..200), `total`/`has_more`. |
| `cleanup_empty_sections` | Удаление пустых видимых секций (`dry_run=true` — отчёт). |
| `upload_course_resource` | Файл ≤ 15 МБ в draft-зону (`upload_draft_file`) + `resource` через `populate_course(mode=append)`; `file_path` XOR `file_content_base64`+`filename`. |
| `update_module` | Точечное обновление одного модуля по `cmid` (`page`/`book`/`url`/`resource`/`label`), `idnumber`/`visible`, draft-файл для `resource`. |

### 2.2. PHP-плагин `local_mcp` (`moodle-code/public/local/mcp/`)

Веб-сервисы сервиса `mcp`:
- **запись (8):** `local_mcp_import_xml`, `local_mcp_create_quiz`, `local_mcp_find_or_create_category`, `local_mcp_ensure_course`, `local_mcp_populate_course`, `local_mcp_delete_empty_sections`, `local_mcp_upload_draft_file`, `local_mcp_update_module`;
- **чтение (3, тип `read`):** `local_mcp_find_courses`, `local_mcp_get_course_structure`, `local_mcp_get_module_content`.

**Разграничение прав:**
- `db/services.php` декларирует capabilities только у `local_mcp_import_xml` (`moodle/question:add`) и `local_mcp_find_or_create_category` (`moodle/category:manage`); у остальных `'capabilities' => ''`, контроль в `execute()`/`create_module()`. Причина: `external_api::validate_context()` требует **все** перечисленные capabilities (логическое И).
- `create_quiz`: `moodle/course:manageactivities` (execute), `mod/quiz:addinstance` и `moodle/question:useall` (create_module).
- `populate_course`: `moodle/course:manageactivities` (execute), `mod/<modtype>:addinstance` на каждый модуль (`add_moduleinfo()` сам capability не проверяет), `moodle/question:useall` для вопросов quiz, `moodle/course:activityvisibility` при смене `cm.visible`; `required_capability_exception` пробрасывается, а не превращается в warning. Один вызов охвачен `start_delegated_transaction()`; `rollback($e)` принимает Throwable и перебрасывает его. Файлы/кеш/события вне SQL-транзакции и предыдущие REST MCP-цикла не обещаются атомарными (`populatepartial`).
- `ensure_course`: `moodle/course:create` (создание), `:update` (обновление), `:changecategory` (фактический перенос).
- `delete_empty_sections`: `moodle/course:update`.
- `upload_draft_file`: `validate_context(context_system)` (токен), `execute()` — `moodle/user:manageownfiles` в `context_user::instance($USER->id)`.
- `update_module`: `validate_context(context_system)` до поиска `cmid`; `moodle/course:manageactivities` в `context_module` (в `module_updater`).
- Read-сервисы capability не декларируют: `execute()` допускает `moodle/course:view` либо активную запись (`is_enrolled()`); `find_courses` валидирует системный контекст и скрывает курсы без `moodle/course:viewhiddencourses`.

**Ключевые особенности реализации:**
1. **Банк вопросов (`mod_qbank`, `CONTEXT_MODULE`):** экземпляр банка — `core_question\local\bank\question_bank_helper::get_default_open_instance_system_type($course, true)`, работа в контексте `context_module::instance($cm->id)`; права — `require_capability('moodle/question:add')`.
2. **Импорт только через `qformat_xml`:** вывод импортера буферизуется (`set_display_progress(false)` + `ob_start()/ob_get_clean()`), иначе HTML-логи ломают JSON-ответ WS; XML — `DOMDocument::loadXML($xmlcontent, LIBXML_NONET)` без внешних сущностей, затем проверка того же структурного контракта, что §1.2 (`quiz_xml_structure::validate()` до поиска курса); коды отказа — `invalidxml` / `noquestions` / `emptyxml`.
3. **Дедупликация и категории:** плагин заранее проверяет дубликаты в целевой категории (сравнение имён через `collation_key()`), гарантирует существование категории; при нулевом импорте возвращает ошибку/предупреждение, а не `success=true`.
4. **Privacy API:** `classes/privacy/provider.php` (`null_provider`) — собственных таблиц с персональными данными нет.
5. **Модульная структура:** `populate\module_processor` (`SUPPORTED_MODS`, `create_module()`, `build_module_info()`, `update_module()`, `reorder_section_modules()`), `populate\book_helper`, `populate\quiz_helper`, `populate\assign_helper`, `local\module_updater` (точечное обновление по `cmid`); `populate_course` — тонкий WS-слой над `course_populator`. Публичный WS-контракт и warning-коды (`populatedb`, `populateidnumbertoolong`, `populateidnumberdup`, `quizshrinkblocked`) сохранены.
6. **Автонастройка аккаунта:** `classes/setup/role_manager` (роль `mcp_service` с правами из `get_required_capabilities()`, диагностика из 5 проверок), UI `setup.php` (`admin_externalpage`), CLI `cli/setup_service_user.php`.

**Чтение структуры и материалов:**
- Каноническая схема симметрична наполнению: секция — `sectionid/section/name/summary/visible/available`; модуль — `cmid/modname/name/idnumber/visible/uservisible/is_system/url/supported/char_count_estimate`.
- Поддерживаемые модули: `page`, `book`, `label`, `resource` (`.txt/.md/.html/.docx/.pdf`, лимит 15 МБ), `quiz`, `assign`, `url` (+ `course_sections.summary`). Для `url` читается только `externalurl` (плейсхолдеры `http://`/`https://` считаются пустыми, `content_helper::normalize_external_url()`); `quiz` — вопросы с вариантами и отметкой правильного (нужно `mod/quiz:viewreports` либо `moodle/question:viewall`/`:useall`); `assign` — Markdown-сводка (макс. балл, сроки, типы сдачи, очищенный `intro`).
- Недоступные секции (`section_info::uservisible = false`) отдаются без утечки данных: пустые `name`/`summary`/`modules`, запись сохраняется (видны номер и `visible`). `get_module_content` учитывает и доступность секции: недоступный модуль → пустой `content`/`name` + warning `cmhidden`.
- Warning-коды `get_module_content`: `cmnotfound`, `cmhidden`, `urlmissing`, `accessdenied`, `unsupportedmod`, `unsupportedfile`, `filetoolarge`, `filemissing`, `pdftotextmissing`, `pdftotextfailed`, `pdfempty`; course-level — `contenterroraccessdenied`/`contenterrorcourseinvalid`. Все warning-коды — `PARAM_ALPHANUM` (без `_`).
- Извлечение текста — `classes/content_helper.php`: файлы через `stored_file::copy_content_to_temp()` (temp-копия + `@unlink`), HTML → `html_to_clean_text()` поверх `html_to_text()`, `.docx` — `ZipArchive` + `DOMDocument`, `.pdf` — `pdftotext` (`poppler-utils`). `get_course_structure` тела не извлекает: оценка объёма по минимальным колонкам, для `resource` — `estimate_resource_chars()` (txt/md/html; docx/pdf → 0; > лимита → 0).
- Только Moodle DML API (`get_fast_modinfo()`, `$DB->get_records()`); сортировка секций/модулей в PHP по числовым ID (совместимо с PostgreSQL и MySQL 8.4).


## 3. Контракты веб-сервисов и MCP-инструментов

Полные контракты — параметры запросов, поля ответов, ошибки, схемы `QuizQuestionSpec`/`UpdateModuleSchema`/`CourseSchema`, таблицы всех 11 WS-функций — вынесены в `docs/API.md`. Ключевые положения:

- 8 write-сервисов и 3 read-сервиса (§2.2); capability декларативно заданы только у `local_mcp_import_xml` и `local_mcp_find_or_create_category`, остальные проверяются в `execute()`/`create_module()`.
- Все ответы WS — JSON (`moodlewsrestformat=json`); при `moodle_exception` ответ содержит `exception`, `errorcode`, `message` (клиент предпочитает `message`).
- Булевы параметры payload клиент сериализует как `1`/`0` (`normalize_ws_bool()`); warning-коды — `PARAM_ALPHANUM`.


## 4. Идемпотентный курс (`build_or_update_course`)

Полный цикл за один вызов (`_build_or_update_course_impl()` в `course_tools.py`):

1. Валидация `CourseSchema.model_validate(schema)` (Pydantic v2, discriminated union по `type`); `ValidationError` → `ToolFailure` (`loc: msg`).
2. Предполётная проверка inline-XML (`_validate_quiz_xml()`) до сетевых вызовов; quiz без `question_ids` и `xmlcontent` → warning `quizwithoutquestions`.
3. `find_or_create_category(category_name)` → `categoryid` (`created`).
4. `ensure_course(shortname, fullname, categoryid, summary_html, visible=visible_on_create)` → `courseid`, `created`; при обновлении `visible` не перетирается.
5. Inline-XML quiz-модулей → `import_quiz_xml(..., categoryname="{fullname[:80]}/Quiz {n}")`; `questionids` подставляются в позиционно соответствующий payload (`section_to_payload()` сохраняет порядок).
6. `resource` с `file_path`: `upload_draft_file()` → `draftitemid` (файл > 15 МБ отклоняется до сети).
7. `populate_course(courseid, sections[], mode, allow_shrink)` → `sectionsprocessed`, `modulescreated`, `modulesupdated`, `modulesdeleted`, `modules[]` (`modname`, `name`, `action` = `created`/`updated`, `cmid`).
8. При `remove_empty_sections=true`: `delete_empty_sections(courseid, dry_run=false)` → `sectionsdeleted`.

**Схема `CourseSchema`** (поля всех 7 моделей модулей и валидаторы — в `docs/API.md` §1.11.1):
- Тексты (`summary`, `intro`, `content`, главы) задаются в Markdown и конвертируются `markdown_to_html()`: `markdown` (`extra`/`sane_lists`) + `nh3.clean()` по whitelist тегов/атрибутов.
- `section_to_payload()` — единственная точка сериализации в payload WS; `label` name выводится из текста без тегов (`_label_name()`).
- Матчинг модулей в `replace`: по `course_modules.idnumber`, затем по ключу `modname|name` (label — хэш текста через `label_text::resolve`); совпавший модуль переносится в целевую секцию с сохранением `cmid`; дубликаты `idnumber` → `populateidnumberdup`. План `population_plan::prepare` валидирует схему до мутаций; неупомянутые модули/секции **не удаляются** (#77).
- `QuizModule` принимает ровно один источник вопросов: `question_ids` **или** `xmlcontent`; `sectionnum = -1` — секция ищется по точному имени `name` и создаётся в конце курса.
- Идемпотентность: курс по `shortname`, категория по имени; `mode="replace"` обновляет перечисленные модули на месте; пустой `sections=[]` отклоняется (`emptyreplace`). Один WS `populate_course` — делегированная транзакция Moodle; цикл `build_or_update_course` — цепочка отдельных REST без общего отката (в `ToolFailure` — `completed_stages`). `delete_empty_sections` только после успешного populate.
- Гейт усечения (#43): в `replace` уменьшение числа вопросов quiz без `allow_shrink=true` → `\moodle_exception` `errorcode='quizshrinkblocked'`; `populate_course::process_module()` пробрасывает его наружу, не маскируя под `populatedb`.

## 5. Кросс-БД правила (PostgreSQL dev → MySQL 8.4 prod)

- Только Moodle DML API (`$DB->get_records()`, `get_fast_modinfo()`, `get_records_sql`/`count_records_sql`); запрещены сырые SQL с `LIKE`, конкатенацией `||`, сравнением `TEXT`-полей через `=` (использовать `sql_like`, `sql_concat`, `sql_compare_text`).
- Выборка по числовым ID и сборка/сортировка дерева в PHP — без диалектных конструкций. В `GROUP BY` перечислять все неагрегированные колонки `SELECT` (`ONLY_FULL_GROUP_BY`); не использовать зарезервированные слова MySQL (`rank`, `groups`, `system`, `window`, `lateral`, `empty` и др.) как алиасы.
- MySQL 8.4 (`utf8mb4_unicode_ci`) регистронезависим и `PAD SPACE`; PostgreSQL 17 — регистрозависим. Сравнение имён (категории, `shortname`) — коллационно через `content_helper::collation_key()`.
- Перед релизом PHPUnit-сьют `local_mcp_testsuite` прогоняется на обеих СУБД: PostgreSQL 17 (dev) и MySQL 8.4 (локальный staging) — команды в `docs/LOCAL_DEV.md`.

