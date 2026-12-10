# Текущий план: Чтение структуры и материалов курса (Course Schema) для генерации вопросов по конспектам

> Двухэтапное чтение: Шаг A — метаданные курса + дерево секций/модулей (`local_mcp_get_course_structure` / MCP `list_course_materials`), Шаг B — пакетное извлечение очищенного текста/Markdown (`local_mcp_get_module_content` / MCP `get_course_materials`).
> Поддерживаемые модули (MVP): `page`, `book`, `label`, `resource` (+ `course_sections.summary`). Форматы файлов `resource`: `.txt`, `.md`, `.html`, `.docx`, `.pdf`.
> Единая симметричная схема курса: `course -> sections[] -> modules[]`, пригодная в будущем для обратной операции создания курса.

- [x] **Шаг 1:** PHP-хелпер извлечения и очистки контента `content_helper`.
  - **Файлы:** `moodle-code/public/local/mcp/classes/content_helper.php`
  - **Контракт:**
    - `namespace local_mcp;` + `defined('MOODLE_INTERNAL') || die();` + `require_once($CFG->libdir . '/weblib.php');` (для `html_to_text()`).
    - `public const SUPPORTED_FILE_EXTS = ['txt', 'md', 'markdown', 'html', 'htm', 'docx', 'pdf'];`
    - `public const MAX_RESOURCE_FILE_BYTES = 15 * 1024 * 1024;` // 15 МБ — защита от чрезмерно больших вложений.
    - `public static function html_to_clean_text(string $html): string` — удаляет `<style>...</style>`, `<script>...</script>`, HTML-комментарии, base64 data-URI (`preg_replace`), затем `html_to_text($html, 0, false)` и `trim`.
    - `public static function extract_docx_text(string $filepath): ?string` — `new ZipArchive()`, `open($filepath)`, `getFromName('word/document.xml')`, `close()`; `new DOMDocument(); loadXML($docxml)`; по `getElementsByTagName('p')` собрать абзацы из вложенных `getElementsByTagName('t')` (join через `"\n\n"`); при любой ошибке вернуть `null`.
    - `public static function is_pdftotext_available(): bool` — статический кэш; `exec('command -v pdftotext 2>/dev/null', $out, $rc)` → `$rc === 0 && trim($out[0] ?? '') !== ''`.
    - `public static function extract_pdf_text(string $filepath): array` — возвращает `['text' => string, 'warning' => ?string]`; `$cmd = 'pdftotext -enc UTF-8 ' . escapeshellarg($filepath) . ' ' . escapeshellarg($filepath . '.txt') . ' 2>&1'; exec(...)`; при `$rc !== 0` вернуть `['text' => '', 'warning' => 'pdftotextfailed']`; иначе `file_get_contents($filepath . '.txt')` и удалить временный `.txt`.
    - `public static function is_supported_file(string $filename): bool` — `in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), self::SUPPORTED_FILE_EXTS, true)`.
    - `public static function extract_resource_text(\stored_file $file): array` — возвращает `['text' => string, 'format' => string, 'warning' => ?string]` (warning — код из алфавитно-цифровых, `null` при успехе). **Первым делом:** `if ($file->get_filesize() > self::MAX_RESOURCE_FILE_BYTES) { return ['text' => '', 'format' => 'text', 'warning' => 'filetoolarge']; }`. Далее dispatch по расширению: `txt|md|markdown` → `['text' => $file->get_content(), 'format' => 'text', 'warning' => null]`; `html|htm` → `['text' => self::html_to_clean_text($file->get_content()), 'format' => 'markdown', 'warning' => null]`; `docx` → `$tmp = $file->copy_content_to_temp(); $text = self::extract_docx_text($tmp); @unlink($tmp);` (`$text === null` → warning `docxparse`); `pdf` → если `!self::is_pdftotext_available()` → `['text' => '', 'format' => 'text', 'warning' => 'pdftotextmissing']`, иначе `$tmp = $file->copy_content_to_temp(); $res = self::extract_pdf_text($tmp); @unlink($tmp);` (обязательно после `extract_pdf_text`), при `$res['warning'] !== null` → пробросить, при пустом `trim($res['text'])` → warning `pdfempty`; default → warning `unsupportedfile`.
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [x] **Шаг 2:** WS `local_mcp_get_course_structure` (метаданные курса + дерево секций/модулей).
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/get_course_structure.php`, `moodle-code/public/local/mcp/lang/en/local_mcp.php`
  - **Контракт:**
    - `namespace local_mcp\external;` + `use core_external\{external_api, external_function_parameters, external_multiple_structure, external_single_structure, external_value, external_warnings};` + `use local_mcp\content_helper;`.
    - `execute_parameters()`: `courseid` (`external_value(PARAM_INT)`).
    - `execute_returns()`: `success` (PARAM_BOOL), `courseid` (PARAM_INT), `fullname`/`shortname`/`idnumber` (PARAM_TEXT), `sections` — `external_multiple_structure` из `external_single_structure` с полями: `sectionid` (PARAM_INT), `section` (PARAM_INT), `name` (PARAM_TEXT), `summary` (PARAM_RAW), `visible` (PARAM_BOOL), `available` (PARAM_BOOL), `modules` — `external_multiple_structure` из `external_single_structure`: `cmid` (PARAM_INT), `modname` (PARAM_ALPHAEXT), `name` (PARAM_TEXT), `visible` (PARAM_BOOL), `uservisible` (PARAM_BOOL), `supported` (PARAM_BOOL), `char_count_estimate` (PARAM_INT); `warnings` (`external_warnings`).
    - `public static function execute(int $courseid): array`:
      1. `validate_parameters(...)`; `get_course($courseid)` в try/catch (как в `import_xml`, коды `structureerror_courseinvalid` / `structureerror_db`).
      2. `$context = \context_course::instance($courseid); self::validate_context($context); require_capability('moodle/course:view', $context);`
      3. `$modinfo = get_fast_modinfo($course); $sections = $modinfo->get_section_info_all();`
      4. Для каждой секции (сортировка числовая по `$section->section`): `sectionid = (int)$section->id`, `section = (int)$section->section`, `name` (пусто → `get_section_name($course, $section)`), `summary = content_helper::html_to_clean_text((string)$section->summary)`, `visible = (bool)$section->visible`, `available = (bool)$section->available`.
      5. Для каждого `cmid` из `$modinfo->get_sections()[$section->section]`: `$cm = $modinfo->get_cm($cmid)`; пропустить если `!$cm->uservisible`; gate по capability: `$cap = 'mod/' . $cm->modname . ':view'; if (get_capability_info($cap) && !has_capability($cap, $cm->context)) { continue; }`.
      6. `supported` и `char_count_estimate` (без тяжёлого тела): `page` → `$DB->get_record('page', ['id'=>$cm->instance])`, `mb_strlen(strip_tags($content))`; `book` → `$DB->get_records('book_chapters', ['bookid'=>$cm->instance])`, сумма `mb_strlen(strip_tags($ch->content))`; `label` → `$DB->get_record('label', ['id'=>$cm->instance])`, `mb_strlen(strip_tags($intro))`; `resource` → главный файл (`get_file_storage()->get_area_files($cm->context->id, 'mod_resource', 'content', 0, 'sortorder, filepath, filename', false)`), `supported = content_helper::is_supported_file($filename)`, `char_count_estimate = (int)$file->get_filesize()`; прочие → `supported=false`, estimate `0`.
    - `protected static function failure(string $code, string $item, string $message): array` — `['success'=>false, 'courseid'=>0, 'fullname'=>'', 'shortname'=>'', 'idnumber'=>'', 'sections'=>[], 'warnings'=>[['warningcode'=>$code,'item'=>$item,'message'=>$message]]]`.
    - Lang-строки: `structureerror_courseinvalid`, `structureerror_db`, `structureerroraccessdenied` (код предупреждения строго без `_`: `structureerrorcourseinvalid`, `structureerrordb`, `structureerroraccessdenied`).
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [x] **Шаг 3:** WS `local_mcp_get_module_content` (пакетное извлечение очищенного контента по `cmids`).
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/get_module_content.php`, `moodle-code/public/local/mcp/lang/en/local_mcp.php`
  - **Контракт:**
    - `namespace local_mcp\external;` + те же `use core_external\...` + `use local_mcp\content_helper;`.
    - `execute_parameters()`: `courseid` (PARAM_INT), `cmids` — `external_multiple_structure(new external_value(PARAM_INT), 'IDs of course modules to read', VALUE_DEFAULT, [])`.
    - `execute_returns()`: `success` (PARAM_BOOL), `courseid` (PARAM_INT), `modules` — `external_multiple_structure` из `external_single_structure`: `cmid` (PARAM_INT), `modname` (PARAM_ALPHAEXT), `name` (PARAM_TEXT), `content` (PARAM_RAW), `format` (PARAM_ALPHA: `text|markdown|html`), `truncated` (PARAM_BOOL, всегда false на PHP — обрезка в Python), `warnings` (`external_warnings` — помодульно); `warnings` (`external_warnings` — верхнеуровневые).
    - `public static function execute(int $courseid, array $cmids = []): array`:
      1. `validate_parameters`; дедупликация `cmids` (`array_values` по уникальным `int > 0`).
      2. `get_course` в try/catch (`contenterror_courseinvalid` / `contenterror_db`); `validate_context` + `require_capability('moodle/course:view', $context)`.
      3. `$modinfo = get_fast_modinfo($course);` foreach `cmid`: `$cm = $modinfo->get_cm($cmid)` → `null` → module с `content=''` + warning `cmnotfound`; `!$cm->uservisible` → warning `cmhidden`; capability gate как в шаге 2.
      4. Dispatch по `$cm->modname`:
         - `page`: `$DB->get_record('page', ['id'=>$cm->instance])` → `content = content_helper::html_to_clean_text($page->content)`, `format='markdown'`.
         - `book`: `$DB->get_records('book_chapters', ['bookid'=>$cm->instance], 'pagenum ASC')`; собрать Markdown: заголовок главы `## {title}` (subchapter → `###`), затем очищенный текст; `format='markdown'`.
         - `label`: `$DB->get_record('label', ['id'=>$cm->instance])` → `content = html_to_clean_text($label->intro)`, `format='markdown'`.
         - `resource`: главный файл (как в шаге 2) → `$extracted = content_helper::extract_resource_text($file)` → `['text','format','warning']`; при `warning !== null` добавить помодульный warning `['warningcode' => $warning, 'item' => 'cmid ' . $cmid, 'message' => <человекочитаемый текст по коду>]`; маппинг сообщений: `filetoolarge` → 'Файл превышает лимит 15 МБ', `unsupportedfile` → 'Неподдерживаемый тип файла', `docxparse` → 'Не удалось разобрать .docx', `pdftotextmissing` → 'pdftotext не установлен на сервере', `pdftotextfailed` → 'Ошибка извлечения текста из PDF', `pdfempty` → 'PDF не содержит извлекаемого текста (возможно, скан)'.
         - default: warning `unsupportedmod`, `content=''`.
      5. `success=true` всегда при доступном курсе (батч устойчив к ошибкам отдельных модулей); `courseid` в ответе.
    - `failure()`: `['success'=>false, 'courseid'=>0, 'modules'=>[], 'warnings'=>[...]]`.
    - Lang-строки: `contenterror_courseinvalid`, `contenterror_db`.
    - Допустимые помодульные warning-коды (PARAM_ALPHANUM, без `_`): `cmnotfound`, `cmhidden`, `unsupportedmod`, `unsupportedfile`, `filetoolarge`, `docxparse`, `pdftotextmissing`, `pdftotextfailed`, `pdfempty`.
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [x] **Шаг 4:** Регистрация двух WS + bump версии.
  - **Файлы:** `moodle-code/public/local/mcp/db/services.php`, `moodle-code/public/local/mcp/version.php`
  - **Контракт:**
    - В `$functions` добавить `'local_mcp_get_course_structure' => ['classname' => \local_mcp\external\get_course_structure::class, 'methodname' => 'execute', 'classpath' => '', 'description' => 'Read course metadata and section/module structure (without content bodies).', 'type' => 'read', 'capabilities' => 'moodle/course:view', 'ajax' => false]`.
    - `'local_mcp_get_module_content' => ['classname' => \local_mcp\external\get_module_content::class, 'methodname' => 'execute', 'classpath' => '', 'description' => 'Read cleaned text/Markdown content of given course modules (page, book, label, resource).', 'type' => 'read', 'capabilities' => 'moodle/course:view', 'ajax' => false]`.
    - В `$services['mcp']['functions']` добавить обе.
    - `version.php`: `$plugin->version = 2026121005;`.
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive` затем `... php admin/cli/purge_caches.php` затем `... php public/admin/tool/phpunit/cli/init.php`.

- [x] **Шаг 5:** Установка `poppler-utils` (`pdftotext`) в образ Moodle.
  - **Файлы:** `moodle-code/Dockerfile` (новый), `docker-compose.yml`
  - **Контракт:**
    - `Dockerfile`: ровно 3 строки — `FROM moodlehq/moodle-php-apache:8.3`, `RUN apt-get update && apt-get install -y --no-install-recommends poppler-utils && rm -rf /var/lib/apt/lists/*`. Без `USER`-директив и wrapper'ов: базовый entrypoint образа сам работает от root, настраивает PHP и понижает права до www-data перед стартом Apache.
    - `docker-compose.yml`: в сервисе `moodle` заменить `image: moodlehq/moodle-php-apache:8.3` на `build: { context: ./moodle-code, dockerfile: Dockerfile }` (volumes/ports/command/environment оставить без изменений).
  - **Проверка:** `docker compose build moodle` затем `docker compose up -d moodle` затем `docker compose exec -T -w /var/www/moodle moodle which pdftotext` → `/usr/bin/pdftotext`.

- [x] **Шаг 6:** Интеграционные PHPUnit-тесты для обоих WS.
  - **Файлы:** `moodle-code/public/local/mcp/tests/external_test.php`
  - **Контракт:**
    - Добавить `use local_mcp\external\get_course_structure; use local_mcp\external\get_module_content;` и `#[CoversClass(...)]` для обоих (класс `content_helper` в том же `namespace local_mcp`, вызывается без `use`).
    - Хелпер создания файла-ресурса: `$fs = get_file_storage(); $itemid = file_get_unused_draft_itemid(); $fs->create_file_from_string(['contextid'=>\context_user::instance($USER->id)->id,'component'=>'user','filearea'=>'draft','itemid'=>$itemid,'filepath'=>'/','filename'=>'notes.txt'], 'hello world'); $res = $this->getDataGenerator()->create_module('resource', ['course'=>$course->id, 'files'=>$itemid]);`
    - `test_get_course_structure_basic()`: курс + `create_module('page', ['content'=>'<p>P</p>', 'contentformat'=>FORMAT_HTML])` + `create_module('label', ['intro'=>'L'])`; `execute((int)$course->id)` → `clean_returnvalue`; assert `success`, `fullname`, секции непустые, найден page-модуль `supported=true` и `char_count_estimate>0`.
    - `test_get_course_structure_hides_unavailable()`: студент (`create_and_enrol($course,'student')`), модуль `visible=0` и `visible=1`; assert скрытый модуль отсутствует, видимый присутствует.
    - `test_get_module_content_page_book_label()`: page (`<p>Page text</p>`), book + `$DB->insert_record('book_chapters', ['bookid'=>$book->id,'pagenum'=>1,'subchapter'=>0,'title'=>'Ch1','content'=>'<p>Body</p>','contentformat'=>FORMAT_HTML,'hidden'=>0,'timecreated'=>time(),'timemodified'=>time()])`, label; `execute($courseid, [$cmids])` → assert `content` содержит `Page text`, `Ch1`, `Body`, `L`; `format` markdown.
    - `test_get_module_content_resource_txt()`: `.txt`-ресурс → `content === 'hello world'`.
    - `test_get_module_content_resource_docx()`: собрать minimal `.docx` через `ZipArchive` (tmp-файл, внутри `word/document.xml` с `<w:p><w:t>DocxText</w:t></w:p>`), `create_file_from_pathname(...)`, ресурс; assert `content` содержит `DocxText`.
    - `test_get_module_content_resource_pdf()`: PDF-ресурс-заглушка (`create_file_from_string(..., '%PDF-1.4')`); `execute`; извлечь `warnings` модуля; контент строго пустой, warning ровно один; **ветвление:** если `content_helper::is_pdftotext_available()` → ожидать один из `pdftotextfailed` / `pdfempty` (заглушка не является валидным PDF, поэтому падение извлечения — норма; `pdfempty` остаётся валидным исходом для PDF без текстового слоя), иначе → строго `pdftotextmissing`. Так тест зелёный и до, и после сборки образа с poppler-utils (шаг 5).
    - `test_get_module_content_unknown_cmid()`: `execute($courseid, [999999])` → `success=true`, модуль с warning `cmnotfound`.
    - `test_new_warning_codes_alphanumeric()`: собрать все `warningcode` из обоих WS и проверить `/^[a-zA-Z0-9]+$/`.
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

- [x] **Шаг 7:** Методы `get_course_structure` и `get_module_content` в `MoodleClient` + типы.
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py`
  - **Контракт:**
    - `WS_FUNCTION_GET_STRUCTURE = "local_mcp_get_course_structure"`; `WS_FUNCTION_GET_CONTENT = "local_mcp_get_module_content"`.
    - TypedDict'ы: `ModuleMeta` (`cmid:int, modname:str, name:str, visible:bool, uservisible:bool, supported:bool, char_count_estimate:int`); `Section` (`sectionid:int, section:int, name:str, summary:str, visible:bool, available:bool, modules:list[ModuleMeta]`); `CourseStructureResult` (`success:Literal[True], courseid:int, fullname:str, shortname:str, idnumber:str, sections:list[Section], warnings:NotRequired[list[object]]`); `ModuleContent` (`cmid:int, modname:str, name:str, content:str, format:str, truncated:bool, warnings:NotRequired[list[object]]`); `ModuleContentResult` (`success:Literal[True], courseid:int, modules:list[ModuleContent], warnings:NotRequired[list[object]]`).
    - `def get_course_structure(self, courseid: int) -> CourseStructureResult:` → `payload = {"courseid": courseid}` → `self._post_ws(WS_FUNCTION_GET_STRUCTURE, payload, failure_detail="Чтение структуры курса не выполнено")`.
    - `def get_module_content(self, courseid: int, cmids: list[int]) -> ModuleContentResult:` → `payload = {"courseid": courseid}` + `for idx, cmid in enumerate(cmids): payload[f"cmids[{idx}]"] = cmid` → `self._post_ws(WS_FUNCTION_GET_CONTENT, payload, failure_detail="Чтение материалов курса не выполнено")`.
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest` (существующие тесты зелёные).

- [x] **Шаг 8:** MCP-инструменты `list_course_materials` и `get_course_materials` + обрезка `max_chars`.
  - **Файлы:** `mcp-server/src/moodle_mcp/server.py`
  - **Контракт:**
    - Импорты из `moodle_client`: `CourseStructureResult`, `ModuleContent` (для аннотаций результатов инструментов; `ModuleContentResult` не нужен — клиент возвращает dict, и ругался бы ruff F401).
    - `DEFAULT_MAX_CHARS = 60000`; `TRUNCATION_MARKER = "\n\n[TRUNCATED: показано {shown} из {total} символов. Оставшиеся cm_ids: {cmids} — запросите их отдельным батчем через get_course_materials(courseid, cmids=[...]).]"`.
    - `class CourseMaterialsResult(TypedDict): success:Literal[True]; courseid:int; materials:str; total_chars:int; returned_chars:int; truncated:bool; omitted_cmids:list[int]; modules:list[ModuleContent]; warnings:NotRequired[list[object]]`.
    - `def _build_materials_text(modules: list[ModuleContent], max_chars: int) -> tuple[str, bool, list[int]]:` — итеративно конкатенирует блоки `"\n\n## [{modname}] {name} (cmid={cmid})\n" + content.strip()`; при превышении `max_chars` останавливается, помечает текущий и все последующие в `omitted_cmids`, возвращает `(text_with_marker, True, omitted_cmids)`; иначе `(text, False, [])`. `total_chars` = сумма длин всех блоков.
    - `def _list_course_materials_impl(settings, courseid, *, moodle_transport=None) -> CourseStructureResult | ToolFailure:` — `int(courseid)` (ошибка → `_failure`), `validate_config()`, `with build_client(...) as client: data = client.get_course_structure(courseid)`; маппинг `MoodleApiError` → `ToolFailure`; `data["success"] = True`.
    - `def _get_course_materials_impl(settings, courseid, cmids, max_chars=DEFAULT_MAX_CHARS, *, moodle_transport=None) -> CourseMaterialsResult | ToolFailure:` — `int(courseid)`; нормализация `cmids` до `list[int]` (не-int → `_failure`); `int(max_chars)` с проверкой `> 0`; `validate_config()`; `client.get_module_content(courseid, cmids)`; `_build_materials_text(data["modules"], max_chars)`; вернуть словарь `{success:True, courseid, materials, total_chars, returned_chars, truncated, omitted_cmids, modules: data["modules"], warnings: data.get("warnings", [])}`.
    - `@mcp.tool() def list_course_materials(courseid: int) -> CourseStructureResult | ToolFailure:` → `_list_course_materials_impl(Settings(), courseid)`.
    - `@mcp.tool() def get_course_materials(courseid: int, cmids: list[int], max_chars: int = 60000) -> CourseMaterialsResult | ToolFailure:` → `_get_course_materials_impl(Settings(), courseid, cmids, max_chars)`.
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run python -c 'import asyncio; from moodle_mcp.server import mcp; print(sorted(t.name for t in asyncio.run(mcp.list_tools())))'` → 6 инструментов.

- [x] **Шаг 9:** pytest-тесты для двух новых инструментов + обрезки.
  - **Файлы:** `mcp-server/tests/test_moodle_mcp.py`
  - **Контракт (MockTransport, без сети):**
    - `test_list_course_materials_success`: handler проверяет `wsfunction == "local_mcp_get_course_structure"`, `courseid == "2"`; возвращает `{"success": True, "courseid": 2, "fullname": "Курс", "shortname": "K", "idnumber": "", "sections": [{"sectionid":1,"section":1,"name":"S1","summary":"","visible":True,"available":True,"modules":[{"cmid":10,"modname":"page","name":"P","visible":True,"uservisible":True,"supported":True,"char_count_estimate":12}]}]}`; assert `success` и `sections[0]["modules"][0]["cmid"] == 10`.
    - `test_list_course_materials_invalid_courseid`: не-int → `ToolFailure`.
    - `test_get_course_materials_success`: handler проверяет `wsfunction == "local_mcp_get_module_content"`, `courseid`, `cmids[0]`, `cmids[1]`; возвращает 2 модуля; assert `materials` содержит `## ` и `cmid=`, `truncated is False`, `omitted_cmids == []`.
    - `test_get_course_materials_truncation`: 2 модуля с длинным контентом, `max_chars=50` → assert `truncated is True`, `omitted_cmids` непуст, `[TRUNCATED` в `materials`, `total_chars > returned_chars`.
    - `test_get_course_materials_non_int_cmid` и `test_get_course_materials_invalid_max_chars` (<=0): `ToolFailure` без сети.
    - `test_server_registers_four_tools` → переименовать в `test_server_registers_six_tools`, ожидаемый список `["create_quiz","generate_quiz_xml","get_course_materials","import_quiz_xml","list_course_materials","validate_quiz_xml"]`.
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [ ] **Шаг 10:** Актуализация документации и `.clinerules`.
  - **Файлы:** `README.md`, `docs/ARCHITECTURE.md`, `AGENTS.md`, `mcp-server/AGENTS.md`, `.clinerules/moodle-api-notes.md`
  - **Контракт (что отразить):**
    - Новые WS `local_mcp_get_course_structure` / `local_mcp_get_module_content` (тип `read`, `capabilities => moodle/course:view`) и MCP-инструменты `list_course_materials` / `get_course_materials`.
    - Каноническая схема курса `course -> sections[] -> modules[]` (поля `sectionid/section/name/summary/visible/available` и `cmid/modname/name/visible/uservisible/supported/char_count_estimate`), её симметричность для будущего создания курсов.
    - Двухэтапное чтение (A — структура, B — батч-контент) и поддерживаемые модули/форматы (`page`, `book`, `label`, `resource`: `.txt/.md/.html/.docx/.pdf`), лимит файла 15 МБ.
    - Требование `poppler-utils` (`pdftotext`) и установка через `Dockerfile` (шаг 5).
    - Бюджет контекста `65536 токенов` → `max_chars = 60000` и маркер `[TRUNCATED: ...]`.
    - Кросс-БД правила: только DML API, `get_fast_modinfo()`, сортировка в PHP по числовым ключам, `html_to_text()` вместо ручной очистки, `ZipArchive`+`DOMDocument` для `.docx`, `stored_file::copy_content_to_temp()` для файлов; прогон `upgrade.php` + `phpunit init` при изменении `version.php`/`db/services.php`.
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`; визуальная сверка markdown (линтера markdown в проекте нет).

## Ключевые trade-offs
- Секция 0 («Общее») теперь **включается** в `get_course_structure`: модули часто создаются там, и раньше они терялись из дерева (`section=0` присутствует в контракте `execute_returns()`).
- Доступ к чтению даёт либо capability `moodle/course:view`, либо **зачисление** (`is_enrolled()`): `moodle/course:view` = «View courses without participation», поэтому у студентов её нет, и прежняя проверка только через `require_capability()` давала им `structureerroraccessdenied`.
- Обрезка контента выполняется только в Python (`max_chars=60000`): PHP отдаёт полный очищенный текст выбранных `cmids`, а LLM сам выбирает модули по `char_count_estimate` из шага A.
- `char_count_estimate` для `resource` = `filesize` (без разбора `.docx/.pdf` на этапе структуры — дёшево).
- Проверка видимости: `$cm->uservisible` + точечный `has_capability('mod/<modname>:view')` только если capability зарегистрирована (`get_capability_info()`), т.к. у `label` её нет.
- `.docx` парсится без composer-зависимостей (`ZipArchive` + `DOMDocument`); `.pdf` — через системный `pdftotext` с `escapeshellarg` и корректным предупреждением при отсутствии бинарника/сканах; файлы крупнее 15 МБ не извлекаются (warning `filetoolarge`).

## Риски
- Имя метода `stored_file::copy_content_to_temp()` — сверить с `lib/filestorage/stored_file.php` (если в 5.1.10 иначе — использовать актуальный API, контракт пометить).
- `create_module('resource', ['files' => $draftitemid])` — стандартный паттерн генератора `mod_resource`, но при расхождении использовать прямой `create_file_from_string` в контексте модуля.
- Сборка образа на шаге 5 требует сетевого доступа для `apt-get`; PDF happy-path в PHPUnit намеренно ветвится по `is_pdftotext_available()` и зелёный в обоих случаях.
