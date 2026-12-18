# Текущий план: Релиз v0.10.0 — точечный update_module (page/book/url/resource/label) + UI/l10n (#54, #55)

> Релиз добавляет WS `local_mcp_update_module` (обновление одного модуля по `cmid`)
> и закрывает UI/l10n задачи #54 (локализация) и #55 (вёрстка нижней формы `setup.php`).
> Ядро обновления инстансов НЕ дублируется: переиспользуется `module_processor::update_module()`
> (classes/external/populate/module_processor.php:268-401), извлечённый при рефакторинге v0.7.0.
> Целевой критерий: PHPUnit `local_mcp_testsuite` (PG17 + MySQL 8.4) + `ruff` + `pytest` зелёные,
> `phpcs --standard=moodle` 0/0 для новых файлов.

- [x] **Шаг 1:** Хелпер `module_updater::update()` — точечное обновление по `cmid` (PHP)
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/local/module_updater.php` (новый, ~140 строк)
  - **Точка правки:** новый `\local_mcp\local\module_updater::update()` — якорь; переиспользует `module_processor::update_module()` (module_processor.php:268)
  - **Строк изменяется:** ~140 (новый файл ≤ 150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - namespace `local_mcp\local`; `require_once($CFG->dirroot . '/course/modlib.php');` (как в module_processor.php:23).
    - `public static function update(int $cmid, array $params, array &$warnings): array|false`:
      1. `$cm = get_coursemodule_from_id('', $cmid, 0, false, MUST_EXIST);` (`$cm->modname`, `$cm->course`, `$cm->instance`, `$cm->section`).
      2. `$course = get_course((int) $cm->course);`
      3. `$context = \context_module::instance($cmid); require_capability('moodle/course:manageactivities', $context);`
      4. `$section = $DB->get_record('course_sections', ['id' => (int) $cm->section], '*', MUST_EXIST);`
      5. `$modtype = mb_strtolower(trim((string) $cm->modname));` — допустимые: `page|book|url|resource|label`; иначе warning `updatemodunsupported` + `get_string('updatemoderror_unsupported','local_mcp')`, return `false`.
      6. Собрать `$module = ['modname'=>$modtype,'name'=>$name,'intro'=>$intro,'content'=>$content,'chapters'=>(array)$chapters,'externalurl'=>$externalurl,'draftitemid'=>(int)$draftitemid,'display'=>(int)$display,'visible'=>(int)$visible];` (ключи всегда присутствуют — дефолты из WS).
      7. `$result = \local_mcp\external\populate\module_processor::update_module($course, $section, $cm, $module, $warnings, false);` (allow_shrink=false — quiz этим WS не поддерживается).
      8. `apply_idnumber`-логика: при непустом `idnumber` — `\core_text::strlen($idnumber) > 100` → warning `updatemodidnumbertoolong`, иначе `set_coursemodule_idnumber($cmid, $idnumber);`.
      9. `rebuild_course_cache((int) $cm->course, true);` и `return $result;` (`['action' => 'updated', 'cmid' => int]`).
    - **Сверенные сигнатуры ядра (RAG на этапе планирования):**
      - `set_coursemodule_visible($cmid, $visible, $visibleoncoursepage = 1, bool $rebuildcache = true): bool` — `course/lib.php:697` (видимость; когда инстанс не перезаписывается).
      - `set_coursemodule_idnumber($id, $idnumber)` — `course/lib.php:653` (возвращает bool; сама делает `purge_course_module_cache` + `rebuild_course_cache($course, false, true)`).
    - warning-коды строго `PARAM_ALPHANUM` (без `_`): `updatemodunsupported`, `updatemodidnumbertoolong`.
  - **Ядро к проверке (`search_moodle_core`):** `set_coursemodule_visible` (course/lib.php), `set_coursemodule_idnumber` (course/lib.php) — сверены на этапе планирования, сигнатуры вписаны в Контракт (RAG-вызовов при выполнении: 0).
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/local/module_updater.php` → `phpcbf --standard=moodle` → `phpcs --standard=moodle public/local/mcp/classes/local/module_updater.php` (0/0)

- [x] **Шаг 2:** WS-эндпоинт `local_mcp_update_module` + регистрация (PHP)
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/update_module.php` (новый, ~100 строк), `moodle-code/public/local/mcp/db/services.php` (156 строк)
  - **Точка правки:** новый `\local_mcp\external\update_module::execute()` — якорь; `db/services.php:$functions` (27) + `$services['mcp']['functions']` (137)
  - **Строк изменяется:** ~110 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - `update_module extends \core_external\external_api`; `execute_parameters()`: `cmid`→`external_value(PARAM_INT,...)` (REQUIRED); `name` (PARAM_TEXT, ''), `intro` (PARAM_RAW, ''), `content` (PARAM_RAW, ''), `chapters`→`external_multiple_structure(external_single_structure(['title'=>PARAM_TEXT,'content'=>PARAM_RAW def '','subchapter'=>PARAM_INT def 0]), ..., VALUE_DEFAULT, [])`, `externalurl` (PARAM_URL, ''), `draftitemid` (PARAM_INT, 0), `display` (PARAM_INT, 0), `idnumber` (PARAM_RAW_TRIMMED, ''), `visible` (PARAM_INT, 1).
    - `execute(...)`: `validate_parameters(...)` → `validate_context(\context_system::instance())` → `$warnings=[];` → `\local_mcp\local\module_updater::update($cmid, $params, $warnings)`; при `false`/`\moodle_exception` (несуществующий cmid) — контролируемый `['success'=>false,'cmid'=>0,'action'=>'','warnings'=>[['warningcode'=>'updatemodnotfound',...]]]`; `required_capability_exception` пробрасывается.
    - `execute_returns()`: `{success (PARAM_BOOL), cmid (PARAM_INT), action (PARAM_ALPHA), warnings (external_warnings)}`; ответ чистить `external_api::clean_returnvalue(...)`.
    - `db/services.php`: `local_mcp_update_module` в `$functions` (classname `\local_mcp\external\update_module::class`, methodname `execute`, type `write`, `capabilities => ''`) и в `$services['mcp']['functions']`.
    - ⚠️ `cli/setup_service_user.php` и `settings.php` НЕ меняются (список функций сервиса — только в `db/services.php`).
  - **Ядро к проверке (`search_moodle_core`):** нет (шаблон external_api — по `local_mcp\external\*`; делегирует в `module_updater`).
  - **Зависимости:** шаг 1
  - **Проверка:** `php -l` по обоим файлам → `phpcbf`/`phpcs --standard=moodle` (update_module.php 0/0) + `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive` → `purge_caches.php` → `php public/admin/tool/phpunit/cli/init.php`

- [x] **Шаг 3:** PHPUnit-тесты `update_module` (PHP)
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/update_module_test.php` (новый, ~250 строк)
  - **Точка правки:** новый `update_module_test extends advanced_testcase` (тестовые файлы не подпадают под `/split-file`)
  - **Строк изменяется:** ~250 (новый файл)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** покрыть `\local_mcp\external\update_module::execute()`: (a) обновление каждого из 5 типов — `page` (name/intro/content), `book` (`sync_book_chapters`), `url` (externalurl), `resource` (draftitemid через `upload_draft_file::execute` + `display`), `label` (content→intro); (b) соседние модули той же/других секций не тронуты (`cmid`/`instance`/`section`/`sequence` до/после); (c) простановка `idnumber` на модуле с пустым idnumber (`$DB->get_field('course_modules','idnumber',['id'=>$cmid])`); (d) `required_capability_exception` без `moodle/course:manageactivities` (через `try/catch` + `fail()` + `assertDebuggingCalled()` — паттерн quiz_test.php); (e) несуществующий `cmid` → `success=false`, `updatemodnotfound`. Фикстуры курса/секций — по образцу `populate_course_test.php`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 1–2
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [x] **Шаг 4:** Python-клиент + схема + тул `update_module` (Python)
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py` (~870 строк), `mcp-server/src/moodle_mcp/course_tools.py` (541 строка), `mcp-server/src/moodle_mcp/server.py` (1001 строка)
  - **Точка правки:** `MoodleClient.update_module()` — moodle_client.py (рядом с `populate_course()` :604); `_update_module_impl()` + `UpdateModuleSchema` — course_tools.py (рядом с `_upload_course_resource_impl()` :237); `@mcp.tool() update_module` — server.py (рядом с `upload_course_resource` :694)
  - **Строк изменяется:** ~170 (≤150 на файл; суммарно >2 файла)
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:**
    - `moodle_client.py`: `class UpdateModuleResult(TypedDict)` (`success: bool`, `cmid: int`, `action: str`, `warnings: NotRequired[list[object]]`); `WS_FUNCTION_UPDATE_MODULE = "local_mcp_update_module"`; `update_module(self, cmid: int, payload: dict[str, object]) -> UpdateModuleResult` через `self._post_ws(..., failure_detail="Обновление модуля не выполнено")` (bool→1/0 уже в `_post_ws`).
    - `course_tools.py`: `class UpdateModuleSchema(BaseModel)` — `cmid: int`, `name: str = ""`, `intro: str = ""`, `content: str = ""`, `chapters: list[BookChapterSchema] = []`, `externalurl: str = ""`, `file_path: str = ""`/`filename: str = ""`/`file_content_base64: str = ""` (XOR через `_prepare_resource_source`), `display: int = 0` (0..6), `idnumber: str | None = None` (≤100), `visible: int = 1` (0|1). `_update_module_impl(settings, cmid, schema, *, moodle_transport=None)`: для `resource` с файлом — `client.upload_draft_file(...)` → `draftitemid`; затем `client.update_module(cmid, payload)`; Markdown→HTML через `markdown_to_html`.
    - `server.py`: `@mcp.tool() def update_module(schema: UpdateModuleSchema) -> UpdateModuleResult | ToolFailure` + обновить docstring `build_or_update_course` (`@param mode`) и `update_module`: явно указать, что для правки ОДНОГО существующего модуля вызывается `update_module(cmid=...)`, а не `build_or_update_course`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 2
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 5:** Pytest-тесты `update_module` (Python)
  - **Слой:** Python
  - **Файлы:** `mcp-server/tests/test_update_module.py` (новый, ~200 строк)
  - **Точка правки:** новый тестовый модуль (`httpx.MockTransport`, без реальной сети)
  - **Строк изменяется:** ~200 (новый файл)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `httpx.Client(transport=httpx.MockTransport(...))`: валидация `UpdateModuleSchema` (cmid обязателен; `visible`/`display` вне диапазона → ValidationError; `idnumber` > 100 → ValidationError); маппинг payload для 5 типов (page/book/url/resource/label) — ключи в теле POST; резолв `file_path` от `RESOURCE_ROOT` (`make_settings(resource_root=...)` + `_read_resource_file`); обработка ошибки Moodle (`exception`/`errorcode`/`success=false` → `ToolFailure.errorcode`).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 4
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 6:** UI (#55) + локализация (#54) формы `setup.php` (PHP)
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/setup.php` (183 строки), `moodle-code/public/local/mcp/lang/en/local_mcp.php` (130 строк), `moodle-code/public/local/mcp/lang/ru/local_mcp.php` (новый, ~130 строк)
  - **Точка правки:** `setup.php` форма `action=provision` — строки 154–181; бейджи `'OK'/'WARNING'/'ERROR'` — строки 88–90
  - **Строк изменяется:** ~170 (3 файла)
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:**
    - **#55 (вёрстка):** форму `action=provision` перестроить на Bootstrap/сетку Moodle: каждое поле в `form-group` + `d-flex`/`row`-обёртки; label+input `id=mcpusername`/`mcpiptestriction`, `html_writer::checkbox('rotatetoken',1,false,...)`, submit — выровнять по одной линии на широком экране, перенос в колонку на узких (360–375/768/1024 px) без горизонтального скролла. Сохранить `name`/`id`/`value`/`sesskey`/`action=provision`, связь label↔input, клик по тексту чекбокса. Без собственного CSS и жёстких px-ширин.
    - **#54 (локализация):** бейджи `$ok/$warn/$err` (setup.php:88–90) → `get_string('setupstatusok'|'setupstatuswarning'|'setupstatuserror','local_mcp')`; добавить 3 ключа в `lang/en/local_mcp.php`; создать `lang/ru/local_mcp.php` с русскими переводами ВСЕХ ключей en (ключи идентичны; плейсхолдеры `{$a}`/`{$a->...}` без склейки в PHP; не переводить `mcp_service`/`mcp`/`MCP`/`REST`/`.env`/`MOODLE_*`).
  - **Ядро к проверке (`search_moodle_core`):** нет (стандартные `html_writer`/`html_table`/`\core\notification`/`get_string`)
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/setup.php` → `phpcbf --standard=moodle` → `phpcs --standard=moodle public/local/mcp/setup.php public/local/mcp/lang/en/local_mcp.php public/local/mcp/lang/ru/local_mcp.php` (0/0); визуально en/ru

- [x] **Шаг 7:** Финализация релиза v0.10.0 (Docs/bookkeeping)
  - **Слой:** Docs
  - **Файлы:** `moodle-code/public/local/mcp/version.php` (31), `mcp-server/pyproject.toml` (42), `mcp-server/src/moodle_mcp/__init__.py` (3), `mcp-server/uv.lock`, `CHANGELOG.md` (221), `README.md`, `docs/ARCHITECTURE.md`, `docs/DEPLOYMENT.md`, `docker-compose.mcp.yml`, `.clinerules/moodle-api-notes.md` (120 строк)
  - **Точка правки:** версии `0.9.2`/`2026121800` → `0.10.0`/`2026121801` по всем файлам; `.clinerules/moodle-api-notes.md` — секция «Точечное обновление модуля (`local_mcp_update_module`)»
  - **Строк изменяется:** ~40 + уплотнение `moodle-api-notes.md` (лимит ≤ 120 строк — файл уже на 120, поэтому секцию `update_module` вписать через уплотнение существующих записей)
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** `version.php`: `$plugin->version = 2026121801;` + `$plugin->release = '0.10.0';`; `pyproject.toml` `version = "0.10.0"`; `__init__.py` `__version__ = "0.10.0"`; `uv.lock` блок `name = "moodle-mcp"` → `version = "0.10.0"`; `CHANGELOG.md` — секция `## [0.10.0] - 2026-12-18` (feature `update_module` + #54 + #55); `README.md`/`docs/ARCHITECTURE.md`/`docs/DEPLOYMENT.md`/`docker-compose.mcp.yml` — `0.9.2`→`0.10.0`, `2026121800`→`2026121801`, образ `moodle-mcp:0.9.2`→`moodle-mcp:0.10.0`. В `moodle-api-notes.md` зафиксировать контракт `update_module` со ссылками на сверенные `set_coursemodule_visible`/`set_coursemodule_idnumber`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 1–6
  - **Проверка:** `wc -l .clinerules/moodle-api-notes.md` (≤120); визуальная сверка версий; `cd mcp-server && uv lock --check`; полный гейт ниже

Финальный гейт (после всех шагов): `phpcs --standard=moodle public/local/mcp` → 0/0; `vendor/bin/phpunit --testsuite local_mcp_testsuite` (dev PostgreSQL 17 + staging MySQL 8.4) → `OK (... tests), 0 Notices`; `cd mcp-server && uv run ruff check . && uv run pytest`.
