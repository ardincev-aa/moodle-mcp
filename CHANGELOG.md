# Changelog

Все значимые изменения проекта документируются в этом файле.

## [0.12.1] - 2026-12-28

Патч-релиз (#79): единый структурный контракт Moodle XML для PHP `local_mcp_import_xml`
и Python `validate_quiz_xml`. Дополнительно закрыты находки full-review: регистр имён
тегов, извлечение PDF, сохранение ограничений токена и отказ от транспорта SSE.
Сигнатуры WS и MCP-инструментов не менялись.

### Исправлено
- **#79 — структура Moodle XML (`classes/local/quiz_xml_structure.php`, `import_xml.php`, `quiz_xml.py`):** документ принимается только если корень — ровно `quiz` (регистр значим), без namespace URI и префикса; `<question>` (включая `type="category"`) — только прямые дети `<quiz>`; минимум один импортируемый вопрос. PHP: `invalidxml` / `noquestions`; Python: `QuizXmlError` → MCP `quizvalidationfailed`. Семантика `truefalse`/`shortanswer`/CJK на PHP не переносилась.
- **Регистр имён тегов при импорте (`import_xml.php`):** поиск вопросов и категорий больше не использует `strtolower`; категории читаются xpath `/quiz/question[@type="category"]`.
- **Извлечение PDF (`content_helper::extract_pdf_text()`):** входной путь проверяется через `realpath()`; временный каталог запроса удаляется в `finally`.
- **Ограничения существующего токена (`role_manager::ensure_service_user()`, CLI, `setup.php`):** `null` сохраняет текущие `iprestriction`/`validuntil`, явная пустая строка/`0` очищает их без ротации. CLI пишет `--token-file` с `umask(0077)` и `LOCK_EX`. Страница настройки подставляет сохранённый `iprestriction`.

### Изменено
- **Транспорт MCP-сервера (`server.py`):** поддерживаются `stdio` и `streamable-http`; `sse` снят.

### Добавлено
- **Общие фикстуры структуры:** `moodle-code/public/local/mcp/tests/fixtures/quiz_xml/` (валидные и отказные кейсы, включая `invalid_prefixed_question.xml`) и PHPUnit/pytest на одном наборе.

### Версии
- PHP-плагин `local_mcp`: `$plugin->version = 2026122800`, `$plugin->release = '0.12.1'`.
- Python MCP-сервер: `0.12.1` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).

### Гейты
- PHPUnit `local_mcp_testsuite`: `OK (173 tests, 1146 assertions)` — PostgreSQL 17.12 (dev, Moodle 5.3.2) и MySQL 8.4.13 (staging, Moodle 5.3.2); `phpcs --standard=moodle` (`version.php`) — 0 ошибок; `php -l` по всему плагину — без ошибок.
- Python: `ruff check .` — All checks passed; `mypy src` — Success (9 files); `pytest` — 227 passed; `uv lock --check` — OK; `check_versions.py` — `OK (0.12.1)`.

## [0.12.0] - 2026-12-20

Минорный релиз (#69): сохранение HTML-вёрстки и изображений `@@PLUGINFILE@@` при записи и чтении
(`raw_html` / `content_format="html"`), in-place синхронизация глав книги без потери файлов.
Обратная совместимость сохранена дефолтами `raw_html=False`, `content_format="markdown"`.

### Добавлено
- **Запись HTML (`course_schema.py`, `course_tools.py`):** `ContentFormat = Literal["markdown", "html"]` и `render_content(text, content_format="markdown")`; поля `content_format` у `PageModule`, `LabelModule`, `BookChapterSchema` и `UpdateModuleSchema`. При `content_format="html"` контент/главы уходят как есть (санитайзер `nh3.clean()`), `intro`/`summary` остаются Markdown→HTML. Whitelist санитайзера расширен блочной разметкой (`div`, `span`, `figure`, `figcaption`, `table`, `sup`, `sub`, `s`, `u`, `small`, `mark`, `dl/dt/dd`, `kbd`, `samp`) и атрибутами `img` (`src`, `alt`, `title`, `width`, `height`, `class`, `id`, `loading`), `a`, `table`/`th`/`td`; `@@PLUGINFILE@@` сохраняется как относительный URL, `javascript:`/`data:`/`<script>`/`on*` вырезаются.
- **Чтение HTML (`get_module_content` + MCP-сервер):** параметр `raw_html` (WS `local_mcp_get_module_content`, `MoodleClient.get_module_content`, MCP-tool `get_course_materials`). При `raw_html=true` `page`/`label`/главы `book` возвращаются HTML-разметкой (`content_helper::html_to_safe_fragment()`), `format='html'` (заголовки глав — `<h2>`/`<h3>`). При `format='html'` частичная обрезка по `max_chars` отключается — не влезающие модули целиком уходят в `omitted_cmids`.
- **PHP `content_helper::html_to_safe_fragment()`:** regex-чистка `<style>`/`<script>`/комментариев/base64 `data:`-URI без `html_to_text()` — возвращает HTML-разметку.

### Исправлено
- **Файлы глав книги (`populate/book_helper.php:sync_book_chapters()`):** синхронизация стала in-place по `pagenum` — существующие `book_chapters.id` сохраняются (вместе с файлами `mod_book/chapter/<id>` и ссылками `@@PLUGINFILE@@`), лишние главы удаляются только со своими файлами, новые вставляются; события `chapter_updated`/`chapter_created`/`chapter_deleted`.
- **Файлы `intro` при `update_module` (`populate/module_processor.php`):** `introeditor['itemid'] = IGNORE_FILE_MERGE` вместо `0` — `update_moduleinfo()` больше не вытирает filearea `mod_<name>/intro` (раньше `file_save_draft_area_files(0, ...)` удалял файлы).
- **Обрезка HTML в MCP-сервере (`server.py:_build_materials_text()`):** модуль с `format='html'` не режется частично; если ни один модуль не поместился целиком, возвращается `truncated=True` с перечнем всех `cm_ids` в `omitted_cmids` и маркером `[TRUNCATED: ...]` (раньше — `truncated=False`, `omitted_cmids=[]`).
- **Defence-in-depth для `raw_html` (`classes/content_helper.php:html_to_safe_fragment()`):** при чтении HTML дополнительно вырезаются inline-обработчики событий (`on+=`) и опасные URI-схемы (`javascript:`, `vbscript:`) в атрибутах тегов (обрабатываются только внутренности тегов — видимый текст не затрагивается).
- **Обновление ограничений существующего токена (`classes/setup/role_manager.php:ensure_service_user()`):** при `rotatetoken=false` и уже существующем постоянном токене новые непустые `iprestriction`/`validuntil` синхронизируются в запись `external_tokens` (`$DB->update_record()`), а не игнорируются молча.
- **Локализованное сообщение об ошибке импорта (`classes/external/import_xml.php`):** в ответ WS на непредвиденное `moodle_exception` возвращается `get_string('importerror_invalidfile')` вместо сырого `$e->getMessage()` (детали — только в `debugging()`).

### Версии
- PHP-плагин `local_mcp`: `$plugin->version = 2026122003`, `$plugin->release = '0.12.0'`.
- Python MCP-сервер: `0.12.0` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).

### Тесты
- PHPUnit: `test_get_module_content_raw_html_page/label/book`, `test_get_module_content_raw_html_strips_script_and_style`, `test_get_module_content_default_format_unchanged` (`content_test.php`); `test_update_book_preserves_chapter_files_and_pluginfile`, `test_update_book_deletes_surplus_chapter_files_only`, `test_update_page_preserves_module_files` (`update_module_test.php`); `test_content_helper_html_to_safe_fragment_keeps_markup/empty`; обновлён `test_populate_course_book_replace_syncs_chapters_and_events` (in-place события); `test_get_module_content_raw_html_strips_event_handlers_and_javascript_urls` (`content_test.php`), `test_ensure_service_user_updates_token_restrictions_without_rotation` (`setup_test.php`).
- pytest: `test_sanitize_html_fragment_preserves_img_and_pluginfile`, `test_sanitize_strips_script_onerror_javascript_data`, `test_section_to_payload_html_content_format`, `test_update_module_html_content_format_sends_raw_html`, `test_update_module_default_markdown_regression`, `test_client_get_module_content_raw_html_param`, `test_get_course_materials_raw_html_passes_flag`, `test_build_materials_text_no_partial_truncation_for_html`.

### Гейты
- PHPUnit `local_mcp_testsuite`: `OK (170 tests, 1073 assertions)` — PostgreSQL 17.12 (dev, Moodle 5.3.2) и MySQL 8.4.13 (staging, Moodle 5.3.2); `phpcs --standard=moodle` (изменённые файлы) — 0 ошибок; `php -l` по всему плагину — без ошибок.
- Python: `ruff check .` — All checks passed; `mypy src` — Success (9 files); `pytest` — 216 passed; `uv lock --check` — OK; `check_versions.py` — `OK (0.12.0)`.

## [0.11.1] - 2026-12-20

Патч-релиз: ужесточение контроля доступа к сервису `mcp`, hardening CLI/аудита,
гарантированное восстановление роли `mcp_service` при обновлении плагина и
регрессионные тесты v0.11.0.

### Изменено
- **`restrictedusers => 1` для сервиса `mcp` (`db/services.php`):** токен выдаётся только явно авторизованным в `external_services_users` пользователям (иначе `usernotallowed`); сервисный пользователь `mcp_service` уже авторизуется через `webservice::add_ws_authorised_user()`. `db/upgrade.php` (savepoint `2026122001`) идемпотентно включает флаг для существующих инсталляций.

### Исправлено
- **#64 — `upload_course_resource` / `populate_course` (`append`) затирал `summary` существующей секции:** параметр `summary` стал опциональным (`VALUE_DEFAULT, null`) в WS `local_mcp_populate_course`; `course_populator::resolve_and_prepare_section()` (`?string $summary`) не сравнивает и не передаёт `summary`/`summaryformat` в `course_update_section()`, если значение не задано (`null`), явная строка (включая `''`) по-прежнему записывается и очищает поле (#63). Python-клиент (`moodle_client.py`) отправляет `sections[i][summary]` только если `summary is not None`.
- **#65 — роль `mcp_service` не восстанавливалась при обновлении плагина:** `db/upgrade.php` больше не привязывает вызов `role_manager::ensure_role()` к устаревшему блоку `$oldversion < 2026121700`; идемпотентный `ensure_role()` вызывается безусловно в конце `xmldb_local_mcp_upgrade()` (перед `return true`), поэтому удалённая роль пересоздаётся с 35 capability при любом повышении версии плагина. `$plugin->version = 2026122002`.
- **Сервисный пользователь и язык сайта (`role_manager::ensure_service_user()`):** `lang` создаваемого пользователя берётся из языка сайта (`$CFG->lang`) с проверкой установленных языковых пакетов (fallback — текущий язык), вместо захардкоженного значения.
- **#66 — адаптивность страницы настройки `/local/mcp/setup.php`:** таблица диагностики обёрнута в `table-responsive`, длинные значения (списки capability, блок токена) переносятся (`text-break`, `white-space: pre-wrap`), группы полей и кнопок получили `flex-wrap` — устранены горизонтальный скролл и обрезание кнопок на 320–360px, 576–600px и 992–1800px.
- **#67 — диагностика лишних capability роли `mcp_service`:** `role_manager::run_diagnostics()` возвращает `role_capabilities.extra` (capability, назначенные сверх эталонных 35, отсортированы); `setup.php` выводит их отдельной строкой «Лишние права» (`setuproleextras`).
- **#68 — подтверждение `syncrole` и отступ кнопки:** кнопка «Синхронизировать права роли `mcp_service`» реализована отдельной POST-формой (`action=syncrole`, `sesskey`) с модальным подтверждением Moodle 5.x (`data-confirmation="modal"`, текст в `data-confirmation-content` из строки `setupconfirmsyncrole`) и верхним отступом `mt-3`; добавлены языковые строки в `lang/en` и `lang/ru` (включая отсутствовавшую `setupconfirmrotate` для ru).

### Безопасность
- **Контроль доступа (`get_course_structure`, `get_module_content`):** чтение модуля `book` проверяет реальную capability `mod/book:read` (вместо несуществующей `mod/book:view`); `update_module` / `module_processor::update_module()` передаёт нормализованный `visible` (clamp 0..1) в `set_coursemodule_visible()`.
- **Hardening CLI и аудита:** `cli/setup_service_user.php` по умолчанию маскирует постоянный токен; флаги `--show-token` и `--token-file` (запись файла с правами `0600`); выпуск и ротация сервисного токена фиксируются событием `\core\event\webservice_token_created` (без секрета токена в логе).
- **Документация:** уточнено количество capability роли `mcp_service` (35; `docs/ARCHITECTURE.md`, `role_manager`), добавлен `SECURITY.md` с инвариантами безопасности.

### Добавлено
- **Backfill-тесты:** PHPUnit — clamp `visible` (5→1, −1→0) перед `set_coursemodule_visible()` (`populate_course_test.php`); гейт `mod/book:read` для `get_module_content` (warning `cmhidden`) и `get_course_structure` (`content_test.php`, `course_query_test.php`); тест восстановления роли `mcp_service` (35 capability) при вызове `xmldb_local_mcp_upgrade()` после её удаления (`setup_test.php`).
- **Регрессионные тесты #64:** PHPUnit `test_populate_course_append_preserves_summary_when_omitted`; pytest `test_upload_course_resource_does_not_send_section_summary`, `test_populate_course_section_summary_serialization`.
- **Тест диагностики #67:** PHPUnit `setup_test::test_run_diagnostics_reports_extra_capabilities` (лишняя capability попадает в `role_capabilities.extra`).
- **Тесты UI/диагностики #66–#68:** PHPUnit `setup_test::test_ensure_role_removes_extra_capabilities_when_forced` (лишняя capability вычищается при `ensure_role(true)`) и `setup_test::test_setup_page_renders_syncrole_confirmation` (рендер `setup.php` содержит форму `action=syncrole` и `data-confirmation-content`).

### Версии
- PHP-плагин `local_mcp`: `$plugin->version = 2026122002`, `$plugin->release = '0.11.1'`.
- Python MCP-сервер: `0.11.1` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).

### Гейты
- PHPUnit `local_mcp_testsuite`: `OK (158 tests, 1005 assertions)` — PostgreSQL 17.12 (dev, Moodle 5.3.2) и MySQL 8.4.13 (staging, Moodle 5.3.2); `phpcs --standard=moodle public/local/mcp` — 0 errors / 0 warnings; `php -l` по всему плагину — без ошибок.
- Python: `ruff check .` — All checks passed; `mypy src` — Success; `pytest` — 206 passed; `uv lock --check` — OK; `check_versions.py` — `OK (0.11.1)`.

## [0.11.0] - 2026-12-20

Минорный релиз: закрытие регресса #56/#59/#60/#61, автоматизация проверок в CI/CD,
декомпозиция крупных файлов (PHP и Python), статическая типизация `mypy` и релизная гигиена.

### Исправлено
- **#61 — `update_module` затирал контент `page` (`classes/external/populate/module_processor.php`):** текущее содержимое `page` читается из `$data->content` (колонка `page.content`, string), а не из отсутствующего в этот момент `$data->page['text']`. При частичном обновлении (`name`, `visible` и т.п.) `content` и `intro` сохраняются; явный `''` по-прежнему очищает поле.
- **`set_coursemodule_visible()` (`module_processor::update_module()`):** передаётся clamped-значение `visible` (0..1), а не сырое значение payload.
- **Просмотр книги (`mod_book`):** capability-гейт использует реальную `mod/book:read` вместо несуществующей `mod/book:view` (`get_course_structure`, `get_module_content`); `mod/book:read` добавлена в роль `mcp_service` (`role_manager`).
- **Верифицированы регрессы:** #56 (обрезка первого модуля по `max_chars`), #59 (`_failure_from_warnings` → `errorcode`), #60 (warning о пустом `feedback` у `shortanswer`).

### Добавлено
- **CI (`.github/workflows/ci.yml`):** джобы `python` (`uv sync --frozen` → `ruff` → `pytest`), `php-static` (`php -l` по всему плагину + `phpcs --standard=moodle`), `phpunit-mysql` (MySQL 8.4 + `ONLY_FULL_GROUP_BY`, Moodle 5.3, `local_mcp_testsuite`); триггеры `push`/`pull_request`.
- **Гейт релиза (`release-artifacts.yml`):** job `ci-gate` (успешный прогон `ci.yml` для целевого SHA + сверка версий) с `needs: [ci-gate]` у `release-assets`; release notes генерируются из последней секции `CHANGELOG.md`.
- **Сверка версий (`.github/scripts/check_versions.py`):** `pyproject.toml` ↔ `$plugin->release` в `version.php`, exit 1 при расхождении.
- **`mypy`** в dev-зависимостях + `[tool.mypy]` (`check_untyped_defs`, `no_implicit_optional`, `warn_unused_ignores`); compat-импорт `MCPServer`/`FastMCP` вынесен в `src/moodle_mcp/_compat.py`.
- **Docker:** пиннинг версий (`ghcr.io/astral-sh/uv` по digest, Composer `2.11.4` с SHA256-проверкой, `moodlehq/moodle-cs:3.10.0`) и `HEALTHCHECK` в `mcp-server/Dockerfile`.
- **Тесты:** PHPUnit — сохранение `content`/`intro` у `page` и `externalurl` у `url` при частичном обновлении + пограничные состояния `content`/`intro` (`отсутствует` / `null` / `""`) на `page`; pytest — payload `update_module` (`model_fields_set`).

### Изменено
- **Декомпозиция PHP:** оркестрация `populate_course` вынесена в `classes/external/populate/course_populator.php` (17 методов); `populate_course.php` — 1266→652 строки тонких обёрток, публичные сигнатуры WS не изменились (`list_methods.py` до/после совпадает).
- **Декомпозиция Python-тестов:** `test_moodle_mcp.py` разбит на `test_quiz.py`, `test_import.py`, `test_materials.py`, `test_courses.py`, `test_transport.py` + общий `tests/helpers.py`.
- **Версии:** PHP-плагин `local_mcp` — `$plugin->version = 2026122000`, `$plugin->release = '0.11.0'`; Python MCP-сервер — `0.11.0` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).

### Гейты
- PHPUnit `local_mcp_testsuite`: `OK (150 tests, 968 assertions)` — PostgreSQL 17.12 (dev, Moodle 5.3.2) и MySQL 8.4.13 (staging, Moodle 5.3.2); `php -l` по всему плагину — без ошибок; `phpcs --standard=moodle` по изменённым файлам — 0 нарушений.
- Python: `ruff check .` — All checks passed; `mypy src` — Success (9 файлов); `uv lock --check` — OK; `pytest` — 204 passed.

## [0.10.4] - 2026-12-19

Патч-релиз поверх v0.10.3 (`version=2026121901`): продакшн уже на `2026121901`,
поэтому коммиту с устранением замечаний аудита WARNING/NIT присвоен
`version=2026121902` — Moodle выполнит upgrade плагина. Документация разведена:
v0.10.3 — security-патч (6 находок), v0.10.4 — аудит WARNING/NIT и `MATURITY_BETA`.

### Исправлено
- **`import_xml` — буферизация вывода всего пайплайна (`classes/external/import_xml.php`):** `importpreprocess()`/`importprocess()`/`importpostprocess()` выполняются внутри единого `ob_start()/ob_get_clean()` (`try/finally`), чтобы уведомления `qformat_xml` не попадали в JSON-ответ WS; результат `importpostprocess()` сохранён и проверяется после буфера.
- **`content_helper::is_pdftotext_available()`:** при отключённой `disable_functions` функции `exec()` проба возвращает `false` (PDF-конвертация недоступна) вместо фатальной ошибки.
- **`find_courses`:** capability `moodle/category:viewhiddencategories` проверяется один раз на системном контексте — глобальные admin/manager пропускают per-category `has_capability()`.
- **`cli/setup_service_user.php`:** ошибка `chmod($tokenfile, 0600)` больше не игнорируется (`cli_error`).
- **`setup.php`:** отправленное значение `iprestriction` в поле формы экранируется через `s()`.
- **Python `_create_quiz_impl()` (`server.py`):** валидация `maxgrade` — должно быть числом `> 0`, иначе `ToolFailure`.
- **Python `UpdateModuleResult` (`moodle_client.py`):** `success: Literal[True]` для успешного ответа (типизация).

### Тесты
- `populate_course_test::test_book_chapters_schema_contract()` — контракт колонок `book_chapters`, которые пишет `populate\book_helper`.
- `quiz_test::test_import_sql_schema_contract()` — контракт колонок `question_bank_entries`/`question_versions`/`question`, которые читает `import_xml::load_existing_question_names()`.

### Изменено (версии)
- PHP-плагин `local_mcp`: `$plugin->version = 2026121902`, `$plugin->release = '0.10.4'`, `$plugin->maturity = MATURITY_BETA` (в v0.10.3 было `MATURITY_ALPHA`).
- Python MCP-сервер: версия `0.10.4` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).

### Гейты
- PHPUnit `local_mcp_testsuite`: `OK (144 tests, 948 assertions)` — PostgreSQL 17.12 (dev, Moodle 5.3.2) и MySQL 8.4.13 (staging, Moodle 5.3.2); `php -l` по всему плагину — без ошибок; `phpcs --standard=moodle` по изменённым файлам — 0 нарушений.
- Python: `ruff check` — All checks passed; `uv lock --check` — OK; `pytest` — 202 passed.

## [0.10.3] - 2026-12-19

Security-патч по итогам внешнего аудита (6 находок). Находки #4 (CLI-маскировка
токена) и #5 (`MCP_AUTH_TOKEN`) уже были реализованы в v0.10.2 — в этом релизе они
верифицированы регрессией и зафиксированы в документации.

### Безопасность
- **#1 — валидация и экранирование `iprestriction` в `setup.php`:** `role_manager::validate_iprestriction()` стал `public static`, разбор входа через `preg_split('/[\s,;]+/', ...)` (пробел / запятая / `;` / перенос строки), каждый элемент проверяется `is_valid_subnet_spec()` (`cleanremoteaddr()` для single/prefix/обоих концов range, маска 0..32 / 0..128 для CIDR); некорректный элемент → `\invalid_parameter_exception`. Поле формы читается как `PARAM_RAW`, ошибка валидации показывает error-notice и не запускает `ensure_service_user()`; отправленное значение выводится в поле через `s()`. Все write-действия остаются под `confirm_sesskey()`. Lang-строка `setupiprestrictioninvalid`.
- **#2 — PDF-конвертация в `make_request_directory()`:** `content_helper::extract_pdf_text()` пишет `.txt` в изолированную директорию запроса (`pdftotext-<uniqid>.txt`) и удаляет его в `finally` при любом исходе; источник `$filepath` по-прежнему из `stored_file::copy_content_to_temp()`. `.clinerules/security.md` §2.
- **#3 — аудит выпуска/ротации токена:** `role_manager::ensure_service_user()` в ветке создания нового токена (первичное создание и ротация) триггерит `\core\event\webservice_token_created` (`objectid` = id токена, `relateduserid` = id сервисного пользователя, `other['auto'] = false`), `add_record_snapshot('external_tokens', ...)` не добавляется — секрет токена не попадает в лог. Чекбокс `rotatetoken` в `setup.php` получил `data-confirm` (строка `setupconfirmrotate`).
- **#4 (уже в v0.10.2, подтверждено):** `cli/setup_service_user.php` не печатает постоянный токен в `stdout` по умолчанию (маскирует); флаги `--token-file` (файл с правами `0600`) и `--show-token`.
- **#5 (уже в v0.10.2, подтверждено):** `mcp-server` требует `MCP_AUTH_TOKEN` для `streamable-http` вне loopback (`resolve_auth_token()`, `LOCAL_HOSTS`), проверка `Authorization: Bearer` выполняется тайм-безопасно (`hmac.compare_digest()` в `_bearer_token_ok()`, `BearerAuthMiddleware`).
- **#6 — тесты и документация:** PHPUnit-тесты находок #1–#3 (`setup_test` / `content_test`), версия `v0.10.3`, `docs/SECURITY.md` и раздел ротации токена в `docs/OPERATIONS.md` §4.

### Изменено (версии)
- PHP-плагин `local_mcp`: `$plugin->version = 2026121901`, `$plugin->release = '0.10.3'`.
- Python MCP-сервер: версия `0.10.3` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).

### Гейты
- PHPUnit `local_mcp_testsuite`: `OK (142 tests, 926 assertions)`, 0 Notices — PostgreSQL 17.12 (dev, Moodle 5.3.2); `phpcs --standard=moodle` по изменённым файлам — 0 нарушений.
- Python: `ruff check` — All checks passed; `pytest` — зелёные (регрессия `MCP_AUTH_TOKEN`).

## [0.10.2] - 2026-12-19

Патч-релиз по issues #56–#63: точечное `update_module` без затирания полей,
валидация дублей `idnumber`, обрезка первого модуля по `max_chars`, предупреждение
о пустом `feedback` у `shortanswer`, учёт `summary` секции и pin версии MCP SDK.

### Исправлено
- **`update_module` затирал незаданные поля (#57/#61/#62):** `UpdateModuleSchema` (Python) — все поля кроме `cmid` опциональны (`name: str | None` с `min_length=1`, `intro/content/externalurl/display/visible: ... | None = None`), в WS уходят только явно переданные поля (`model_fields_set`). PHP WS `local_mcp_update_module`: параметры принимают `null` (`VALUE_DEFAULT`), `module_processor::update_module()` читает текущие значения из БД до перезаписи: `null` → оставить из БД, явная пустая строка `intro`/`content` → очистить; `visible` применяется только если передан и отличается от текущего (`set_coursemodule_visible()`).
- **Дубли `idnumber` (#58):** MCP `build_or_update_course` — `CourseSchema` (`@model_validator`) отклоняет повтор непустого `idnumber` как `ValidationError` → `ToolFailure` до сетевых вызовов; прямой REST `local_mcp_populate_course` — предпроверка внутри payload (`collect_duplicate_idnumber_positions()`): первый модуль остаётся, последующие дубли пропускаются с warning `populateidnumberdup`.
- **Обрезка первого модуля по `max_chars` (#56):** `_build_materials_text()` (`server.py`) обрезает первый/единственный блок по остатку `max_chars` маркером `[TRUNCATED: ...]`; `modules[i].content`/`truncated` и корневой `truncated` обновляются, `omitted_cmids` — только полностью пропущенные модули; `returned_chars == len(materials)`, `total_chars` — полный объём.
- **Warning о пустом `feedback` у `shortanswer` (#60):** `quiz_xml._check_shortanswer()` добавляет warning для каждого варианта ответа с пустым `<feedback>`; правило едино для `generate_quiz_xml` и `validate_quiz_xml`.
- **`summary` секции не обновлялась (#63):** `populate_course::resolve_and_prepare_section()` учитывает отличие `summary` в условии обновления (сравнение через `content_helper::collation_key()`), всегда передаёт `summary` в `course_update_section()` — пустой `summary` очищает поле.
- **Потеря `errorcode`/`message` из `warnings` WS (#59):** `MoodleClient._failure_from_warnings()` (`moodle_client.py`) извлекает `message` и `warningcode` из первого словаря `warnings[]` в `MoodleApiError`.

### Python
- Pin `mcp[cli]>=2.3,<2.5` в `mcp-server/pyproject.toml` (на `mcp 2.4.0` меняется `title` в схеме инструмента); тест схемы тула сделан версионно-независимым (`type`/`$ref`).

### Аудит (security/hardening)
- `cli/setup_service_user.php`: постоянный токен больше не печатается в `stdout` по умолчанию (маскируется); добавлены флаги `--show-token` и `--token-file` (запись файла с правами `0600`) — соответствует `.clinerules/security.md` §3.
- `role_manager::ensure_service_user()`: список `iprestriction` валидируется (`cleanremoteaddr()`, три формата `address_in_subnet()`), некорректные записи отклоняются (`invalid_parameter_exception`) — `.clinerules/security.md` §1.
- `content_helper::extract_docx_text()`: разбор `word/document.xml` с `LIBXML_NONET` — `.clinerules/security.md` §4.
- `course_tools.UpdateModuleSchema.externalurl`: добавлен валидатор http/https-схемы (паритет с `UrlModule`).
- `get_course_structure`: оценка объёма книги учитывает только видимые главы (`hidden = 0`), согласовано с `get_module_content`.
- Версии подняты до `0.10.2` (`version.php` → `2026121900`/`0.10.2`, `pyproject.toml`, `__init__.py`, `uv.lock`).

### Гейты
- PHPUnit `local_mcp_testsuite`: `OK (135 tests, 906 assertions)` — PostgreSQL 17.12 (dev, Moodle 5.3.2) и MySQL 8.4 (staging); `phpcs --standard=moodle` по изменённым файлам — 0 нарушений.
- Python: `ruff check` — All checks passed; `pytest` — 202 passed.

## [0.10.1] - 2026-12-18

Патч-релиз по итогам аудита v0.10.0: порядок проверки токена в WS, экономичные
запросы/оценки структуры, усиление валидации Python-схем и устойчивость импорта SDK.

### Исправлено
- **Порядок проверки токена в WS (`local_mcp\external\create_quiz`, `populate_course`):** `self::validate_context(\context_system::instance())` вызывается **до** поиска курса — невалидный токен не узнаёт, существует ли `courseid`.
- **`local_mcp\external\find_courses`:** имена категорий подгружаются только для категорий текущей страницы выдачи (`get_in_or_equal` + `get_records_sql`) вместо полного `get_records_menu('course_categories')`.
- **`local_mcp\external\get_course_structure`:** оценка размера тела модуля читает только минимальные колонки (`id, content` / `id, intro`), docstring приведён в соответствие с фактическим поведением.

### Python
- `_resolve_course_id()`: потолок страниц обхода (`COURSE_ID_LOOKUP_MAX_PAGES = 20`) — защита от чрезмерного числа запросов при резолве `shortname`.
- `course_schema.AssignModule.duedate`: ограничение `ge=0`.
- `quiz_builder._render_answers()`: проверка, что каждый элемент `answers` — `QuizAnswerSpec`, иначе `QuizBuildError`.
- `course_tools._build_or_update_course_impl()`: таймаут клиента — `TIMEOUT_UPLOAD` (согласован с загрузкой ресурсов).
- `server.py`: безопасный импорт `MCPServer` с fallback на `FastMCP` для совместимости версий SDK `mcp` 2.x.

### Изменено (версии)
- PHP-плагин `local_mcp`: `$plugin->version = 2026121802`, `$plugin->release = '0.10.1'`.
- Python MCP-сервер: версия `0.10.1` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`); образ `ghcr.io/ardincev-aa/moodle-mcp:v0.10.1`.

## [0.10.0] - 2026-12-18

Релиз точечного обновления одного модуля курса по `cmid` (WS `local_mcp_update_module`
+ MCP-инструмент `update_module`) и закрытия UI/l10n-задач #54 и #55.

### Добавлено
- **WS `local_mcp_update_module` (`local_mcp\external\update_module`):** точечное обновление одного существующего модуля по `cmid` (`page`/`book`/`url`/`resource`/`label`) через `\local_mcp\local\module_updater::update()` → `module_processor::update_module(..., allowshrink=false)`. Поддерживает `name`/`intro`/`content`, главы книги (`chapters`), `externalurl`/`display`, `draftitemid` (resource), `idnumber` (≤100) и `visible` (0|1). Ошибки: несуществующий/неподдерживаемый модуль → `success=false` + `updatemodnotfound`/`updatemodunsupported`, `idnumber` >100 → `updatemodidnumbertoolong`; `required_capability_exception` пробрасывается. Функция зарегистрирована в `db/services.php` (сервис `mcp`).
- **MCP-инструмент `update_module` (Python):** `MoodleClient.update_module()` (POST `local_mcp_update_module`), Pydantic-схема `UpdateModuleSchema` (`cmid` обязателен, `display` 0..6, `visible` 0|1, `idnumber` ≤100), Markdown → HTML для `intro`/`content`/глав, предварительная загрузка файла ресурса в draft (`upload_draft_file` → `draftitemid`), XOR-источники `file_path` / `filename` + `file_content_base64`. Docstring `build_or_update_course` явно отсылает точечную правку одного модуля к `update_module(cmid=...)`.
- **PHPUnit-тесты `update_module_test` (9 тестов):** обновление всех 5 типов модулей, нетронутость соседних модулей/секций, установка `idnumber`, отказ по capability, несуществующий `cmid`.
- **Pytest-тесты `tests/test_update_module.py`:** валидация `UpdateModuleSchema`, payload-маппинг 5 типов, draft-загрузка ресурса через `RESOURCE_ROOT`, обработка ошибок Moodle (`exception`/`errorcode`/`success=false`).

### Изменено
- **UI `setup.php` (#55):** форма `action=provision` перестроена на Bootstrap-сетку (`row g-3 align-items-end`, `col-12 col-md-6 col-lg-4`, `form-group`, `d-flex`): поля выровнены в одну линию на широком экране и переносятся в колонку на узких (360–375/768/1024 px) без горизонтального скролла; сохранены `name`/`id`/`value`/`sesskey`/`action=provision`, связь label↔input и клик по тексту чекбокса.
- **Локализация (#54):** бейджи диагностики `OK`/`WARNING`/`ERROR` переведены на `setupstatusok`/`setupstatuswarning`/`setupstatuserror`; добавлен русский языковой пакет `lang/ru/local_mcp.php` (переводы всех ключей `en`, плейсхолдеры сохранены).

### Изменено (версии)
- PHP-плагин `local_mcp`: `$plugin->version = 2026121801`, `$plugin->release = '0.10.0'`.
- Python MCP-сервер: версия `0.10.0` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`); образ `ghcr.io/ardincev-aa/moodle-mcp:v0.10.0`.

### Гейты
- PHPUnit `local_mcp_testsuite`: `OK (131 tests, 882 assertions)` — PostgreSQL 17.12 (dev, Moodle 5.3.2); 0 Notices; `phpcs --standard=moodle public/local/mcp` — 0/0.
- Python: `ruff check` — All checks passed; `pytest` — 190 passed; `uv lock --check` — OK.

## [0.9.2] - 2026-12-18

Патч-релиз по итогам аудита v0.9.1: усиление порядка проверки токена в WS API,
локализация UI-мастера `setup.php`, устойчивость чтения структуры/контента к ошибкам
`modinfo` и защита прямых записей в `book_chapters` от дрейфа схемы.

### Исправлено
- **Порядок проверки токена в WS (`local_mcp\\external\\*`):** `self::validate_context(\\context_system::instance())` вызывается **до** поиска курса/категории в `delete_empty_sections`, `ensure_course`, `get_course_structure`, `get_module_content`, `import_xml` — невалидный токен больше не узнаёт, существует ли `courseid` (warning-коды не используются для разведки сайта).
- **Устойчивость чтения (`get_course_structure`, `get_module_content`):** `get_fast_modinfo()` обёрнут в `try/catch` (`moodle_exception | dml_exception`) → warning-код `contenterror_readfailed` / `structureerror_readfailed` вместо фатальной ошибки.
- **`module_processor::create_module()`:** `required_capability_exception` ретраизится до общего `catch (\\Throwable)` — отказ по capability прерывает запрос, а не превращается в warning `populatemodcreatefailed`.
- **Локализация UI `setup.php`:** все захардкоженные английские строки (заголовки таблицы диагностики, подписи полей, кнопка провижининга, уведомления POST-действий) переведены на lang-строки `setup*` в `lang/en/local_mcp.php`.
- **Защита от дрейфа схемы `book_chapters`:** новый PHPUnit-тест `test_book_chapters_insert_columns_match_core_schema()` сверяет набор колонок, которые пишет `book_helper::add_book_chapters()`, с фактической схемой `book_chapters` после апгрейда Moodle.

### Python
- `_resolve_course_id()` отвергает неположительный `courseid` (`<= 0`) как для `int`, так и для числовой строки.
- `quiz_builder`: санитайзер `sanitize_html()` и `_cdata()` удаляют NUL-байты (недопустимы в XML 1.0 и ломали плейсхолдер сущностей).
- `course_schema.ResourceModule.type` — без дефолта (`Literal["resource"]`), исключает расхождение типа при валидации.
- В `pyproject.toml` закреплены прямые зависимости `anyio>=4` и `uvicorn>=0.30`.

### Изменено (версии)
- PHP-плагин `local_mcp`: `$plugin->version = 2026121800`, `$plugin->release = '0.9.2'`.
- Python MCP-сервер: версия `0.9.2` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).

### Гейты
- PHPUnit `local_mcp_testsuite`: `OK (122 tests, 846 assertions)` — PostgreSQL 17.12 (dev, Moodle 5.3.2) и MySQL 8.4.13 (staging, Moodle 5.3.2); 0 Notices.
- Python: `ruff check` — All checks passed; `pytest` — 172 passed.
- PHP: `php -l` (весь плагин), `phpcs --standard=moodle public/local/mcp/version.php` — 0 errors / 0 warnings.

## [0.9.1] - 2026-12-17

Патч-релиз, закрывающий Issues #51, #52, #53 по итогам боевого E2E-прогона v0.9.0
и устраняющий все 11 PHPUnit Notices на Moodle 5.3.2 (депрекация API 5.2/5.3).

### Исправлено
- **`local_mcp_populate_course` (`mode="replace"`):** модули, отсутствующие в схеме, удаляются и из существующих секций курса с `section > 0`, не переданных в `sections`; секция 0 остаётся нетронутой, если не передана явно (#52).
- **`local_mcp_populate_course` / `\\core_courseformat\\local\\cmactions`:** замена устаревших `course_delete_module()` / `moveto_module()` на `\\core_courseformat\\local\\cmactions` (`delete()` / `move_end_section()`) — устранение депрекаций Moodle 5.2 (#51).
- **`local_mcp\\setup\\role_manager`:** замена deprecated `user_create_user()` на `\\core\\user::create_user()` с гейтом `method_exists` и fallback на Moodle 5.1 (#53).
- **Notices PHPUnit:** устранены все 11 PHPUnit Notices на Moodle 5.3.2 (`assertDebuggingCalled()` в негативных тестах `quiz_test.php`, баннер токена в `setup.php`, относительный `file_path` в `course_tools.py`).

### Python
- Версия сервера `0.9.1` (`pyproject.toml`, `__init__.py`); логика без изменений.

### Изменено (версии)
- PHP-плагин `local_mcp`: `$plugin->version = 2026121701`, `$plugin->release = '0.9.1'`.
- Python MCP-сервер: версия `0.9.1` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).

### Гейты
- PHPUnit `local_mcp_testsuite`: 121 tests / 836 assertions — PostgreSQL 17 (dev) и MySQL 8.4.13 (staging); 0 Notices.
- Python: `ruff check` — All checks passed; `pytest` — 172 passed.

## [0.9.0] - 2026-12-17

Закрывает Issue #50 (автонастройка сервисного аккаунта MCP: роль `mcp_service`, UI-мастер, CLI) и замечания аудита v0.9.0.

### Добавлено
- **Роль `mcp_service` (`local_mcp\setup\role_manager`):** `ensure_role()` создаёт/синхронизирует роль с 34 capability (строгий профиль `docs/DEPLOYMENT.md` §3.2) и уровнями контекста `CONTEXT_SYSTEM`/`CONTEXT_COURSECAT`/`CONTEXT_COURSE`; `enable_webservices_and_rest()` включает веб-сервисы, протокол `rest` и сервис `mcp`; `ensure_service_user()` создаёт сервисного пользователя, назначает роль в системном контексте, авторизует его в сервисе `mcp` и выпускает постоянный токен (с ротацией по флагу); `run_diagnostics()` — 5 диагностических проверок. Кэш ролей сбрасывается через `accesslib_clear_all_caches(true)`.
- **Автосоздание роли при установке/обновлении:** `db/install.php` (`xmldb_local_mcp_install`) и `db/upgrade.php` (версия `2026121700`) вызывают `role_manager::ensure_role()`.
- **UI-мастер `/local/mcp/setup.php`:** внешняя страница администрирования (`settings.php` + `admin_externalpage_setup('local_mcp_setup')`, capability `moodle/site:config`), действия POST с `require_sesskey()` (синхронизация роли, включение WS/REST, провижининг пользователя/токена), таблица диагностики; токен показывается один раз и никуда не сохраняется.
- **CLI `local_mcp/cli/setup_service_user.php`:** флаги `--check`, `--rotate-token`, `--iprestriction`, `--validuntil`; печатает готовые `MOODLE_URL`/`MOODLE_TOKEN`/`MOODLE_SERVICE`.
- **PHPUnit `tests/setup_test.php`:** создание роли (34 capability, идемпотентность), WS/REST, создание и ротация токена, диагностика, провижининг пользователя.
- **Документация:** README/ARCHITECTURE/DEPLOYMENT обновлены до v0.9.0 (3 способа настройки сервисного аккаунта, образ `ghcr.io/ardincev-aa/moodle-mcp:v0.9.0`, `relay/nginx.conf`).

### Исправлено (аудит v0.9.0)
- **`ensure_course::find_course_by_shortname()`:** fast path сужает кандидатов по уникальной колонке `shortname` (SQL `=`), полный скан с `collation_key()` выполняется только как fallback при промахе.
- **`find_or_create_category`:** выборка `course_categories` ограничена нужными колонками (`id, name, parent`) и дочерними элементами известного родителя; fallback-скан не выполняется на общем пути.
- Удалены неиспользуемые lang-строки, добавлено пояснение к прямому доступу `book_helper` к `book_chapters`.

### Python
- Изменений логики нет: `ruff format` по `mcp-server/`, bump версии; тесты расширены до 170.

### Изменено (версии)
- PHP-плагин `local_mcp`: `$plugin->version = 2026121700`, `$plugin->release = '0.9.0'`.
- Python MCP-сервер: версия `0.9.0` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).

### Гейты
- PHPUnit `local_mcp_testsuite`: 120 tests / 830 assertions — PostgreSQL 17 (dev) и MySQL 8.4.13 (staging); 3 notices (ожидаемые `debugging()` в негативных тестах `create_quiz`).
- Python: `ruff check` — All checks passed; `pytest` — 170 passed.

## [0.8.0] - 2026-12-16

Закрывает Issues #11 (SQL-фильтрация вместо полного скана `course`) и #38 (пагинация `offset`/`limit` + `total`/`has_more`).

### Добавлено
- **SQL-фильтрация в `find_courses` (#11):** поиск курсов по `shortname`/`fullname` выполняется на стороне БД через Moodle DML API (`sql_like` + `sql_compare_text`), без выгрузки всей таблицы `course` в PHP и без `LIKE`. Содержит `c.id <> :siteid`, опциональный фильтр по категории (`c.category = :categoryid`), флаг видимости (`c.visible = 1` при отсутствии `moodle/course:viewhiddencourses`) и `ORDER BY c.fullname ASC, c.id ASC`.
- **Пагинация `find_courses` (#38):** аргументы `offset` (>= 0) и `limit` (1..200, по умолчанию 50) передаются в `get_records_sql()` как `limitfrom`/`limitnum`; ответ дополнен полями `total` (`COUNT(*)` по тем же условиям) и `has_more` = `($offset + count($courses)) < $total`.
- **Поддержка модуля заданий `mod_assign` (#29):** `AssignModule` в `course_schema.py` (`type="assign"`, `name`, `intro`, `idnumber`, `duedate`, `allowsubmissionsfromdate`, `grade` > 0, `submissiontypes` — `onlinetext`/`file`/`onlinetext,file`); `populate_course` создаёт/обновляет задания (`assign_helper::apply_module_fields()` — сроки, `grade` (целое, `round`), флаги `assignsubmission_<type>_enabled`, дефолты формы); чтение — `get_course_structure`/`get_module_content` (`case 'assign'`, `read_assign()`: макс. балл, сроки, типы сдачи и очищенный `intro`).

### Гигиена кода и тесты (#48)
- **`phpcs --standard=moodle` → 0 errors / 0 warnings по всему `local_mcp`:** `error_log()` заменён на `debugging(..., DEBUG_DEVELOPER)`, дополнены docblock/one-line и `@param`, перенесены длинные строки, исправлены inline-комментарии; `defined('MOODLE_INTERNAL') || die();` удалён из автозагружаемых class-файлов (`delete_empty_sections`, `upload_draft_file`, `find_courses`, `privacy/provider`, `populate/{assign,book,quiz}_helper`).
- **События при создании книги:** `book_helper::add_book_chapters()` генерирует `\mod_book\event\chapter_created` для каждой вставленной главы (паритет с `sync_book_chapters()`); PHPUnit `test_populate_course_book_create_fires_chapter_created_events()`.
- **Python:** `ruff format` по `mcp-server/` (8 файлов), `ruff check` — All checks passed.
- **Гейты:** PHPUnit `local_mcp_testsuite` — 115 tests / 792 assertions; pytest — 166 passed.

### Изменено (версии)
- PHP-плагин `local_mcp`: `$plugin->version = 2026121602`, `$plugin->release = '0.8.0'`.
- Python MCP-сервер: версия `0.8.0` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).

## [0.7.0] - 2026-12-16

Минорный релиз (Этапы 1–3): вопросы типа `shortanswer`, санитизация `intro` в `create_quiz`, идемпотентная адресация модулей по `course_modules.idnumber`, фильтрация системного `qbank` в чтении структуры курса, исправления #6/#7/#8/#9/#10/#35 и модульный рефакторинг наполнения курса и PHPUnit.

### Добавлено
- **Вопросы `shortanswer` в `generate_quiz_xml`:** `QuizQuestionSpec.type` поддерживает `"shortanswer"`, новая модель `ShortAnswerSpec` (`text`, `fraction`, `feedback`) и union-ответы (строки допустимы как ответы на 100%); рендер `_render_shortanswer_answers()` выставляет `<usecase>` (0 — регистронезависимый, 1 — регистрозависимый), требует ≥ 1 ответа с `fraction == 100` и сохраняет дословно wildcard (`*`) и дефисы.
- **Валидация `shortanswer` в `validate_quiz_xml`:** `_check_shortanswer()` требует тег `<usecase>` со значением `0|1` и хотя бы один ответ с `fraction="100"` и непустым `<text>`.
- **Санитизация `intro` в `create_quiz` (#8):** `course_schema.sanitize_html_fragment()` (через `nh3.clean()` по whitelist тегов/атрибутов) очищает `intro` перед отправкой в Moodle; `<script>`, `on*` и теги вне whitelist вырезаются. `import_quiz_xml` — доверенный канал, не изменяется.
- **Адресация модулей по `course_modules.idnumber`:** `populate_course` принимает поле `idnumber` у модуля (`apply_idnumber()`, лимит 100 символов → warning `populateidnumbertoolong`), матчит модули двухступенчато — по `idnumber`, затем по `modname|name`; при дубликатах `idnumber` — warning `populateidnumberdup`; модуль с совпавшим `idnumber` переносится между секциями через `moveto_module()` с сохранением `cmid`. В `course_schema.py` поле `idnumber` добавлено во все 6 моделей модулей.
- **Фильтрация системного `qbank` в структуре курса:** `get_course_structure`/`list_course_materials` получили параметр `include_system` (по умолчанию системный банк вопросов скрыт), поля модуля `idnumber` и `is_system`.

### Исправлено
- **`visible = 0` для новой секции (#7):** `populate_course::resolve_and_prepare_section()` больше не форсирует `visible = 1` у вновь созданной секции.
- **Синхронизация глав книги (#6):** `populate_course::sync_book_chapters()` очищает filearea `mod_book/chapter` и генерирует события `chapter_deleted`/`chapter_created`; ручной bump `book.revision` не выполняется (ядро инкрементит его само).
- **Экранирование в ответах чтения (#10):** `find_courses` отдаёт `categoryname` через `format_string(..., true)`, `get_course_structure` — `idnumber` курса и `idnumber` модулей через `format_string(..., true, ['context' => $context])`.
- **Гигиена `version.php` (#35):** добавлены файловый docblock и `defined('MOODLE_INTERNAL') || die();` — `phpcs --standard=moodle` без ошибок.
- **Изменяемые дефолты Pydantic (#9):** `= []` заменены на `Field(default_factory=list)` в `BookModule.chapters`, `QuizModule.question_ids`, `CourseSectionSchema.modules`, `CourseSchema.sections`.

### Изменено
- **Модульный рефакторинг `populate_course` (#9):** методы вынесены в `local_mcp\external\populate\{module_processor,book_helper,quiz_helper}` (`SUPPORTED_MODS` в `module_processor`), публичный WS-контракт `local_mcp_populate_course` не изменён.
- **Разбиение `external_test.php` (#9):** монолитный тест-файл разделён на 5 логических файлов (`populate_course_test.php`, `quiz_test.php`, `content_test.php`, `course_query_test.php`, `category_test.php`); набор тестов и их имена сохранены.
- **Оптимизация `find_or_create_category` (#9):** вместо полной выгрузки `course_categories` — точечные выборки (`find_category_row_exact()` по SQL `name = ?` / `parent = ?`) с fallback по `collation_key()`; добавлены негативные PHPUnit-покрытия (`importerror_emptyxml`, `noquestions`, `categoryemptyname`, отказ доступа, `unsupportedfile`, `filetoolarge`).
- **Негативные pytest (#9):** `MoodleHTTPError.status_code`, изолированный `populate_course` на `httpx.MockTransport`, негатив `shortanswer` без `fraction == 100`, границы/дубликаты `idnumber` на Python-слое.

### Изменено (версии)
- PHP-плагин `local_mcp`: `$plugin->version = 2026121601`, `$plugin->release = '0.7.0'`.
- Python MCP-сервер: версия `0.7.0` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).

## [0.6.0] - 2026-12-15

Минорный релиз: санитайзер плейсхолдеров и HTML в генерации вопросов, защита от случайного усечения теста при `replace`, единая нормализация `mod_url` и приоритет человекочитаемых ошибок WS.

### Добавлено
- **Санитайзер в `generate_quiz_xml`:** плейсхолдеры `<...>`, `&` и безопасное подмножество HTML-тегов экранируются/фильтруются при сборке Moodle XML (`quiz_builder.sanitize_html()`); `validate_quiz_xml` дополнительно предупреждает о неэкранированных угловых скобках.
- **Защита от усечения теста (`allow_shrink`, #43):** `populate_course` и `build_or_update_course` получили флаг `allow_shrink` (по умолчанию `false`); в режиме `replace` уменьшение числа вопросов теста блокируется исключением `quizshrinkblocked` с количеством вопросов и подсказкой `allow_shrink`.
- **Единая нормализация `mod_url`:** `content_helper::normalize_external_url()` применяется одинаково в `get_course_structure` и `get_module_content` — пустые/плейсхолдерные URL (`http://` / `https://`) трактуются как отсутствие ссылки.

### Исправлено
- **Текст ошибок Moodle WS в `moodle_client.py` (#44):** при разборе ошибки предпочитается человекочитаемое поле `message`, а имя PHP-класса `exception` используется только как fallback.
- **Безопасный парсинг XML в `import_xml.php`:** загрузка DOM выполняется с флагом `LIBXML_NONET` (запрет сетевых обращений при обработке внешних сущностей).

### Изменено (версии)
- PHP-плагин `local_mcp`: `$plugin->version = 2026121501`, `$plugin->release = '0.6.0'`.
- Python MCP-сервер: версия `0.6.0` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).

## [v0.5.0] — 2026-12-15

Минорный релиз: поддержка модуля `url` (`mod_url`), управление видимостью секций и модулей, транспорт `streamable-http` и удалённая передача файлов ресурсов.

### Добавлено
- **Модуль `url` (`mod_url`) в `populate_course`:** создание и обновление ссылок (`externalurl`, `display` 0..6, `visible`); пустой `externalurl` даёт warning `populateurlrequired`; нормализация пустого URL в `http://` учитывается при чтении.
- **Поле `url` и `visible` (int 0/1) в структуре курса (`get_course_structure`):** секции и модули отдают `visible`; модули `url` дополнительно отдают `url` через `get_module_external_url()`.
- **Per-module `visible` (0|1) и `UrlModule` в Python-схеме:** `CourseSchema` поддерживает `visible` у секций и каждого модуля (дефолт 1) и тип `url` с валидацией схемы `http`/`https` (`externalurl`, `display` 0..6); сериализация `externalurl` и `visible` в `populate_course`.
- **Транспорт `streamable-http`:** конфигурация через CLI/env (`MCP_TRANSPORT`, `MCP_HOST`, `MCP_PORT`, `MCP_PATH`, `MCP_MAX_REQUEST_BODY_SIZE`).
- **Удалённая передача файла ресурса (`upload_course_resource`):** `file_content_base64` + `filename` (декодирование в память, проверка Path Traversal и лимита 15 МБ до сетевых вызовов).

### Изменено
- **Декомпозиция `server.py`:** курсовые impl-инструменты вынесены в `course_tools.py`, общие хелперы — в `_shared.py` (без циклического импорта).
- **Единый `collation_key()` в `content_helper`:** коллационная эквивалентность `shortname`/категорий (`PAD SPACE`, регистр, NBSP/ZWSP/BOM) и корректный перенос категории при `ensure_course`.

### Исправлено
- **Канонизация пробелов в именах категорий (#41):** `collation_key()` схлопывает повторяющиеся/крайние пробелы, `find_or_create_category::canonical_name()` канонизирует имя до поиска и до создания категории — `" qa  wiki stage "` больше не дублирует `"QA Wiki Stage"`.
- **Чтение `mod_url` в `get_course_materials` (#42):** добавлен `case 'url'` + `read_external_url()` (только `externalurl`, без `intro`); плейсхолдер `http://`/`https://` трактуется как отсутствие URL (warning `urlmissing`).
- **Права `upload_draft_file` (#32):** `moodle/user:manageownfiles` проверяется в контексте пользователя (`context_user::instance($USER->id)`), а не `context_system`.
- **Коллационный паритет shortname/категорий и переноса (#31, W2, W3):** поиск категорий и `shortname` ведётся по коллационно-эквивалентному ключу без `LIKE`.

### Изменено (версии)
- PHP-плагин `local_mcp`: `$plugin->version = 2026121500`, `$plugin->release = '0.5.0'`.
- Python MCP-сервер: версия `0.5.0` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).

## [v0.4.3] — 2026-12-13

Патч-релиз совместимости с MySQL 8.4, закрывающий #33 и #34.

### Исправлено
- **Дубль категории при разном регистре (#33):** `find_or_create_category::execute()` выполняет двухпроходный поиск по `course_categories` — сначала точное совпадение имени, затем совпадение по ключу `category_name_key()` (`core_text::strtolower` + `trim` + NBSP→пробел), воспроизводящему эквивалентность коллации `utf8mb4_unicode_ci` (регистр, `PAD SPACE`, `U+00A0`); пунктуация и внутренние пробелы остаются значимыми.
- **Максимум теста при обновлении (#34):** `create_quiz::update_quiz()` применяет `$maxgrade` через `grade_calculator::update_quiz_maximum_grade()`, так как `quiz_update_instance()` сохраняет старое значение `grade`; обновляются `quiz.grade`, `grade_items.grademax` и выполняется рескейл попыток.

### Изменено
- PHP-плагин `local_mcp`: `$plugin->version = 2026121301`, `$plugin->release = '0.4.3'`.
- Python MCP-сервер: версия `0.4.3` (`pyproject.toml`, `moodle_mcp.__version__`).

## [v0.4.2] — 2026-12-13

Патч-релиз стабилизации под MySQL 8.4, закрывающий #21–#25.

### Исправлено
- **Диагностика `truefalse` (#21):** `validate_quiz_xml` предупреждает, если тексты ответов `truefalse` не равны строго `true`/`false` — иначе Moodle определяет правильный ответ по порядку, а не по `fraction`.
- **Оценка `resource` (#22):** `char_count_estimate` для `mod_resource` считается по длине извлечённого текста (`mb_strlen`), а не по байтам файла; при ошибке извлечения — `0`.
- **HTTP-диагностика (#23/#24):** редиректы 301/302/303/307/308 диагностируются как несовпадение `MOODLE_URL` с `$CFG->wwwroot`; 403 — как вероятный `enablewebservices=0`; явные сообщения для 401/403/404/5xx до парсинга JSON; тело ответа санитизируется (HTML→текст ≤200 символов, маскировка токена).
- **Идемпотентный `replace` (#25):** quiz обновляется in-place с учётом `visible` и не обнуляет слоты при пустом `questionids`; `label` матчится по хешу содержимого и сохраняет `cmid` при неизменном тексте.

### Изменено
- PHP-плагин `local_mcp`: `$plugin->version = 2026121300`, `$plugin->release = '0.4.2'`.
- Python MCP-сервер: версия `0.4.2` (`pyproject.toml`, `moodle_mcp.__version__`).

## [v0.4.1] — 2026-12-12

Хотфикс-релиз, закрывающий #12–#17.

### Исправлено
- **Детерминированный конструктор тестов без LM Studio (#17):** `generate_quiz_xml` собирает Moodle XML детерминированно (`build_quiz_xml`), а `validate_quiz_xml` выполняет структурную и семантическую валидацию (связка `fraction` ↔ `feedback` у `truefalse`, отсутствие инвертированного feedback, CJK-иероглифы рядом с кириллицей/латиницей) — зависимость от LM Studio (`LMSTUDIO_URL`/`LMSTUDIO_MODEL`) удалена.
- **Сериализация `bool`-параметров WS (#14):** параметры `dryrun` (`cleanup_empty_sections`) и `remove_empty_sections` сериализуются в `1`/`0` для REST-вызова Moodle.
- **Автосоздание недостающих секций (#13):** при явном `sectionnum >= 1` в схеме `build_or_update_course` недостающие секции создаются автоматически (весь диапазон `range(1, max(1, sectionnum))`, т.к. `course_create_sections_if_missing()` вставляет секцию в конец и только затем перемещает).
- **`mode="replace"` и дублирование импорта (#12):** quiz-модуль больше не удаляется при `mode="replace"`; локале-зависимый `gradepass` снимается перед `update_moduleinfo()`; при дублировании импорта вопросы повторно привязываются к тесту; `warnings` из WS пробрасываются в ответы MCP-инструментов.
- **Чтение контента теста (#15):** сохраняются пробелы в названиях вопросов; варианты `truefalse` выводятся с маркером `[✓]` у правильного ответа.
- **Отсутствующие `cm_ids` (#16):** `get_course_materials` обрабатывает `cm_ids`, которых нет в курсе, через `warnings` без падения с `success=false`.

### Изменено
- PHP-плагин `local_mcp`: `$plugin->version = 2026121200`, `$plugin->release = '0.4.1'`.
- Python MCP-сервер: версия `0.4.1` (`pyproject.toml`, `moodle_mcp.__version__`).

## [v0.4.0] — 2026-12-11

### Добавлено
- Загрузка ресурса-файла (`upload_course_resource`): локальный файл (≤ 15 МБ) загружается в draft-зону пользователя (WS `local_mcp_upload_draft_file`) и создаёт/обновляет модуль `resource` (`display` 0..6).
- Поиск курсов (`find_courses`): поиск по подстроке `shortname`/`fullname` с фильтром по категории и лимитом 1..100.
- Очистка пустых секций (`cleanup_empty_sections`): удаление видимых секций без модулей (`dry_run=true` — только отчёт); флаг схемы `remove_empty_sections` в `build_or_update_course`.

### Изменено
- PHP-плагин `local_mcp`: `$plugin->version = 2026121106`, `$plugin->release = '0.4.0'`.