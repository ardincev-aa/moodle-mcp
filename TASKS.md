# Текущий план: v0.3.0 — идемпотентное создание и наполнение корпоративных курсов по CourseSchema (Markdown → HTML)

> Функция `build_or_update_course`: Markdown-схема курса → очищенный HTML → `find_or_create_category` → `ensure_course` → (импорт вопросов quiz в подкатегорию) → `populate_course`.
> Слои изолированы: Шаги 1–4 — только PHP, Шаги 5–7 — только Python.

- [ ] **Шаг 1:** WS `local_mcp_find_or_create_category` (write).
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/find_or_create_category.php`, `moodle-code/public/local/mcp/lang/en/local_mcp.php`
  - **Контракт:**
    - `namespace local_mcp\external;` + `use core_external\{external_api, external_function_parameters, external_single_structure, external_value, external_warnings};` + `defined('MOODLE_INTERNAL') || die();` + `require_once($CFG->dirroot . '/course/lib.php');` (для `core_course_category`).
    - `execute_parameters()`: `name` (`external_value(PARAM_TEXT)`), `parentname` (`external_value(PARAM_TEXT, ..., VALUE_DEFAULT, '')`).
    - `execute_returns()`: `success` (PARAM_BOOL), `categoryid` (PARAM_INT), `created` (PARAM_BOOL), `warnings` (`external_warnings`).
    - `execute(string $name, string $parentname = ''): array`:
      1. `validate_parameters(...)`; `$name = trim($name); $parentname = trim($parentname);` пустое `name` → `failure('categoryemptyname', 'name', get_string('categoryerror_emptyname','local_mcp'))`.
      2. Родитель через **сравнение в PHP** (кросс-БД): `$all = $DB->get_records('course_categories', null, 'sortorder ASC');` если `$parentname === ''` → `$parentid = 0`; иначе найти запись с `(string)$row->name === $parentname` (точное совпадение); нет → `failure('parentnotfound', 'parentname', ...)`.
      3. Найти категорию с `(string)$row->name === $name` и `(int)$row->parent === $parentid` (PHP-цикл по `$all`). Найдена → `['success'=>true,'categoryid'=>(int)$row->id,'created'=>false,'warnings'=>[]]`.
      4. Иначе: `$parentcat = $parentid ? \core_course_category::get($parentid, IGNORE_MISSING) : null;` `$ctx = $parentcat ? $parentcat->get_context() : \context_system::instance();` `validate_context($ctx); require_capability('moodle/category:manage', $ctx);` → `$cat = \core_course_category::create((object)['name'=>$name,'parent'=>$parentid,'description'=>'','visible'=>1]);` → `['success'=>true,'categoryid'=>(int)$cat->id,'created'=>true,'warnings'=>[]]`.
      5. `dml_exception` → `failure('categorydb', 'category', get_string('categoryerror_db',...))`; `moodle_exception` при create → `failure('categorycreatefailed', 'name', get_string('categoryerror_createfailed',...))`.
    - `failure(string $code, string $item, string $message): array` → `['success'=>false,'categoryid'=>0,'created'=>false,'warnings'=>[['warningcode'=>$code,'item'=>$item,'message'=>$message]]]`.
    - Lang: `categoryerror_emptyname`, `categoryerror_parentnotfound`, `categoryerror_createfailed`, `categoryerror_db`, `categoryerror_accessdenied`.
    - Коды (PARAM_ALPHANUM, без `_`): `categoryemptyname`, `parentnotfound`, `categorycreatefailed`, `categorydb`, `categoryaccessdenied`.
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [ ] **Шаг 2:** WS `local_mcp_ensure_course` (write).
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/ensure_course.php`, `moodle-code/public/local/mcp/lang/en/local_mcp.php`
  - **Контракт:**
    - `namespace local_mcp\external;` + `use core_external\{external_api, external_function_parameters, external_single_structure, external_value, external_warnings};` + `require_once($CFG->dirroot . '/course/lib.php');`
    - `execute_parameters()`: `shortname` (PARAM_TEXT), `fullname` (PARAM_TEXT), `categoryid` (PARAM_INT), `summary` (PARAM_RAW, VALUE_DEFAULT, ''), `visible` (PARAM_INT, VALUE_DEFAULT, 0).
    - `execute_returns()`: `success` (PARAM_BOOL), `courseid` (PARAM_INT), `created` (PARAM_BOOL), `visible` (PARAM_INT), `warnings` (`external_warnings`).
    - `execute(string $shortname, string $fullname, int $categoryid, string $summary = '', int $visible = 0): array`:
      1. `validate_parameters(...)`; `$shortname = trim($shortname); $fullname = trim($fullname);` пусто → `failure('courseemptyshortname'|'courseemptyfullname', 'shortname'|'fullname', ...)`.
      2. `$category = \core_course_category::get($categoryid, IGNORE_MISSING);` `null` → `failure('coursecategoryinvalid', 'categoryid', ...)`.
      3. `$existing = $DB->get_record('course', ['shortname' => $shortname], '*', IGNORE_MISSING);`
      4. **Не найден** → `require_capability('moodle/course:create', $category->get_context());` → `create_course((object)['shortname'=>$shortname,'fullname'=>$fullname,'category'=>$categoryid,'summary'=>$summary,'summaryformat'=>FORMAT_HTML,'visible'=>(int)$visible,'format'=>'topics']);` → `created=true`, `visible=(int)$course->visible`.
      5. **Найден** → `$cctx = \context_course::instance($existing->id); require_capability('moodle/course:update', $cctx);` → `$existing->fullname = $fullname; $existing->category = $categoryid; $existing->summary = $summary; $existing->summaryformat = FORMAT_HTML; update_course($existing);` — **НЕ менять** `visible` (остаётся прежним); `created=false`, `visible=(int)$existing->visible`.
      6. `dml_exception` → `failure('coursedb', ...)`; `moodle_exception` при create/update → `failure('coursecreatefailed'|'courseupdatefailed', ...)`.
    - `failure()` → `['success'=>false,'courseid'=>0,'created'=>false,'visible'=>0,'warnings'=>[...]]`.
    - Lang: `courseerror_emptyshortname`, `courseerror_emptyfullname`, `courseerror_categoryinvalid`, `courseerror_createfailed`, `courseerror_updatefailed`, `courseerror_db`.
    - Коды: `courseemptyshortname`, `courseemptyfullname`, `coursecategoryinvalid`, `coursecreatefailed`, `courseupdatefailed`, `coursedb`.
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [ ] **Шаг 3:** WS `local_mcp_populate_course` (write).
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php`, `moodle-code/public/local/mcp/lang/en/local_mcp.php`
  - **Контракт:**
    - `namespace local_mcp\external;` + `use core_external\{external_api, external_function_parameters, external_multiple_structure, external_single_structure, external_value, external_warnings};` + `use local_mcp\external\create_quiz;` + `require_once($CFG->dirroot . '/course/modlib.php');` + `require_once($CFG->dirroot . '/mod/book/lib.php');`
    - `execute_parameters()`:
      - `courseid` (PARAM_INT)
      - `mode` (`external_value(PARAM_ALPHA, ..., VALUE_DEFAULT, 'replace')`) — `replace|append`
      - `sections` — `external_multiple_structure` из section-structure:
        - `sectionnum` (PARAM_INT, **VALUE_DEFAULT, -1**)
        - `name` (PARAM_TEXT, VALUE_DEFAULT, '')
        - `summary` (PARAM_RAW, VALUE_DEFAULT, '')
        - `visible` (PARAM_INT, VALUE_DEFAULT, 1)
        - `modules` — `external_multiple_structure` из module-structure:
          - `modname` (`external_value(PARAM_ALPHA)`) — `label|page|book|quiz`
          - `name` (PARAM_TEXT, VALUE_DEFAULT, '')
          - `intro` (PARAM_RAW, VALUE_DEFAULT, '')
          - `content` (PARAM_RAW, VALUE_DEFAULT, '')
          - `visible` (PARAM_INT, VALUE_DEFAULT, 1)
          - `chapters` — `external_multiple_structure` из: `title` (PARAM_TEXT), `content` (PARAM_RAW, VALUE_DEFAULT, ''), `subchapter` (PARAM_INT, VALUE_DEFAULT, 0)
          - `questionids` — `external_multiple_structure(new external_value(PARAM_INT), ..., VALUE_DEFAULT, [])`
          - `maxgrade` (PARAM_FLOAT, VALUE_DEFAULT, 10.0)
    - `execute_returns()`: `success` (PARAM_BOOL), `courseid` (PARAM_INT), `sectionsprocessed` (PARAM_INT), `modulescreated` (PARAM_INT), `modulesdeleted` (PARAM_INT), `warnings` (`external_warnings`).
    - `execute(int $courseid, string $mode = 'replace', array $sections = []): array`:
      1. `validate_parameters`; `get_course` (try/catch → `populatecourseinvalid` / `populatedb`); `$context = \context_course::instance($courseid); validate_context($context); require_capability('moodle/course:manageactivities', $context);` + перед созданием модуля каждого типа: `mod/<modname>:addinstance` (`mod/page:addinstance`, `mod/book:addinstance`, `mod/label:addinstance`, `mod/quiz:addinstance`).
      2. `$modinfo = get_fast_modinfo($course);` кэш «cmid секций» из `$modinfo->get_sections()`.
      3. Для каждой секции:
         - **Разрешение секции по `sectionnum`:**
           - `-1` (дефолт): найти по точному `name` (`$DB->get_records('course_sections', ['course'=>$courseid])` + сравнение `(string)$row->name === trim($name)` в PHP); не найдена → `$section = course_create_section($courseid);` (в конец).
           - `0`: целевая нулевая секция «Общее» — `$DB->get_record('course_sections', ['course'=>$courseid,'section'=>0])`.
           - `> 0`: `$DB->get_record('course_sections', ['course'=>$courseid,'section'=>(int)$sectionnum]);` не найдена → `course_create_section($courseid, $sectionnum);`
           - не удалось → warning `populatesectionnotfound`, перейти дальше.
         - Обновить метаданные: `course_update_section($course, $section, (object)['name'=>$name,'summary'=>$summary,'summaryformat'=>FORMAT_HTML,'visible'=>(int)$visible]);`
         - **replace**: для каждого cmid секции (из `$modinfo->get_sections()[$section->section]`) → `course_delete_module((int)$cmid);` и `modulesdeleted++`; ошибка → warning `populatemoddeletefailed`.
         - **Создание модулей** (порядок как в `modules`), `modulescreated++` на успех. Базовый `$moduleinfo` — **по образцу create_quiz.php** (общие поля):
           `(object)[ 'modulename'=>$modname, 'module'=>(int)$DB->get_field('modules','id',['name'=>$modname]), 'name'=>$name, 'intro'=>$intro, 'introformat'=>FORMAT_HTML, 'section'=>(int)$section->section, 'visible'=>(int)$visible, 'visibleoncoursepage'=>1, 'groupmode'=>0, 'groupingid'=>0, 'completion'=>0, 'completionview'=>0, 'completionexpected'=>0, 'cmidnumber'=>'', 'availabilityconditionsjson'=>'' ];` затем `add_moduleinfo($moduleinfo, $course);`
           - `label`: `intro = content` (текст метки), `name` пустой → `trim(strip_tags($content))`.
           - `page`: добавить `'content'=>$content,'contentformat'=>FORMAT_HTML,'display'=>0,'printheading'=>1,'printintro'=>0`.
           - `book`: без контента в модуле; после `add_moduleinfo` → `$bookid=(int)$mod->instance;` `$pagenum=0;` foreach `chapters`: `$DB->insert_record('book_chapters', ['bookid'=>$bookid,'pagenum'=>++$pagenum,'subchapter'=>(int)$ch['subchapter'],'title'=>$ch['title'],'content'=>$ch['content'],'contentformat'=>FORMAT_HTML,'hidden'=>0,'timecreated'=>time(),'timemodified'=>time()]);` затем `$book = $DB->get_record('book', ['id'=>$bookid], '*', MUST_EXIST); $DB->update_record('book', ['id'=>$bookid,'revision'=>(int)$book->revision + 1,'timemodified'=>time()]);`
           - `quiz`: `create_quiz::execute($courseid, $name, $intro, (int)$section->section, $questionids, $maxgrade);` → `success===true` → `modulescreated++`, иначе warning `populatemodcreatefailed`.
           - неизвестный `modname` → warning `populateunsupportedmod`.
      4. Один раз в конце: `rebuild_course_cache($courseid, true);`
      5. Вернуть `['success'=>true,'courseid'=>$courseid,'sectionsprocessed'=>count($sections),'modulescreated'=>$modulescreated,'modulesdeleted'=>$modulesdeleted,'warnings'=>$warnings]`.
    - `failure()` → `['success'=>false,'courseid'=>0,'sectionsprocessed'=>0,'modulescreated'=>0,'modulesdeleted'=>0,'warnings'=>[...]]`.
    - Lang: `populateerror_courseinvalid`, `populateerror_db`, `populateerror_sectionnotfound`, `populateerror_modcreatefailed`, `populateerror_moddeletefailed`, `populateerror_unsupportedmod`, `populateerror_bookchapters`.
    - Коды (без `_`): `populatecourseinvalid`, `populatedb`, `populatesectionnotfound`, `populatemodcreatefailed`, `populatemoddeletefailed`, `populateunsupportedmod`, `populatebookchapters`.
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [ ] **Шаг 4:** Регистрация 3 WS + bump версии + интеграционные тесты.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/db/services.php`, `moodle-code/public/local/mcp/version.php`, `moodle-code/public/local/mcp/tests/external_test.php`
  - **Контракт:**
    - В `$functions` добавить:
      - `local_mcp_find_or_create_category` → `classname \local_mcp\external\find_or_create_category::class`, `methodname 'execute'`, `type 'write'`, `capabilities 'moodle/category:manage'`, `ajax false`.
      - `local_mcp_ensure_course` → `\local_mcp\external\ensure_course::class`, `capabilities 'moodle/course:create,moodle/course:update'`.
      - `local_mcp_populate_course` → `\local_mcp\external\populate_course::class`, `capabilities 'moodle/course:manageactivities,mod/page:addinstance,mod/book:addinstance,mod/label:addinstance,mod/quiz:addinstance'`.
    - В `$services['mcp']['functions']` дописать все три имени (после `local_mcp_get_module_content`).
    - `version.php`: `$plugin->version = 2026121006;` (комментарий: «register find_or_create_category / ensure_course / populate_course web services»).
    - В `external_test.php`: добавить `use local_mcp\external\{find_or_create_category, ensure_course, populate_course};` + `#[CoversClass(...)]` для трёх классов; тесты:
      1. `test_find_or_create_category_idempotent`: первый вызов `created=true`, повторный с тем же `name` → `created=false` и тот же `categoryid`; вызов с `parentname` создаёт дочернюю категорию.
      2. `test_ensure_course_create_then_update_preserves_visible`: создать с `visible=0` → `created=true, visible=0`; повторный вызов с новым `fullname` и `visible=1` → `created=false`, `visible` остаётся `0`.
      3. `test_populate_course_replace_and_append`: секция по имени + модули `label/page/book/quiz`; проверить `modulescreated`, `modulesdeleted>0` при повторном `replace`; проверить `book_chapters` (pagenum) и `quiz` (вопросы прикреплены через `create_quiz`).
      4. `test_populate_course_alphanumeric_warning_codes`: все `warningcode` отвечают `/^[a-zA-Z0-9]+$/`.
  - **Проверка:**
    - `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`
    - `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive`
    - `docker compose exec -T -w /var/www/moodle moodle php admin/cli/purge_caches.php`
    - `docker compose exec -T -w /var/www/moodle moodle php public/admin/tool/phpunit/cli/init.php`
    - `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

- [ ] **Шаг 5:** Зависимости + Pydantic-модели CourseSchema и конвертер Markdown→HTML.
  - **Слой:** Python
  - **Файлы:** `mcp-server/pyproject.toml`, `mcp-server/src/moodle_mcp/course_schema.py`
  - **Контракт:**
    - В `pyproject.toml` `dependencies` добавить: `"markdown>=3.7"`, `"nh3>=0.2.18"`.
    - Новый модуль `course_schema.py`:
      - `from pydantic import BaseModel, Field, model_validator` + `from typing import Annotated, Literal, Union` + `import markdown` + `import nh3`.
      - `ALLOWED_TAGS = {"p","br","strong","em","b","i","ul","ol","li","h1","h2","h3","h4","h5","h6","a","code","pre","blockquote","table","thead","tbody","tr","th","td","hr"}`; `ALLOWED_ATTRS = {"a": {"href","title"}}`.
      - `def markdown_to_html(md: str) -> str:` → `html = markdown.markdown(md, extensions=["extra", "sane_lists"]); return nh3.clean(html, tags=ALLOWED_TAGS, attributes=ALLOWED_ATTRS)`.
      - `class BookChapterSchema(BaseModel): title: str; content: str = ""; subchapter: int = Field(0, ge=0, le=1)`.
      - `class LabelModule(BaseModel): type: Literal["label"]; content: str = ""`.
      - `class PageModule(BaseModel): type: Literal["page"]; name: str; intro: str = ""; content: str = ""`.
      - `class BookModule(BaseModel): type: Literal["book"]; name: str; intro: str = ""; chapters: list[BookChapterSchema] = []`.
      - `class QuizModule(BaseModel): type: Literal["quiz"]; name: str; intro: str = ""; question_ids: list[int] = []; xmlcontent: str = ""; maxgrade: float = Field(10.0, gt=0)` + `@model_validator(mode="after")`: ровно один из `question_ids`/`xmlcontent` может быть задан (иначе `ValueError`).
      - `CourseModule = Annotated[Union[LabelModule, PageModule, BookModule, QuizModule], Field(discriminator="type")]`.
      - `class CourseSectionSchema(BaseModel): sectionnum: int = -1; name: str = ""; summary: str = ""; visible: int = Field(1, ge=0, le=1); modules: list[CourseModule] = []`.
      - `class CourseSchema(BaseModel): shortname: str; fullname: str; summary: str = ""; sections: list[CourseSectionSchema] = []`.
      - `def course_summary_html(schema: CourseSchema) -> str` (markdown_to_html поля summary); `def section_to_payload(section: CourseSectionSchema) -> dict` — сериализация для `populate_course` с конвертацией `summary/intro/content/главы` через `markdown_to_html`; quiz-модуль отдаёт `questionids`/`xmlcontent` как есть (xmlcontent импортируется на Шаге 7).
  - **Проверка:** `cd mcp-server && uv lock && uv run ruff check . && uv run pytest`

- [ ] **Шаг 6:** Клиентские методы MoodleClient (find/ensure/populate) с таймаутом 120 с.
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py`
  - **Контракт:**
    - Новые константы: `WS_FUNCTION_FIND_CATEGORY = "local_mcp_find_or_create_category"`, `WS_FUNCTION_ENSURE_COURSE = "local_mcp_ensure_course"`, `WS_FUNCTION_POPULATE_COURSE = "local_mcp_populate_course"`.
    - `MoodleClient.__init__(self, settings=None, transport=None, timeout: float = 60.0)` — `kwargs["timeout"] = timeout`; `build_client(settings=None, transport=None, timeout: float = 60.0)` пробрасывает `timeout`.
    - `_post_ws(self, wsfunction, payload, *, failure_detail, timeout: float | None = None)` — при `timeout is not None` передать `timeout=timeout` в `self._client.post(...)`.
    - TypedDict: `FindCategoryResult {success, categoryid, created, warnings}`, `EnsureCourseResult {success, courseid, created, visible, warnings}`, `PopulateCourseResult {success, courseid, sectionsprocessed, modulescreated, modulesdeleted, warnings}`.
    - Методы (все через `self._post_ws(...)`):
      - `find_or_create_category(self, name: str, parentname: str = "") -> FindCategoryResult`.
      - `ensure_course(self, shortname: str, fullname: str, categoryid: int, summary: str = "", visible: int = 0) -> EnsureCourseResult`.
      - `populate_course(self, courseid: int, sections: list[dict], mode: str = "replace") -> PopulateCourseResult` — сериализация вложенных списков индексным синтаксисом (`sections[{i}][modules][{j}][chapters][{k}][title]`, `sections[{i}][modules][{j}][questionids][{k}]`), вызов `self._post_ws(..., timeout=120.0)`.
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [ ] **Шаг 7:** MCP-инструмент `build_or_update_course` + тесты (конвертация, валидация, оркестрация).
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/server.py`, `mcp-server/tests/test_moodle_mcp.py`
  - **Контракт:**
    - В `server.py`: `from moodle_mcp.course_schema import CourseSchema, markdown_to_html, section_to_payload` + `from pydantic import ValidationError`.
    - `class BuildCourseResult(TypedDict): success: Literal[True]; courseid: int; categoryid: int; created: bool; sectionsprocessed: int; modulescreated: int; modulesdeleted: int; warnings: NotRequired[list[object]]`.
    - `_build_or_update_course_impl(settings, shortname, fullname, category_name, schema: CourseSchema, mode="replace", visible_on_create=0, *, moodle_transport=None) -> BuildCourseResult | ToolFailure`:
      1. Проверить непустые `shortname/fullname/category_name`; `mode in ("replace","append")`.
      2. `with build_client(settings, transport=moodle_transport, timeout=120.0) as client:` (клиент с таймаутом 120 с).
      3. `category = client.find_or_create_category(category_name)` → `categoryid`.
      4. `course = client.ensure_course(shortname, fullname, categoryid, markdown_to_html(schema.summary), visible_on_create)` → `courseid`.
      5. Для каждого quiz-модуля с `xmlcontent`: `client.import_quiz_xml(courseid, xmlcontent, categoryname=f"{fullname[:80]}/Quiz {i+1}")` → подставить `question_ids`; пусто и `question_ids` и `xmlcontent` → warning.
      6. `sections_payload = [section_to_payload(s) for s in schema.sections]`; `client.populate_course(courseid, sections_payload, mode)`.
      7. Вернуть сводку `{success, courseid, categoryid, created, sectionsprocessed, modulescreated, modulesdeleted, warnings}`.
    - `@mcp.tool()` `build_or_update_course(shortname, fullname, category_name, schema: dict, mode="replace", visible_on_create=0)` — `CourseSchema.model_validate(schema)` с перехватом `ValidationError` → `ToolFailure`.
    - Тесты в `test_moodle_mcp.py`:
      1. `markdown_to_html`: жирный/список → теги; `<script>` и `onclick` вырезаются (nh3).
      2. Валидация `CourseSchema`: валидная схема парсится; невалидные (пустой `shortname`, `subchapter=2`, `type="forum"`, quiz с `question_ids`+`xmlcontent` одновременно) → `ValidationError`.
      3. Оркестрация `_build_or_update_course_impl` с `httpx.MockTransport`, отвечающим по `wsfunction` на 4 вызова в порядке `local_mcp_find_or_create_category` → `local_mcp_ensure_course` → **`local_mcp_import_xml`** → `local_mcp_populate_course`; проверка полей формы (`sections[0][modules][0][chapters][0][title]`, `questionids[...]`) и итоговых счётчиков.
      4. Переименовать `test_server_registers_six_tools` → `test_server_registers_seven_tools`, в список добавить `build_or_update_course` (sorted: `build_or_update_course`, `create_quiz`, `generate_quiz_xml`, `get_course_materials`, `import_quiz_xml`, `list_course_materials`, `validate_quiz_xml`).
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`





