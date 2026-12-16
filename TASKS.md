# Текущий план: v0.8.0 Этап 3 — поддержка модуля заданий mod_assign (#29)
**Issue:** #29

> Двухролевой пайплайн: архитектор (облако) → исполнитель (qwen4-35b-a3b), шаги по одному.
> Порядок: Python-схема → Python-клиент → PHP create/update → PHP read → PHPUnit → pytest → Docs.
> `list_course_materials` — это MCP-инструмент (Python) поверх WS `local_mcp_get_course_structure` (PHP `get_course_structure.php`).

- [x] **Шаг 1:** Python — `AssignModule` в `course_schema.py`
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/course_schema.py` (275 строк)
  - **Точка правки:** `course_schema.AssignModule` (новая модель после `QuizModule`, ~строка 137); `CourseModule` union (строки 140–143); `section_to_payload()` (строки 249–259)
  - **Строк изменяется:** ~50 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - `class AssignModule(BaseModel)`: `type: Literal["assign"]`; `name: str = Field(min_length=1)`; `intro: str = ""`; `idnumber: str | None = Field(default=None, max_length=100)`; `duedate: int | None = None`; `allowsubmissionsfromdate: int = Field(0, ge=0)`; `grade: float = Field(100.0, gt=0)`; `submissiontypes: Literal["onlinetext","file","onlinetext,file"] = "onlinetext"`; `visible: int = Field(1, ge=0, le=1)`.
    - Добавить `AssignModule` в `CourseModule` (discriminated union `type`).
    - `section_to_payload()` ветка assign: `{"modname":"assign","name":module.name,"intro":markdown_to_html(module.intro),"content":"","visible":int(module.visible),"idnumber":module.idnumber or "","duedate":int(module.duedate or 0),"allowsubmissionsfromdate":int(module.allowsubmissionsfromdate),"grade":float(module.grade),"submissiontypes":module.submissiontypes}`. Маппинг в `assignsubmission_*` — НЕ в Python (делает PHP в шаге 3).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 2:** Python — сериализация assign в `moodle_client.py::populate_course()`
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py` (887 строк)
  - **Точка правки:** `MoodleClient::populate_course()` — строки 649–679 (ветка `if module.get("modname") == "assign":` после quiz)
  - **Строк изменяется:** ~15 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** добавить в payload для assign: `payload[f"{base_m}[duedate]"] = module.get("duedate", 0)`; `payload[f"{base_m}[allowsubmissionsfromdate]"] = module.get("allowsubmissionsfromdate", 0)`; `payload[f"{base_m}[grade]"] = module.get("grade", 100.0)`; `payload[f"{base_m}[submissiontypes]"] = module.get("submissiontypes", "onlinetext")`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 1
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 3:** PHP — `assign_helper.php` + диспетчеризация `module_processor.php` + поля `execute_parameters()`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate/assign_helper.php` (новый, ~80), `.../populate/module_processor.php` (408), `.../populate_course.php` (1092)
  - **Точка правки:** `module_processor::SUPPORTED_MODS` (строка 40 — `'assign'`); `populate_course::execute_parameters()` (строки 56–99 — 4 поля в `$modulestructure` + описание `modname`); `module_processor::build_module_info()` (строки 193–233 — `case 'assign':`); `module_processor::create_module()` (после строки 130); `module_processor::update_module()` (после строки 362); новый `assign_helper::apply_module_fields()`.
  - **Строк изменяется:** ~120 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:**
    - `populate_course::execute_parameters()` `$modulestructure` += `duedate` (PARAM_INT, default 0), `allowsubmissionsfromdate` (PARAM_INT, default 0), `grade` (PARAM_FLOAT, default 100.0), `submissiontypes` (PARAM_TEXT, default `'onlinetext'`); описание `modname`: `...|assign`.
    - `assign_helper::apply_module_fields(object $data, array $module): void`: `$data->duedate = max(0,(int)($module['duedate'] ?? 0));` `$data->allowsubmissionsfromdate = max(0,(int)($module['allowsubmissionsfromdate'] ?? 0));` `$data->grade = (float)($module['grade'] ?? 100.0); if ($data->grade <= 0) { $data->grade = 100.0; }` `$data->alwaysshowdescription = 1; $data->submissiondrafts = 0; $data->requiresubmissionstatement = 0;` `$types = array_map('trim', explode(',', (string)($module['submissiontypes'] ?? 'onlinetext')));` `$data->assignsubmission_onlinetext_enabled = in_array('onlinetext',$types,true) ? 1 : 0;` `$data->assignsubmission_file_enabled = in_array('file',$types,true) ? 1 : 0;` `$data->assignsubmission_file_maxfiles = 20; $data->assignsubmission_file_maxsizebytes = 0;`
    - `create_module()`: после `build_module_info()` — `if ($modtype === 'assign') { assign_helper::apply_module_fields($moduleinfo, $module); }`. `update_module()`: `else if ($modtype === 'assign') { assign_helper::apply_module_fields($data, $module); }` перед `update_moduleinfo()`. `assign::update_instance()` сам зовёт `assign_grade_item_update()` через `update_gradebook()` — отдельный вызов НЕ нужен. Матчинг `(assign,idnumber)`→`(assign,name)` уже покрыт `process_module()` — правок в нём нет.
  - **Ядро к проверке (`search_moodle_core`):** сверено планированием: `assign_add_instance()`/`assign_update_instance()` (`mod/assign/lib.php`), `assign::add_instance()`/`update_instance()`/`save_plugin_settings()` (`mod/assign/locallib.php`), `assign_grade_item_update()` (`mod/assign/lib.php:1011`). Builder: 1 запрос `search_moodle_core("assignsubmission_file get_settings maxfiles maxsizebytes")` (`limit:1`) для дефолтов `maxfiles`/`maxsizebytes`.
  - **Зависимости:** нет (контракт самодостаточен, имена полей фиксированы шагами 1–2)
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/populate/assign_helper.php` + `phpcbf --standard=moodle` + `phpcs --standard=moodle` (то же для `module_processor.php`, `populate_course.php`); `find public/local/mcp -name '*.php' -exec php -l {} +`; `vendor/bin/phpunit --testsuite local_mcp_testsuite`.

- [x] **Шаг 4:** PHP — чтение assign в `get_course_structure.php` + `get_module_content.php`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/get_course_structure.php` (535), `.../get_module_content.php` (688)
  - **Точка правки:** `get_course_structure::evaluate_module_content_support()` (строки 361–433 — `case 'assign':`); `get_module_content::execute()` switch (строки 208–289 — `case 'assign':`); новый `get_module_content::read_assign()`.
  - **Строк изменяется:** ~60 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - `evaluate_module_content_support()` `case 'assign':` — `$assign = $DB->get_record('assign', ['id' => $cm->instance], 'intro', IGNORE_MISSING);` нет → `[false,0]`; иначе `[true, mb_strlen(content_helper::html_to_clean_text((string)$assign->intro))]`.
    - `get_module_content` `case 'assign':` → `[$content,$format] = self::read_assign($cm);`. Структура `module_content_structure()` НЕ меняется (метаданные идут в `content`).
    - `read_assign(\core_course\cm_info $cm): array` → `[content,'markdown']`: запись `assign` (`*`,`IGNORE_MISSING`); Markdown-блок: `Макс. балл` (`format_float(grade,2,false,true)` при `grade>0`), `Срок сдачи` (`userdate(duedate)` при `duedate>0`), `Начало приёма` (`userdate(allowsubmissionsfromdate)` при `>0`), затем `content_helper::html_to_clean_text(intro)`. Типы сдачи (опционально): `$DB->get_fieldset_select('assign_plugin_config','plugin','assignment = ? AND subtype = ? AND name = ? AND value = ?',[$cm->instance,'assignsubmission','enabled','1'])`. Пустая запись → `['','markdown']`.
  - **Ядро к проверке (`search_moodle_core`):** нет (DML + `content_helper::html_to_clean_text()`)
  - **Зависимости:** шаг 3
  - **Проверка:** `php -l`/`phpcbf`/`phpcs --standard=moodle` по `get_course_structure.php` и `get_module_content.php`; `vendor/bin/phpunit --testsuite local_mcp_testsuite`.

- [x] **Шаг 5:** PHP — PHPUnit-тесты assign (создание/обновление/чтение)
  - **Слой:** PHP
  - **Файлы:** `tests/populate_course_test.php` (2417, append-only), `tests/content_test.php` (1008, append-only) — не под `/split-file`
  - **Точка правки:** новые тесты в конец классов (якорь — последний существующий тест)
  - **Строк изменяется:** ~150 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** `test_populate_course_create_assign()` (append: `success=true`, `action=created`, `assign.grade==76` (колонка `assign.grade` — bigint, `round(75.5)`), `duedate>0`, `assign_plugin_config` содержит onlinetext+file); `test_populate_course_update_assign_by_idnumber_keeps_cmid()` (replace, `action=updated`, `cmid` тот же, имя и `assign.id` обновлены); `test_populate_course_update_assign_by_name_keeps_cmid()` (fallback по `(assign,name)`); `test_get_module_content_assign()` (content содержит очищенный intro и `Макс. балл`, `format==='markdown'`). Каждый: `resetAfterTest(true)` + `setAdminUser()`, результат через `external_api::clean_returnvalue()`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 3–4
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [x] **Шаг 6:** Python — pytest для `AssignModule` + сериализации
  - **Слой:** Python
  - **Файлы:** `mcp-server/tests/test_moodle_mcp.py` (3610, append-only)
  - **Точка правки:** новые тесты в конец файла (`httpx.MockTransport`)
  - **Строк изменяется:** ~120 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** валидация `AssignModule` (`grade=0`→`ValidationError`, `submissiontypes='pdf'`→`ValidationError`, `idnumber` 101→`ValidationError`, дефолты); `section_to_payload()` assign (`duedate None→0`, `submissiontypes` строкой); `MoodleClient.populate_course()` с assign → payload содержит `duedate`, `allowsubmissionsfromdate`, `grade`, `submissiontypes`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 1–2
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 7:** Docs — README / ARCHITECTURE / CHANGELOG / moodle-api-notes
  - **Слой:** Docs
  - **Файлы:** `README.md` (185), `docs/ARCHITECTURE.md` (174), `CHANGELOG.md` (139), `.clinerules/moodle-api-notes.md` (120)
  - **Точка правки:** перечни поддерживаемых модулей / `CourseSchema` / `[0.8.0] — Добавлено` / новый раздел «Модуль `assign`»
  - **Строк изменяется:** ~80 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** README (assign в списках модулей + пример схемы); ARCHITECTURE (`AssignModule`, assign в чтении, таблица WS `populate_course` — поля `duedate/allowsubmissionsfromdate/grade/submissiontypes`); CHANGELOG (`[0.8.0] — Добавлено` — буллет mod_assign); `moodle-api-notes.md` — раздел «Модуль `assign`»: `assign_add_instance`/`assign_update_instance`, `assign::update_instance()` сам зовёт `assign_grade_item_update()` через `update_gradebook()`, флаги `assignsubmission_<type>_enabled` через `save_plugin_settings()`; **строго ≤120 строк** (при превышении сжать/смержить разделы). `version.php` НЕ трогать (бамп — release-шаг).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 1–6
  - **Проверка:** `wc -l .clinerules/moodle-api-notes.md`
