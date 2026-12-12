# Текущий план: Загрузка файлов и модули mod_resource (Issue #5)

**Issue:** #5

Задача (релиз v0.4.0): добавить WS `local_mcp_upload_draft_file` (загрузка файла в
draft-зону текущего пользователя) и поддержать тип модуля `resource` в
`local_mcp_populate_course` (создание/обновление `mod_resource`) с прокидкой в
MCP-сервер: `type = "resource"` + `file_path` в `CourseSchema` и отдельный
инструмент `upload_course_resource`.

Ограничения: файл до **15 МБ** (отклоняется с понятной ошибкой до отправки в Moodle);
warning-коды — alphanumeric (без `_`); в режиме `replace` файл ресурса обновляется
на месте без смены `cmid` (`resource_update_instance` инкрементирует `revision`);
всё через Moodle File API / `add_moduleinfo()` / `update_moduleinfo()` — без сырого SQL.

Декомпозиция на 8 атомарных шагов, каждый — строго один слой и 1–2 файла.
Незначительное превышение директивы «4–7 шагов»: соседние шаги нельзя слить без
нарушения правила «1–2 файла» (шаг 1 = класс + lang, шаг 2 = services + version).
Шаги 3, 6, 7 — `[CLOUD]`: правят файлы > 400 строк (`populate_course.php` 1015 /
`moodle_client.py` 704 / `server.py` 1118); по §7–§8 облачная модель правит крупный
файл напрямую, без `/split-file`. Остальные — `local`.

## PHP

- [x] **Шаг 1:** Новый WS-класс `upload_draft_file` + lang-строки.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/upload_draft_file.php` (новый, ~170 строк); `moodle-code/public/local/mcp/lang/en/local_mcp.php` (93 строки; +6 строк перед `privacy:metadata`)
  - **Точка правки:** новый файл целиком; lang — блок «Draft file upload web service error strings» перед `privacy:metadata` (конец файла).
  - **Строк изменяется:** ~176 (новый файл ≤250)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - `namespace local_mcp\external;` `class upload_draft_file extends external_api`.
    - `execute_parameters()`: `filename` (PARAM_FILE), `contentbase64` (PARAM_RAW), `draftitemid` (PARAM_INT, VALUE_DEFAULT, 0).
    - `execute_returns()`: `success` (PARAM_BOOL), `draftitemid` (PARAM_INT), `filename` (PARAM_TEXT), `filesize` (PARAM_INT), `warnings` (external_warnings).
    - `execute(string $filename, string $contentbase64, int $draftitemid = 0): array`:
      1) `validate_parameters`; `require_once($CFG->dirroot . '/lib/filelib.php')`; `self::validate_context(\context_system::instance())`; `require_capability('moodle/user:manageownfiles', \context_system::instance())`.
      2) `trim($filename) === ''` → `failure` с кодом `uploademptyname`.
      3) `$decoded = base64_decode($contentbase64, true)`; `=== false` → `failure` с кодом `uploadinvalidbase64`.
      4) `strlen($decoded) > 15 * 1024 * 1024` → `failure` с кодом `uploadfiletoolarge`.
      5) `$draftitemid <= 0` → `$draftitemid = file_get_unused_draft_itemid()`.
      6) `$fs = get_file_storage()`; `$contextid = \context_user::instance($USER->id)->id`; при перезаписи найти файл с тем же `filename` в `user`/`draft`/$draftitemid и `$file->delete()` (приватные файлы пользователя не трогаем — filearea `private`).
      7) `$fs->create_file_from_string(['contextid' => $contextid, 'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftitemid, 'filepath' => '/', 'filename' => $filename], $decoded)` в try/catch `\Throwable` → `failure` с кодом `uploaddraftsavefailed`.
      8) вернуть `{success: true, draftitemid, filename, filesize: strlen($decoded), warnings: []}`.
    - warning-коды (alphanumeric): `uploademptyname`, `uploadinvalidbase64`, `uploadfiletoolarge`, `uploaddraftsavefailed`; lang-ключи `uploaderror_emptyname`, `uploaderror_invalidbase64`, `uploaderror_filetoolarge`, `uploaderror_draftsavefailed`.
    - Приватный хелпер `private static function failure(string $warningcode, string $stringkey): array` возвращает `{success: false, draftitemid: 0, filename: '', filesize: 0, warnings: [external_warnings($warningcode, get_string($stringkey, 'local_mcp'))]}`.
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [x] **Шаг 2:** Регистрация WS `local_mcp_upload_draft_file` + bump версии.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/db/services.php` (142 строки); `moodle-code/public/local/mcp/version.php` (13 строк)
  - **Точка правки:** `services.php` — запись `'local_mcp_upload_draft_file'` в `$functions` после `local_mcp_delete_empty_sections` (~строка 121) и в `$services['mcp']['functions']` (~строка 135); `version.php:10-13`.
  - **Строк изменяется:** ~12
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `classname => \local_mcp\external\upload_draft_file::class`, `methodname => 'execute'`, `type => 'write'`, `capabilities => ''` (capability проверяется в `execute()`), `ajax => false`. `$plugin->version = 2026121106;`, `$plugin->release = '0.4.0';`, комментарий версии — «register local_mcp_upload_draft_file WS and mod_resource support».
  - **Зависимости:** шаг 1
  - **Проверка:** `php -l` + `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive` + `purge_caches.php` + `php public/admin/tool/phpunit/cli/init.php`

- [x] **Шаг 3:** Поддержка `type = "resource"` в `populate_course`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (1015 строк); `moodle-code/public/local/mcp/lang/en/local_mcp.php` (1 строка — текст `populateerror_unsupportedmod`)
  - **Точка правки:** (1) константа `SUPPORTED_MODS` (строка 50); (2) `execute_parameters()` (строки 53–98) — `$modulestructure` после `maxgrade`; (3) `build_module_info()` (строки 655–706) — `case 'resource'`; (4) `create_module()` (строки 555–624) — после `build_module_info()`, перед `add_moduleinfo()`; (5) `update_module()` (строки 767–870) — после блока `page`, перед `update_moduleinfo()`.
  - **Строк изменяется:** ~45 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:**
    1) `SUPPORTED_MODS` → `['label', 'page', 'book', 'quiz', 'resource']`.
    2) `execute_parameters()`: после `maxgrade` добавить `draftitemid` (PARAM_INT, VALUE_DEFAULT, 0, «Draft item id of an uploaded file (resource only)») и `display` (PARAM_INT, VALUE_DEFAULT, 0, «Display mode for resource: 0=auto, 1=embed, 2=frame, 3=new, 4=download, 5=open, 6=popup»).
    3) `build_module_info()` — `case 'resource':` задаёт form-дефолты, чтобы `resource_set_display_options()` не падал при `DISPLAY_POPUP`: `$moduleinfo->printintro = 0; $moduleinfo->popupwidth = 620; $moduleinfo->popupheight = 450;` (ветка `default` с warning `unsupportedmod` не должна перехватывать resource).
    4) `create_module()` — после `$moduleinfo = self::build_module_info(...)` и до `add_moduleinfo($moduleinfo, $course)`: если `$modtype === 'resource'`, то `$moduleinfo->files = (int) ($module['draftitemid'] ?? 0)`, `$moduleinfo->display = max(0, min(6, (int) ($module['display'] ?? 0)))`, `$moduleinfo->showexpanded = 1`. Capability `mod/resource:addinstance` уже проверяется общим `require_capability('mod/' . $modtype . ':addinstance', ...)`; ядро `resource_add_instance()` → `resource_set_mainfile()` перенесёт файл из draft в `mod_resource`/`content`.
    5) `update_module()` — после блока `if ($modtype === 'page') { ... }` и до `update_moduleinfo($data, $course)`: если `$modtype === 'resource'`, то `$data->files = (int) ($module['draftitemid'] ?? 0)`, `$data->display = max(0, min(6, (int) ($module['display'] ?? 0)))`, `$data->popupwidth = 620`, `$data->popupheight = 450`. При `draftitemid = 0` `resource_set_mainfile()` файл не трогает (существующий остаётся), `cmid` сохраняется, `revision` инкрементируется ядром.
    - Текст `populateerror_unsupportedmod` → `(supported: label, page, book, quiz, resource)`.
    - Никаких сырых SQL/`LIKE`/`||` — только `add_moduleinfo`/`update_moduleinfo` и file API.
  - **Зависимости:** шаг 2
  - **Проверка:** `php -l` + `python3 .clinerules/tools/list_methods.py moodle-code/public/local/mcp/classes/external/populate_course.php` до/после (список после = список до: новые/удалённые методы отсутствуют)

- [x] **Шаг 4:** PHPUnit-тесты (`upload_draft_file` + `resource` в `populate_course`).
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/external_test.php` (2109 строк; append-only)
  - **Точка правки:** импорт `upload_draft_file` (алфавитно после `populate_course`), `#[CoversClass(upload_draft_file::class)]` после `populate_course`, тест-методы в конец класса (перед финальной `}`).
  - **Строк изменяется:** ~150 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    (1) `test_upload_draft_file_success` — admin, валидный base64 → `success=true`, `draftitemid>0`, `filesize` корректен, файл реально существует в `user`/`draft` (`$fs->file_exists(...)`);
    (2) `test_upload_draft_file_invalid_base64` → `success=false`, warning `uploadinvalidbase64`;
    (3) `test_upload_draft_file_empty_name` → warning `uploademptyname`;
    (4) `test_upload_draft_file_too_large` — `base64_encode(str_repeat('A', 15 * 1024 * 1024 + 1))` → warning `uploadfiletoolarge`;
    (5) `test_upload_draft_file_overwrite` — два вызова с одним `draftitemid` и одинаковым `filename` → в draft ровно один файл, `filesize` обновлён;
    (6) `test_populate_course_resource_create` — `modname=resource` + `draftitemid` → `modulescreated=1`, в `mod_resource`/`content` лежит файл, `display` сохранён в `mdl_resource`;
    (7) `test_populate_course_resource_replace` — существующий resource с тем же `(modname, name)` в режиме `replace` → `action=updated`, `cmid` не изменился, `revision` инкрементирован, содержимое файла заменено;
    (8) `test_populate_course_resource_accessdenied` — пользователь без `moodle/course:manageactivities` → `\required_capability_exception`.
    Вызовы оборачивать `external_api::clean_returnvalue(...::execute_returns(), ...)`.
  - **Зависимости:** шаги 2, 3
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

## Python

- [x] **Шаг 5:** `ResourceModule` в `course_schema.py`.
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/course_schema.py` (197 строк)
  - **Точка правки:** новые модели после `BookModule` (строка 55); `CourseModule = Annotated[Union[...]]` (строки 88–91) — добавить `ResourceModule`; `section_to_payload()` (строка 128) — новая ветка `isinstance(module, ResourceModule)`.
  - **Строк изменяется:** ~25 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `class ResourceModule(BaseModel)` с `type: Literal["resource"] = "resource"`, `name: str = Field(min_length=1)`, `intro: str = ""`, `file_path: str`, `display: int = Field(default=0, ge=0, le=6)`. В `section_to_payload()` ветка отдаёт `{"modname": "resource", "name": module.name, "intro": markdown_to_html(module.intro) при необходимости, "content": "", "visible": section.visible, "draftitemid": 0, "display": module.display}` (draftitemid подставляется в `server.py`).
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 6:** Клиент `upload_draft_file()` + `draftitemid`/`display` в `populate_course`.
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py` (704 строки; несколько точечных инсерций)
  - **Точка правки:** константа `WS_FUNCTION_UPLOAD_DRAFT_FILE` (рядом с `WS_FUNCTION_POPULATE_COURSE`, строки 24–28); TypedDict `UploadDraftFileResult` (после `PopulateCourseResult`, строка 217); метод `upload_draft_file()` (после `populate_course`, строка 528); в `populate_course()` — цикл модулей.
  - **Строк изменяется:** ~55 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:** `WS_FUNCTION_UPLOAD_DRAFT_FILE = "local_mcp_upload_draft_file"`; `class UploadDraftFileResult(TypedDict): success: Literal[True]; draftitemid: int; filename: str; filesize: int; warnings: NotRequired[list[dict[str, Any]]]`. Метод `upload_draft_file(self, filename: str, content: bytes, draft_item_id: int = 0) -> UploadDraftFileResult`: при `len(content) > 15 * 1024 * 1024` — `MoodleApiError` без сетевого вызова; payload `{"filename": filename, "contentbase64": base64.b64encode(content).decode("ascii"), "draftitemid": draft_item_id}` через `_post_ws(...)` с `failure_detail="Загрузка файла в черновик не выполнена"`. В `populate_course()` в цикле модулей добавить `payload[f"{base_m}[draftitemid]"] = module.get("draftitemid", 0)` и `payload[f"{base_m}[display]"] = module.get("display", 0)`.
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 7:** Интеграция resource-загрузки + инструмент `upload_course_resource` в `server.py`.
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/server.py` (1118 строк; структурная вставка)
  - **Точка правки:** импорт `ResourceModule` из `course_schema` и `UploadDraftFileResult` из `moodle_client`; `_build_or_update_course_impl()` (строка 728) — после генерации `sections_payload`; новая `_upload_course_resource_impl()` после `_delete_empty_sections_impl()` (строка 689); MCP-инструмент `upload_course_resource` после `cleanup_empty_sections` (строка 1030); docstring `build_or_update_course` (строка 1044).
  - **Строк изменяется:** ~90 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:**
    1) В `_build_or_update_course_impl()` после `sections_payload = [...]` и подстановки `questionids` обойти `schema.sections` с индексом секции и индексом модуля: для каждого `ResourceModule` проверить `Path(module.file_path).is_file()` (иначе `_failure`), `st_size <= 15 * 1024 * 1024` (иначе `_failure`), прочитать `read_bytes()`, вызвать `client.upload_draft_file(Path(file_path).name, content)` и подставить `sections_payload[section_index]["modules"][module_index]["draftitemid"] = uploaded["draftitemid"]`.
    2) `_upload_course_resource_impl(settings, course_id, section, name, file_path, intro="", display=0, *, moodle_transport)` → `validate_config(settings)` → `with build_client(settings, transport=moodle_transport) as client:` → `resolved = _resolve_course_id(client, course_id)` → локальные проверки файла → `client.upload_draft_file(...)` → `client.populate_course(resolved, [{"sectionnum": int(section), "modules": [{...}]}], mode="append")`; `MoodleApiError` → `ToolFailure`.
    3) MCP-инструмент `upload_course_resource(course_id: int | str, section: int | str, name: str, file_path: str, intro: str = "", display: int = 0)` вызывает `_upload_course_resource_impl(Settings(), ...)`.
    4) Docstring `build_or_update_course` дополнить упоминанием `{"type": "resource", "name": ..., "file_path": ...}` и лимита 15 МБ.
  - **Зависимости:** шаги 5, 6
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 8:** Тесты Python.
  - **Слой:** Python
  - **Файлы:** `mcp-server/tests/test_moodle_mcp.py` (1609 строк; append-only)
  - **Точка правки:** импорты `ResourceModule`, `_upload_course_resource_impl`, `upload_course_resource`, `UploadDraftFileResult`; тесты — новыми секциями в конце файла; обновить тест реестра инструментов.
  - **Строк изменяется:** ~150 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    (1) `test_resource_module_in_schema` — `CourseSchema` принимает `{"type": "resource", "name": "F", "file_path": "/tmp/x.txt"}`; `section_to_payload` отдаёт `modname=resource`, `draftitemid=0`, `display`;
    (2) `test_upload_draft_file_client` — форма запроса `wsfunction=local_mcp_upload_draft_file` + `filename`/`contentbase64`/`draftitemid`, ответ парсится в `UploadDraftFileResult`;
    (3) `test_upload_draft_file_too_large` — `content` > 15 МБ → `MoodleApiError` без сетевого вызова;
    (4) `test_upload_course_resource_success` — MockTransport: временный файл → `upload_draft_file` → `populate_course` (mode=append) с подставленным `draftitemid`;
    (5) `test_upload_course_resource_missing_file` — несуществующий `file_path` → `ToolFailure`;
    (6) `test_build_or_update_course_resource_uploads_file` — схема с `ResourceModule` → `upload_draft_file` вызван до `populate_course`, `draftitemid` в payload;
    (7) обновить тест реестра инструментов (`test_server_registers_..._tools`) — инструментов стало на 1 больше (`upload_course_resource`).
  - **Зависимости:** шаги 5, 6, 7
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

## Issue #12/#13 — автосоздание секций и потеря quiz при replace (fix-bug, завершено)

- [x] **PHP:** `resolve_and_prepare_section()` — явный отсутствующий `sectionnum` создаётся через `course_create_sections_if_missing($course, range(1, N))`; `populate_course.php` (`process_module`, `update_quiz_module`).
- [x] **Python:** `_build_or_update_course_impl()` — проброс `warnings` из `populate_course` и `delete_empty_sections`.
- [x] **Тесты:** 3 PHPUnit (`creates_missing_explicit_section`, `quiz_update_failure_keeps_module`, `quiz_replace_rebuilds_slots`) + 2 pytest (проброс warnings populate/cleanup).
- Проверки: PHPUnit `OK (55 tests, 399 assertions)`; `ruff` OK; `pytest` `97 passed`.
- Закрыто: коммит `0625c8d` (ветка `main`, ещё не запушена); Issue #12 и #13 закрыты со статусом Done, закрывающие комментарии опубликованы.


## Issue #12 (reopened) — dml_write_exception при replace-обновлении quiz (fix-bug, завершено)
- [x] **PHP:** `create_quiz::strip_localised_grade_fields()` — перед `update_moduleinfo()` выкидывает `gradepass`/`gradepass_<itemname>`; `describe_db_error()` добавляет `dml_exception::$debuginfo` в лог и warning `populatequizupdatefailed`.
- [x] **PHP:** `import_xml::load_existing_question_names()` теперь возвращает `[normalisedname => questionid]`, а ветка dedup отдаёт id уже существующих вопросов в `questionids` (в обоих сценариях: полный дубль и частичный).
- [x] **Тесты:** `test_populate_course_quiz_update_after_duplicate_import_keeps_questions`, `test_create_quiz_strips_locale_formatted_grade_fields`; обновлён `test_import_and_create_quiz_end_to_end`.
- Проверки: PHPUnit `OK (58 tests, 424 assertions)`; `php -l` OK; живая проверка через MCP — повторный билд даёт `action: updated`, тест сохраняет 2 слота.

## Issue #15/#16 (выполнено вне плана Issue #5)

- [x] PHP `local_mcp_get_module_content`: сохраняются пробелы в `question.name` и заголовках глав (`clean_inline_text()` вместо `strip_tags()`); вопросы `truefalse` отдают варианты с `[✓]`/`[ ]`.
- [x] MCP `get_course_materials`: `cmid`, которых нет в курсе, не попадают в `materials`/`modules`; их предупреждения (`cmnotfound`) поднимаются в `warnings`, ответ остаётся `success=true` даже при полном промахе.
- [x] Тесты: `external_test.php::test_get_module_content_quiz_truefalse_and_name_spaces`; `test_moodle_mcp.py::test_get_course_materials_all_cmids_missing`, `test_get_course_materials_partially_missing_cmids`.

