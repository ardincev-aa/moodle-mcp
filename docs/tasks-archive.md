# Архив завершённых шагов `TASKS.md`

Сюда переносятся выполненные (`[x]`) шаги при перезаписи `TASKS.md` (`/plan-tasks`), чтобы прогресс не терялся (`.clinerules/db-and-workflow.md` §15). Формат: дата → краткий итог шага (без кусков кода).

<!-- append-only: новые записи сверху -->

## 2026-12-28 → Согласовать контракт валидации Moodle XML в PHP и Python (#79)

- **Шаг 1 (Docs, [CLOUD]):** В `docs/API.md` §1.2 и §2.1 зафиксирован структурный контракт: корень `quiz`, без namespace/префикса, `<question>` только прямые дети; PHP `invalidxml`/`noquestions`; Python `quizvalidationfailed`. Каталог `tests/fixtures/quiz_xml/` (валидные и отказные XML + README).
- **Шаг 2 (PHP, [CLOUD]):** `quiz_xml_structure::validate()` после `LIBXML_NONET` и до поиска курса; `import_xml::execute()` отклоняет неверную структуру с `invalidxml`. Сигнатура WS не менялась.
- **Шаг 3 (PHP):** PHPUnit читает общие фикстуры; invalid → `success=false`; valid импортируются. Регресс `emptyxml`, битый XML, category-only сохранён.
- **Шаг 4 (Python, [CLOUD]):** `validate_quiz_xml()` принимает только корень `quiz` без `{uri}`/префикса; вопросы считаются среди прямых детей; `root.iter("question")` для структуры не используется. Семантика truefalse/shortanswer/CJK сохранена.
- **Шаг 5 (Python):** pytest на тех же фикстурах `tests/fixtures/quiz_xml/`; существующие семантические тесты не ослаблялись.
- **Шаг 6 (Docs, [CLOUD]):** `docs/ARCHITECTURE.md` согласован с контрактом; PHPUnit на PostgreSQL и MySQL 8.4; live smoke `valid_two_questions.xml` на обеих СУБД.
- **Релиз v0.12.1:** версии `2026122800`/`0.12.1` (`version.php`, `pyproject.toml`, `__init__.py`, `uv.lock`); CHANGELOG `[0.12.1]`; `TASKS.md` очищен.
- **Гейты релиза:** PHPUnit `local_mcp_testsuite` — `OK (173 tests, 1146 assertions)` (PostgreSQL 17.12 dev и MySQL 8.4.13 staging); `phpcs --standard=moodle` (`version.php`) — 0 ошибок; `php -l` — без ошибок; Python — `ruff` All checks passed, `mypy` Success (9 files), `pytest` 227 passed, `uv lock --check` OK, `check_versions.py` OK (0.12.1).

## 2026-12-28 → Перенос инструментов структурной проверки из Workspace Rules

- **Шаг 1 (Docs, [CLOUD]):** Снят исходный baseline: три штатных запуска завершились с кодом 0; stdout, stderr и коды выхода сохранены раздельно.
- **Шаг 2 (Python CLI):** `list_methods.py` перенесён в `tools/structural-check/`; изменён только путь в примере запуска, вывод самопроверки совпал с исходным.
- **Шаг 3 (PHP CLI):** `list_methods.php` перенесён в `tools/structural-check/`; изменены только пути в двух примерах запуска, вывод самопроверки совпал с исходным.
- **Шаг 4 (Docs):** В `.gitignore` добавлено исключение `*.py[cod]`; проверено, что артефакты и кэш игнорируются, а сами раннеры — нет.
- **Шаг 5 (CI):** В `.github/workflows/ci.yml` добавлен путь `tools/structural-check/**` в фильтры `push` и `pull_request`.
- **Шаг 6 (Docs):** `.clinerules/db-and-workflow.md` и `/review-diff` переключены на новый путь; все три штатные команды структурной проверки завершились с кодом 0.
- **Шаг 7 (Docs, [CLOUD]):** Во всех трёх сценариях stdout, stderr и коды выхода до и после переноса совпали побайтово; на диске остались четыре правила и восемь workflow. Интерфейс Cline и фактически приложенный контекст не проверялись.

## 2026-12-19 → v0.10.3: security-патч по 6 находкам внешнего аудита

- **Шаг 1 (PHP):** #1 — `role_manager::validate_iprestriction()` стал `public static` (разбор через `preg_split('/[\s,;]+/', ...)`, каждый entry через `is_valid_subnet_spec()`/`cleanremoteaddr()`, пустой вход → `''`, некорректный → `invalid_parameter_exception`); `setup.php` — `PARAM_RAW`, try/catch → error-notice без вызова `ensure_service_user()`, поле формы экранируется; lang `setupiprestrictioninvalid`.
- **Шаг 2 (PHP):** #2 — `content_helper::extract_pdf_text()`: temp `.txt` в `make_request_directory()`, гарантированная очистка `@unlink()` в `finally`.
- **Шаг 3 (PHP):** #3 — `role_manager::ensure_service_user()`: событие `\core\event\webservice_token_created` (`objectid`, `relateduserid`, `other['auto']=false`, без snapshot) при создании/ротации токена; `setup.php` — `data-confirm` на `rotatetoken`, lang `setupconfirmrotate`.
- **Шаг 4 (PHP):** #6a — PHPUnit: `test_validate_iprestriction_rejects_xss_payloads`, `test_ensure_service_user_triggers_token_created_event`, `test_extract_pdf_text_uses_request_directory_and_cleans_up`; убран избыточный `context` в `webservice_token_created::create()`.
- **Шаг 5 (Docs, [CLOUD]):** #6b — версия `2026121901`/`0.10.3`; CHANGELOG `[0.10.3]`, `docs/OPERATIONS.md` §4 (безопасный выпуск/ротация токена + аудит события), новый `docs/SECURITY.md`, ссылки в README.
- **Шаг 6 (Docs, [CLOUD]):** #6c — архив v0.10.3 (запись v0.10.2 уже была, дублей нет), сброс `NOTES.md` к шаблону, промоушен API-фактов (`webservice_token_created`, `make_request_directory`, `cleanremoteaddr`/`address_in_subnet`) в `.clinerules/moodle-api-notes.md`.
- **Гейты:** PHPUnit dev (PostgreSQL 17.12) — `OK (142 tests, 926 assertions)`; staging (MySQL 8.4.13, после `upgrade.php`+`phpunit/cli/init.php`) — `OK (142 tests, 926 assertions)`; Python — `ruff` All checks passed, `pytest` 202 passed.

## 2026-12-19 → v0.10.2: патч-релиз по issues #56–#63

- **Шаг 0 (Python):** pin `mcp[cli]>=2.3,<2.5` (`pyproject.toml`), версионно-независимый тест схемы тула (`type`/`$ref`).
- **Шаг 1 (#59, Python):** `MoodleClient._failure_from_warnings()` — `message`/`warningcode` из первого словаря `warnings[]` в `MoodleApiError`.
- **Шаг 2 (#60, Python):** `quiz_xml._check_shortanswer()` — warning о пустом `<feedback>` у варианта ответа `shortanswer`.
- **Шаг 3 (#57/#61/#62, Python):** `UpdateModuleSchema` — все поля кроме `cmid` опциональны; payload из `model_fields_set`, явный `""` очищает `intro`/`content`.
- **Шаг 4 (#56, Python):** `_build_materials_text()` обрезает первый блок по остатку `max_chars` (`[TRUNCATED: ...]`), обновляет `modules[i]`/корневой `truncated`.
- **Шаг 5 (#58, Python):** `CourseSchema.check_unique_idnumbers()` — дубль непустого `idnumber` → `ValidationError` → `ToolFailure`.
- **Шаг 6 (#57/#61/#62, PHP):** `update_module` WS — `VALUE_DEFAULT, null` у опциональных полей, `module_updater` пробрасывает `null` без кастов.
- **Шаг 7 (#57/#61/#62, PHP):** `module_processor::update_module()` — `null` → из БД, `""` → очистить; `set_coursemodule_visible(..., false)` при изменении `visible`.
- **Шаг 8 (#63, PHP):** `populate_course::resolve_and_prepare_section()` — учёт `summary` в условии обновления, пустой `summary` очищает поле; тест `test_populate_course_section_summary_updated_and_cleared()`.
- **Шаг 9 (#58, PHP):** `populate_course::collect_duplicate_idnumber_positions()` — дубли `idnumber` внутри payload пропускаются с warning `populateidnumberdup`; тест `test_populate_course_duplicate_idnumber_in_payload_skipped()`.
- **Шаг 10 (Docs):** `docs/API.md` (#56/#57/#58/#60/#61/#62/#63 + pin `mcp[cli]>=2.3,<2.5`), `CHANGELOG.md` (v0.10.2), `.clinerules/moodle-api-notes.md` (сигнатура `update_module` с `null`, семантика `summary`/дублей `idnumber`).
- **Шаг 11 (Docs/верификация):** PHPUnit `local_mcp_testsuite` на PostgreSQL 17.12 (dev) и MySQL 8.4 (staging) — `OK (135 tests, 906 assertions)`; ручная REST-сверка на `localhost:8081` не выполнялась — эквивалентные сценарии закрыты PHPUnit-тестами `test_update_omitted_visible_keeps_current_state()` и `test_update_null_intro_keeps_and_empty_intro_clears()`; `ruff check` — All checks passed, `pytest` — 202 passed.
- **Гейты:** `phpcs --standard=moodle` по изменённым файлам — 0 нарушений; `php -l` по всем `*.php` плагина — без ошибок.

## 2026-12-17 → v0.9.0: автонастройка роли `mcp_service`, CLI и UI-мастер (#50)

- **Шаг 1 (PHP):** `classes/setup/role_manager.php` — константы, `get_required_capabilities()` (34 capability), `ensure_role()`, `enable_webservices_and_rest()`.
- **Шаг 2 (PHP):** `role_manager::ensure_service_user()` (пользователь, роль, авторизация в сервисе `mcp`, постоянный токен, ротация) и `run_diagnostics()` (5 проверок).
- **Шаг 3 (PHP):** `db/install.php` (создаёт роль), `db/upgrade.php` (`upgrade_plugin_savepoint(true, 2026121700, 'local', 'mcp')`), `version.php` → `2026121700` / `0.9.0`.
- **Шаг 4 (PHP):** CLI `cli/setup_service_user.php` (`--check`, `--rotate-token`, `--iprestriction`, `--validuntil`, `--help`) + тонкая обёртка `staging/setup_service_user.php`.
- **Шаг 5 (PHP):** `settings.php` (`admin_externalpage` → `/local/mcp/setup.php`) + 10 lang-ключей (алфавитно).
- **Шаг 6 (PHP):** UI-страница `setup.php` (5 диагностических проверок, действия `syncrole`/`provision` с `sesskey`, токен в баннере однократно).
- **Шаг 7 (PHP):** PHPUnit `tests/setup_test.php` (5 тестов: роль/34 capability, веб-сервисы, пользователь+токен, ротация токена, диагностика).
- **Шаг 8 (Docs, [CLOUD]):** `docs/DEPLOYMENT.md` §3.2 (3 способа настройки), README v0.9.0, `moodle-api-notes.md` (≤120 строк), архив.
- **Гейты:** `phpcs --standard=moodle public/local/mcp` → 0/0; `vendor/bin/phpunit --testsuite local_mcp_testsuite` → `OK (120 tests, 830 assertions)`.

## 2026-12-17 → Гигиена phpcs 0/0, NIT и финализация v0.8.0 (#48)

- **Шаг 1 (PHP):** `lang/en/local_mcp.php` — файловый docblock + алфавитная сортировка ключей.
- **Шаг 2 (PHP):** `content_helper.php` — `error_log`→`debugging(...,DEBUG_DEVELOPER)`, CASE-блоки, комменты, NIT 4 (перенос `require_once`).
- **Шаг 3 (PHP):** `create_quiz.php` — error_log, docblock/@param, комменты.
- **Шаг 4 (PHP):** `import_xml.php` — error_log, docblock, длинные строки, NIT 5 (`$catnode->parentNode->removeChild`).
- **Шаг 5 (PHP):** `populate_course.php` — error_log, docblock/@param, комменты.
- **Шаг 6 (PHP, [CLOUD]):** малые external-файлы (`ensure_course`/`find_or_create_category`/`delete_empty_sections`/`upload_draft_file`) — error_log, docblock, MOODLE_INTERNAL.
- **Шаг 7 (PHP, [CLOUD]):** warning-only файлы + NIT 1 (`include_system`) + NIT 3 (событие `chapter_created` в `book_helper::add_book_chapters`).
- **Шаг 8 (Python):** `ruff format` в `mcp-server/`.
- **Шаг 9 (Docs, [CLOUD]):** DEPLOYMENT/moodle-api-notes/README/ARCHITECTURE/CHANGELOG.
- **Гейты:** `phpcs --standard=moodle public/local/mcp` → 0/0; PHPUnit `local_mcp_testsuite`; `ruff check`/`pytest`.

## 2026-12-16 → Релиз v0.8.0 (версии, MySQL 8.4 staging, документация)

- **Версии:** PHP-плагин `local_mcp` — `version.php = 2026121602`, `release = '0.8.0'`; Python MCP-сервер — `0.8.0` (`pyproject.toml`, `uv.lock`, `moodle_mcp.__version__`).
- **Документация:** `CHANGELOG.md` — секция `[0.8.0] - 2026-12-16` (закрывает #11, #38, #29); README/ARCHITECTURE/DEPLOYMENT и `docker-compose.mcp.yml` обновлены на v0.8.0; `moodle-api-notes.md` — 120 строк.
- **Гейты:** dev (PostgreSQL 17) PHPUnit `local_mcp_testsuite` → `OK (114 tests, 789 assertions)`; staging (MySQL 8.4.13) → `OK (114 tests, 789 assertions)`; Python — `ruff` All checks passed, `pytest` 166 passed.
- **Упаковка:** `git archive` плагина (32 элемента, префикс `mcp/`) — без мусорных/нетрекинговых файлов.

## 2026-12-16 → v0.8.0 Этап 3 — поддержка модуля заданий mod_assign (#29)

- **Шаги 1–2 (Python):** `AssignModule` в `course_schema.py` (`type="assign"`, `name`, `intro`, `idnumber`, `duedate`, `allowsubmissionsfromdate`, `grade` > 0, `submissiontypes`, `visible`) + ветка `section_to_payload()`; `moodle_client.populate_course()` шлёт `duedate`/`allowsubmissionsfromdate`/`grade`/`submissiontypes`.
- **Шаг 3 (PHP, [CLOUD]):** новый `populate/assign_helper.php` (`apply_module_fields()`: сроки, `grade` через `round()` в int — колонка `assign.grade` bigint, дефолты формы assign, флаги `assignsubmission_<type>_enabled`); `module_processor::SUPPORTED_MODS` += `assign`, `build_module_info()` `case 'assign'`, вызовы в `create_module()`/`update_module()`; `populate_course::execute_parameters()` += 4 поля и `|assign` в описании `modname`.
- **Шаг 4 (PHP):** `get_course_structure::evaluate_module_content_support()` `case 'assign'`; `get_module_content` `case 'assign'` + `read_assign()` (макс. балл, сроки, типы сдачи через `assign_plugin_config` с `sql_compare_text('value')`, очищенный `intro`).
- **Шаг 5 (PHP):** PHPUnit — `test_populate_course_create_assign` (grade 75.5 → 76), `..._update_assign_by_idnumber_keeps_cmid`, `..._update_assign_by_name_keeps_cmid`, `test_get_module_content_assign` (`content_test.php`).
- **Шаг 6 (Python):** pytest — валидация `AssignModule`, `section_to_payload()` assign, сериализация полей в `populate_course`.
- **Шаг 7 (Docs):** README/ARCHITECTURE (assign в списках, пример схемы, поля WS, `AssignModule`), CHANGELOG `[0.8.0] — Добавлено`, `moodle-api-notes.md` — раздел «Модуль `assign`» (≤120 строк).
- **Гейты:** PHPUnit `local_mcp_testsuite` → `OK (113 tests, 785 assertions)`; `ruff` ок; `pytest` → 166 passed; `phpcs --standard=moodle` — 0 ошибок на новых файлах, легаси-предупреждения не на изменённых строках.

## 2026-12-16 → v0.9.0 Этап 1 — безопасность/валидация (#46) и API/права (#47)

- **Шаг 1 (PHP, [CLOUD]):** `$params = validate_parameters()` в `ensure_course`/`find_or_create_category`/`import_xml`/`create_quiz`; `ensure_course::execute()` пробрасывает `\required_capability_exception` до `catch (\moodle_exception)`.
- **Шаг 2 (PHP):** `populate_course::MAX_SECTION_NUM=200` (warning `populatesectionnotfound`); `resolve_and_prepare_section()` guard при `sectionnum===0`; `delete_leftover_modules()` `catch (\Throwable)` + `debugging`.
- **Шаг 3 (PHP, [CLOUD]):** убран двойной `format_string` в `get_course_structure`/`get_module_content` (`cm_info::get_formatted_name()` уже экранирует); `create_quiz::update_quiz()` — `validate_context` + отброшен неиспользуемый `$moduleinfo`.
- **Шаг 4 (PHP):** PHPUnit W2/W3/W4 (имя с `&`, граница `sectionnum`, rethrow capability) в `course_query_test.php`/`content_test.php`/`populate_course_test.php`.
- **Шаг 5 (Python):** `course_tools.py` — очистка `/` в `categoryname`, пред-полётное чтение ресурсов, очистка `\n`/`\r` перед base64.
- **Шаг 6 (Python, [CLOUD]):** `sectionnum` bounds (`le=200`), пагинация `_resolve_course_id()` по `has_more`, `max_chars` cap 200000, `QuizValidationResult` + единый `errorcode=quizvalidationfailed`; 7 новых pytest.
- **Шаг 7 (Docs):** `moodle-api-notes.md` — исключение прямого SQL в `load_existing_question_names()` (≤120 строк).
- **Гейты:** PHPUnit `local_mcp_testsuite` → `OK (109 tests, 769 assertions)`; `ruff` ок; `pytest` → 163 passed.


## 2026-12-16 → Этап 1 v0.8.0 — SQL-фильтрация и пагинация find_courses (#11, #38)

- **Шаг 1 (PHP):** `find_courses::execute()` — SQL-фильтрация (`id <> SITEID`, `categoryid`, `sql_like`+`sql_compare_text(c...,255)` по shortname/fullname, `visible=1` без глобального `moodle/course:viewhiddencourses`), `offset`/`limit` (clamp 1..200, default 50), `total`/`has_more` в `execute_returns()`/`failure()`; описание WS в `db/services.php:72`.
- **Шаг 2 (PHP):** PHPUnit `course_query_test.php` — обновлены позиционные вызовы; новые тесты: `test_find_courses_pagination_offset_and_total()`, `test_find_courses_total_excludes_hidden_for_student()`, `test_find_courses_like_escapes_wildcards()`; clamp max 100→200.
- **Шаг 3 (PHP, верификация):** `EXPLAIN ANALYZE` на PostgreSQL 17 (индекс `mdl_course_cat_ix` для категории; seq scan для ведущего `%` LIKE) — зафиксировано в `NOTES.md`.
- **Шаг 4 (Python):** `moodle_client.FindCoursesResult` (+`total`/`has_more`), `MoodleClient.find_courses(query, category_id, offset, limit)`, `_find_courses_impl()` (валидация limit 1..200, offset>=0), tool `find_courses`; `_shared.py` не менялся.
- **Шаг 5 (Python):** pytest — обновлены `test_find_courses_success`/`moodle_api_error`/`tool_forwards_args` под новый порядок аргументов.
- **Шаг 6 (Docs, [CLOUD]):** README/CHANGELOG (v0.8.0)/ARCHITECTURE/moodle-api-notes (раздел «Поиск курсов», RAG-пробел по `lib/dml/moodle_database.php`).

## 2026-12-16 → Этап 3 релиза v0.7.0 — shortanswer, закрытие #8/#9, модульный рефакторинг

- **Шаг 1 (Python):** `quiz_builder.py` — тип `shortanswer`: `ShortAnswerSpec` (`text`, `fraction`, `feedback`), union-ответы `QuizAnswerSpec | ShortAnswerSpec | str`, поле `usecase` в `QuizQuestionSpec`, `_render_shortanswer_answers()` (`<usecase>0|1</usecase>`, ≥ 1 ответ с `fraction == 100`); pytest на генерацию, usecase/fraction, отсутствие 100-fraction и wildcard/дефисы.
- **Шаг 2 (Python):** `quiz_xml.py` — структурная проверка `shortanswer`: константы `SHORTANSWER_TYPE`/`SHORTANSWER_CORRECT_FRACTION`, `_check_shortanswer()` (обязательный `<usecase>` 0|1, непустой ответ с `fraction="100"`); pytest ok/missing-usecase/no-100-fraction.
- **Шаг 3 (Python, #8):** `course_schema.py::sanitize_html_fragment()` (`nh3.clean()` по whitelist) + вызов в `server.py::_create_quiz_impl()` для `intro`; `import_quiz_xml` не затронут; тест `test_create_quiz_sanitizes_intro`.
- **Шаг 4 (Python, #9):** `Field(default_factory=list)` в 4 моделях (`BookModule.chapters`, `QuizModule.question_ids`, `CourseSectionSchema.modules`, `CourseSchema.sections`); негативные pytest (`MoodleHTTPError.status_code`, изолированный `populate_course`, границы `idnumber`).
- **Шаг 5 (PHP, [CLOUD], #9):** `populate_course.php` — методы вынесены в `local_mcp\external\populate\{module_processor,book_helper,quiz_helper}`, публичный WS-контракт и warning-коды сохранены; `list_methods.py` сверен.
- **Шаг 6 (PHP, [CLOUD], #9):** `external_test.php` разбит на 5 файлов (`populate_course_test.php`, `quiz_test.php`, `content_test.php`, `course_query_test.php`, `category_test.php`); состав и имена тестов сохранены.
- **Шаг 7 (PHP, #9):** `find_or_create_category::execute()` — точечные выборки `find_category_row_exact()` + fallback `find_category_row_by_key()` по `collation_key()`; негативные PHPUnit (`importerror_emptyxml`, `noquestions`, `categoryemptyname`, отказ доступа, `unsupportedfile`, `filetoolarge`).
- **Гейты:** `php -l` по всем `*.php` плагина без ошибок; `phpcs --standard=moodle` — 0 ошибок в новых файлах (в `populate/*` 2 warning `MoodleInternalNotNeeded`), без новых ошибок на изменённых строках legacy-файлов; PHPUnit `local_mcp_testsuite` → `OK (100 tests, 724 assertions)`; `ruff check .` → All checks passed; `pytest` → green.

## 2026-12-15 → Этап 2 релиза v0.7.0 — идемпотентность по course_modules.idnumber + фильтрация qbank

- **Шаг 1 (PHP):** `get_course_structure` — параметр `include_system` (по умолчанию системный `qbank` скрыт), поля `idnumber`/`is_system` на модуле; тест `test_get_course_structure_hides_qbank_by_default()`.
- **Шаг 2 (PHP):** `populate_course` — параметр `idnumber` модуля, helper `apply_idnumber()` (лимит 100 символов → warning `populateidnumbertoolong`); тест `test_populate_course_idnumber_persisted()`.
- **Шаг 3 (PHP, [CLOUD]):** `populate_course` — двухступенчатый матчинг по `idnumber` + перенос между секциями (`moveto_module`), `populateidnumberdup` при дубликатах; тесты `test_populate_course_idnumber_rename_preserves_cmid()`, `test_populate_course_idnumber_moves_across_sections()`.
- **Шаг 4 (Python):** `course_schema.py` — `idnumber: str | None` во всех 6 моделях + проброс в `section_to_payload()`; pytest валидация длины и сериализация.
- **Шаг 5 (Python):** `moodle_client.py` + `server.py` — `include_system` в `get_course_structure`/`list_course_materials`, `idnumber` в payload `populate_course`, `ModuleMeta.idnumber`/`is_system`; pytest.
- **Гейты:** PHPUnit `local_mcp_testsuite` → `OK (91 tests, 684 assertions)`; `ruff check .` ок; `pytest` → 136 passed.

## 2026-12-15 → Этап 1 релиза v0.7.0 (#7, #6, #10, #35) — PHP-баги и техдолг

- **Шаг 1 (Docs):** `.tools/moodle-rag/indexer.py` — `TARGET_PATHS` расширен (`mod/book/classes/event`, `mod/book/edit.php`, `mod/book/delete.php`), индекс пересобран (2265 чанков).
- **Шаг 2 (#7, PHP):** `populate_course::resolve_and_prepare_section()` — `'visible' => $visible` (убран `$issectionnew ? 1 :`); тест `test_populate_course_section_visible_zero_applied()`.
- **Шаг 3 (#6, PHP):** `populate_course::sync_book_chapters()` — чистка filearea `mod_book/chapter` + события `chapter_deleted`/`chapter_created`, ручной bump revision не добавляется; тест `test_populate_course_book_replace_syncs_chapters_and_events()`.
- **Шаг 4 (#10, PHP):** `find_courses::execute()` — `categoryname` через `format_string(..., true)`; тест расширен.
- **Шаг 5 (#10, PHP):** `get_course_structure::execute()` — `idnumber` курса через `format_string(..., true, ['context' => $context])`; тест `test_get_course_structure_basic()` расширен.
- **Шаг 6 (#35, PHP):** `version.php` — file docblock + `defined('MOODLE_INTERNAL') || die();`, `phpcs --standard=moodle` → 0 ошибок.
- **Гейты:** `phpcs --standard=moodle` — новых ошибок на затронутых строках нет; PHPUnit `local_mcp_testsuite` → `OK (87 tests, 656 assertions)`.

## 2026-12-15 → Этап 1 релиза v0.6.0 — экранирование угловых скобок + защита от усечения теста

- **Шаг 1 (Python):** `quiz_builder.py` — `ALLOWED_HTML_TAGS`, `sanitize_html()` (экранирование голого `&` и тегов вне whitelist) с применением к `questiontext`/ответам/feedback в `_render_answers()`/`_render_truefalse_answers()`/`_render_question()`; `name` не трогается.
- **Шаг 2 (Python):** `quiz_xml.py` — `_check_unescaped_tags()`: некритичное warning о `<...>` вне `ALLOWED_HTML_TAGS` в `<text>` вне `<name>` (обход стеком, без `iterancestors()`).
- **Шаг 3 (PHP):** `create_quiz::update_quiz()` — гейт усечения: отказ `moodle_exception('quizshrinkblocked')` при уменьшении числа слотов без `allow_shrink`; lang-строка `quizshrinkblocked`.
- **Шаг 4 (PHP):** `populate_course` — параметр `allow_shrink` (PARAM_BOOL, default false) в `execute_parameters()`, проброс через `execute()`/`process_module()`/`update_module()`/`update_quiz_module()`; `quizshrinkblocked` перевыбрасывается наружу в двух местах.
- **Шаг 5 (PHP):** PHPUnit — 3 теста: shrink blocked / shrink allowed с флагом / `mode=append` сохраняет слоты; хелперы `create_question_ids()` и `build_quiz_sections()`.
- **Шаг 6 (Python):** `allow_shrink` в `MoodleClient.populate_course()`, `_build_or_update_course_impl()` и MCP-инструменте `build_or_update_course` (payload `allow_shrink` как `1`/`0` через `normalize_ws_bool()`).
- **Шаг 7 (Python):** pytest — сериализация `allow_shrink=1/0`, передача `mode`, прямой вызов `MoodleClient.populate_course`.
- **Гейты:** `ruff check .` → All checks passed; `pytest` → 131 passed; PHPUnit (PostgreSQL 17) → `OK (84 tests, 627 assertions)`.

## 2026-12-15 → Этап 3 (финальный) релиза v0.5.0 — mod_url и управление видимостью visible

- **Шаг 1 (PHP):** `populate_course` — модуль `url` (`mod_url`): `SUPPORTED_MODS` += `url`, поле `externalurl` в структуре, ветки `create_module()`/`update_module()`/`build_module_info()` (`case 'url'`), lang-строки `populateerror_urlrequired` и обновлённый `populateerror_unsupportedmod`.
- **Шаг 2 (PHP):** `get_course_structure` — `visible` возвращается как `int` (0|1) у секций и модулей; поле `url` (`get_module_external_url()`) — `url.externalurl` для `mod_url`, `''` у прочих.
- **Шаг 3 (PHP):** PHPUnit — создание/обновление `url` в replace-режиме (сохранение `cmid`, `externalurl`/`display`/`visible`), валидация непустого `externalurl`, `visible` секции/модуля, возврат `url`/`visible` в `get_course_structure`.
- **Шаг 4 (Python):** `course_schema.py` — `UrlModule` (валидация `externalurl` http/https + `display` 0..6), per-module `visible` во всех схемах, `section_to_payload()`.
- **Шаг 5 (Python):** `moodle_client.py` — `ModuleMeta.visible`/`Section.visible` → `int`, поле `url`, сериализация `externalurl`/`display` в `populate_course()`.
- **Шаг 6 (Python):** pytest — `UrlModule` в схеме, отклонение невалидного URL, `section_to_payload`, сериализация `externalurl`/`visible`, форматирование `get_course_structure`.
- **Шаг 7 (Docs):** docstring `list_course_materials`/`build_or_update_course` (server.py), `docs/ARCHITECTURE.md`, `README.md` — `visible`/`url`/`UrlModule`.
- **Гейты:** PHPUnit dev (PostgreSQL 17) и staging (MySQL 8.4) — `OK (81 tests, 604 assertions)`; `ruff check .` → All checks passed; `pytest` → 123 passed.

## 2026-12-14 → Этап 2 релиза v0.5.0 (streamable-http, удалённая передача файлов)

- **Шаг 1 (Python):** транспорт `streamable-http` — `TransportConfig`/`parse_transport_args()` (argparse + env `MCP_TRANSPORT`/`MCP_HOST`/`MCP_PORT`/`MCP_PATH`/`MCP_MAX_REQUEST_BODY_SIZE`), `main()` пробрасывает kwargs; `DEFAULT_STREAMABLE_HTTP_BODY_SIZE = 26_214_400` (25 МиБ, т.к. дефолт SDK 4 МиБ не пропустит файл 15 МБ в base64).
- **Шаг 2 (Python):** `upload_course_resource` — удалённая передача `file_content_base64`+`filename` (строго XOR с `file_path`), `_decode_resource_content()` (Path Traversal, строгий base64, лимит 15 МБ), `_prepare_resource_source()`, `_failure(..., errorcode=...)`; декодированный `bytes` идут в `client.upload_draft_file()` без temp-файла.
- **Шаг 3 (Python):** pytest — `parse_transport_args` (дефолты/env/CLI-override/неизвестный транспорт).
- **Шаг 4 (Python):** pytest — удалённая передача (успех, оба/ни одного источника, невалидный base64, Path Traversal, >15 МБ) через `httpx.MockTransport`.
- **Шаг 5 (Docs):** README (подраздел «Транспорт MCP-сервера» + upload_course_resource), `docs/ARCHITECTURE.md` (транспорт, tool #10), `mcp-server/.env.example` (5 переменных).
- **Гейты:** `cd mcp-server && uv run ruff check .` → All checks passed; `uv run pytest` → 118 passed.


## 2026-12-14 → Этап 1 релиза v0.5.0 (#31, #32, W2, W3, W5, W6)

- **Шаг 1 (#32, PHP):** `upload_draft_file::execute()` — гейт `moodle/user:manageownfiles` переведён на `context_user::instance($USER->id)` (capability объявлена на CONTEXT_USER); `validate_context` оставлен на `context_system` (гейт токена). Тест `test_upload_draft_file_non_admin_user()`.
- **Шаг 2 (PHP):** единый ключ коллации `content_helper::collation_key()`; `find_or_create_category::category_name_key()` стал тонкой обёрткой. Тест `test_find_or_create_category_collation_equivalence()`.
- **Шаг 3 (W3, PHP):** `import_xml::find_existing_category_id()` — сравнение имени `top` и сегментов пути через `collation_key()` (NBSP ≡ пробел, паритет регистра MySQL 8.4 / PostgreSQL 17). Тест `test_import_xml_category_nbsp_case_dedup()`.
- **Шаг 4 (W2 + #31, PHP):** `ensure_course` — двухпроходный поиск `shortname` (точное совпадение → коллационное, кандидаты по числовым id, без регистрозависимого SQL) и перенос категории через `move_courses()` + `update_course()` без поля `category`. Тест `test_ensure_course_shortname_collation_parity()` + ассерт пути контекста.
- **Шаг 5 (W5, PHP):** `get_course_structure` больше не извлекает контент ресурсов — новый `estimate_resource_chars()` (txt/md/html — прямой `stored_file::get_content()`, docx/pdf → `0`); `pdftotext` и temp-копии остались только в `get_module_content`. Тест `test_get_course_structure_resource_char_estimate()`.
- **Шаг 6 (W6, PHP):** `populate_course` — удалён ручной bump `book.revision` (двойной: `book_update_instance()` уже бампит), в `add_book_chapters()`/`sync_book_chapters()` добавлен `rebuild_course_cache($courseid, true)`. Тест `test_populate_course_book_replace_bumps_revision()`.
- **Ревью диффа шагов 5–6 (PHP):** исправлена сигнатура `rebuild_course_cache()` в заметках и перенесена в `moodle-api-notes.md`; добавлены пустые строки между методами (`get_course_structure.php`, `tests/external_test.php`); длинные сигнатуры `add_book_chapters()`/`sync_book_chapters()` перенесены по одному параметру на строку — phpcs WARNING 17 → 15, новых не появилось.
- **Гейты:** dev (PostgreSQL 17) и staging (MySQL 8.4) — `OK (71 tests, 541 assertions)` на обеих; `php -l` OK; `phpcs --standard=moodle` — только легаси вне изменённых строк.

## 2026-12-13 → релиз v0.4.3 (#33, #34)

- **Шаг 1 (#33, PHP):** `find_or_create_category::execute()` — двухпроходный поиск категорий (точное совпадение имени → ключ `category_name_key()`); хелпер `category_name_key()` = `core_text::strtolower(trim(str_replace(NBSP, ' ', $name)))`.
- **Шаг 2 (#33, PHP):** PHPUnit `test_find_or_create_category_collation_equivalence()` — регистр, `PAD SPACE`, `U+00A0` эквивалентны, пунктуация и внутренние пробелы значимы.
- **Шаг 3 (#34, PHP):** `create_quiz::update_quiz()` — применение `$maxgrade` через `\mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->update_quiz_maximum_grade()` после `recompute_quiz_sumgrades()`.
- **Шаг 4 (#34, PHP):** PHPUnit `test_populate_course_quiz_replace_applies_maxgrade()` — `quiz.grade` и `grade_items.grademax` следуют `maxgrade` в режиме `replace`, `cmid` сохраняется.
- **Шаг 5 (Docs):** `moodle-api-notes.md` — коллационные факты MySQL 8.4 и `update_quiz_maximum_grade`; `NOTES.md` сброшен к шаблону.
- **Релиз v0.4.3 (Docs):** версии `2026121301`/`0.4.3` (`version.php`, `pyproject.toml`, `__init__.py`, `uv.lock`), CHANGELOG/README/ARCHITECTURE; гейты dev (PostgreSQL 17) и staging (MySQL 8.4) — `OK (67 tests, 508 assertions)` оба; Python — `ruff` ок, `pytest` 108 passed.
- **W1 (Docs, коммит 3e59741):** команды запуска PHPUnit в `AGENTS.md`, `.clinerules/db-and-workflow.md` §4 и воркфлоу приведены к `--testsuite local_mcp_testsuite` (dev и staging).

## 2026-12-17 → патч-релиз v0.9.1 (#51, #52, #53)

- **Шаг 1 (Python):** `_read_resource_file()` — относительный `file_path` резолвится от `RESOURCE_ROOT`; обход каталога (`..`) → `resourcerootdenied`.
- **Шаг 2 (Python):** docstring `build_or_update_course` — уточнена семантика `mode="replace"` (удаляет модули и из непереданных секций с `section > 0`).
- **Шаг 3 (PHP):** `populate_course::delete_modules_in_untouched_sections()` — replace удаляет модули из существующих непереданных секций, секция 0 нетронута.
- **Шаг 4 (PHP):** замена `course_delete_module()`/`moveto_module()` на `\core_courseformat\local\cmactions` (`delete()`, `move_end_section()`) с гейтом `class_exists` и fallback.
- **Шаг 5 (PHP):** `role_manager::ensure_service_user()` — гейт `method_exists(\core\user::class,'create_user')` с fallback на `user_create_user()`.
- **Шаг 6 (PHP):** `setup.php` — единый контейнер баннера токена через `\core\notification::warning()`.
- **Шаг 7 (PHP):** `quiz_test.php` — `assertDebuggingCalled()` в 3 негативных тестах (0 Notices).
- **Шаг 8 (Docs):** бамп v0.9.1 (`2026121701`), CHANGELOG/README/ARCHITECTURE, `moodle-api-notes.md`.

## 2026-12-18 → патч-релиз v0.9.2 (аудит v0.9.1)

- Аудит-хардненинг: `validate_context(system)` до поиска курса/категории во всех WS; `try/catch` вокруг `get_fast_modinfo()` (`*_readfailed`); ретрайз `required_capability_exception` в `module_processor::create_module()`; локализация UI `setup.php` (строки `setup*` в `lang/en`); PHPUnit-страж схемы `book_chapters`; Python — `courseid > 0`, NUL-санитайзер XML, `ResourceModule.type` без дефолта, `anyio`/`uvicorn` в зависимостях. Версия `2026121800`/`0.9.2`.

## 2026-12-18 → релиз v0.10.0 (update_module + #54/#55)

- **Шаг 1 (PHP):** `classes/local/module_updater.php` — `update(int $cmid, array $params, array &$warnings)`; `apply_idnumber()`; делегирует в `module_processor::update_module(..., allowshrink=false)`.
- **Шаг 2 (PHP):** WS `classes/external/update_module.php` (`local_mcp_update_module`) + регистрация в `db/services.php` (сервис `mcp`); lang-ключи `updatemoderror_unsupported`/`updatemodnotfound`.
- **Шаг 3 (PHP):** PHPUnit `tests/update_module_test.php` (9 тестов).
- **Шаг 4 (Python):** `MoodleClient.update_module()` (`WS_FUNCTION_UPDATE_MODULE`, `UpdateModuleResult`); `course_tools.py` — `UpdateModuleSchema` + `_update_module_impl()`; `server.py` — `@mcp.tool() update_module` + docstring-отсылка в `build_or_update_course`.
- **Шаг 5 (Python):** pytest `tests/test_update_module.py` (15 функций / 18 кейсов); `test_server_registers_eleven_tools`.
- **Шаг 6 (PHP):** `setup.php` — вёрстка формы `action=provision` на Bootstrap-сетке (#55) + бейджи `setupstatus*` (#54); `lang/ru/local_mcp.php` (все ключи en).
- **Шаг 7 (Docs):** версии `2026121801`/`0.10.0` (version.php, pyproject.toml, `__init__.py`, uv.lock, docker-compose.mcp.yml); CHANGELOG `[0.10.0]`, README/ARCHITECTURE/DEPLOYMENT; `moodle-api-notes.md` (120 строк) — секция update_module.
- **Гейты:** PHPUnit `local_mcp_testsuite` — `OK (131 tests, 882 assertions)` (dev PostgreSQL 17.12); `phpcs --standard=moodle public/local/mcp` — 0/0; Python — `ruff` All checks passed, `pytest` 190 passed, `uv lock --check` OK.

## 2026-12-20 → релиз v0.11.0 (#56/#59/#60/#61, CI/CD, декомпозиция, релизная гигиена)

- **Шаг 1 (PHP):** #61 — `module_processor::update_module()` читает текущий контент `page` из `$data->content` (string), а не `$data->page['text']`.
- **Шаг 2 (PHP):** `update_module_test.php` +3 теста сохранения `content`/`intro` у `page` и `externalurl` у `url` при частичном обновлении.
- **Шаг 3 (Python):** `test_update_module.py` +2 теста payload (`model_fields_set`: пустые опциональные поля не отправляются); верифицированы регрессы #56/#59/#60.
- **Шаг 4 (Docs/ops):** пересборка контейнера `moodle-mcp` на staging и smoke 4 кейсов (#56/#59/#60/#61) — зелёные.
- **Шаг 5 (CI):** `.github/workflows/ci.yml` — джобы `python`, `php-static`, `phpunit-mysql` (MySQL 8.4).
- **Шаг 6 (CI):** гейт `ci-gate` в `release-artifacts.yml` (`needs: [ci-gate]`, `permissions.actions: read`).
- **Шаг 7 (PHP):** `update_module_test.php` +3 пограничных теста `page` (отсутствует / `null` / `""`).
- **Шаг 8 (Python):** `test_moodle_mcp.py` разбит на `test_quiz.py`, `test_import.py`, `test_materials.py`, `test_courses.py`, `test_transport.py` + `tests/helpers.py`.
- **Шаг 9 (PHP):** `populate_course.php` (1266→652 строки) — оркестрация вынесена в `classes/external/populate/course_populator.php`; `list_methods.py` до/после совпадает.
- **Шаг 10 (Python):** `mypy` в dev-зависимостях + `[tool.mypy]`; compat-импорт `MCPServer`/`FastMCP` вынесен в `src/moodle_mcp/_compat.py`.
- **Шаг 11 (Docs/Docker):** пиннинг версий (`ghcr.io/astral-sh/uv` по digest, Composer 2.11.4 + SHA256, `moodle-cs:3.10.0`) и `HEALTHCHECK` в `mcp-server/Dockerfile`.
- **Шаг 12 (Docs/release):** `.github/scripts/check_versions.py`, генерация release notes из `CHANGELOG.md`, сверка версий в `ci-gate`.
- **Доп. фиксы:** `set_coursemodule_visible()` получает clamped `visible` (0..1); `mod/book:read` в `role_manager` и гейте просмотра книги (`get_course_structure`/`get_module_content`).

## 2026-12-20 → релиз v0.11.1 (restrictedusers, backfill-тесты, #64/#65)

- **Шаг 1 (PHP):** `db/services.php` — `restrictedusers => 1`; `db/upgrade.php` — savepoint `2026122001` (`set_field('external_services','restrictedusers',1,['shortname'=>'mcp'])`).
- **Шаг 2 (PHP):** `populate_course_test.php` — тест clamp `visible` (5→1, −1→0) перед `set_coursemodule_visible()`.
- **Шаг 3 (PHP):** `content_test.php` + `course_query_test.php` — тесты гейта `mod/book:read` (warning `cmhidden` / скрытие модуля) для `get_module_content` и `get_course_structure`.
- **Шаг 4 (Docs/release):** `version.php` release `0.11.1`; `pyproject.toml`/`uv.lock`/`__init__.py` — `0.11.1`; CHANGELOG `[0.11.1]`; запись в `docs/tasks-archive.md`.
- **#64 (PHP+Python):** `summary` опционален (`VALUE_DEFAULT, null`) в `populate_course`; `resolve_and_prepare_section(?string $summary, ...)` не передаёт `summary` при `null`; Python-клиент шлёт `summary` только если он не `None`; тесты PHPUnit + pytest.
- **#65 (PHP):** `db/upgrade.php` — `role_manager::ensure_role()` вызывается безусловно в конце `xmldb_local_mcp_upgrade()` (убрана привязка к `$oldversion < 2026121700`), savepoint `2026122002`; `version.php` — `$plugin->version = 2026122002`; `setup_test.php` — тест восстановления удалённой роли `mcp_service` (35 capability).
- **#66/#67/#68 (PHP UI `setup.php`):** адаптивность (`table-responsive`, `text-break`, `flex-wrap`, `mw-100`), `role_capabilities.extra` в `run_diagnostics()`, форма `action=syncrole` с `data-confirmation="modal"`/`data-confirmation-content` (`setupconfirmsyncrole`), lang-строки en/ru; тесты `test_ensure_role_removes_extra_capabilities_when_forced`, `test_setup_page_renders_syncrole_confirmation`, `test_run_diagnostics_reports_extra_capabilities`.
- **Гейты:** PHPUnit `local_mcp_testsuite` — `OK (158 tests, 1005 assertions)` (PostgreSQL 17.12 dev и MySQL 8.4.13 staging); `phpcs --standard=moodle public/local/mcp` — 0 ошибок; `php -l` по всему плагину — без ошибок; Python — `ruff`/`mypy`/`pytest` (206 passed)/`uv lock --check`; `check_versions.py` — OK (0.11.1).

## 2026-12-20 → релиз v0.12.0 (#69: сохранение HTML-вёрстки, `@@PLUGINFILE@@`, `raw_html`)

- **Шаг 1 (Python):** `course_schema.py` — расширен whitelist санитайзера (`img`, `div/span/figure/figcaption`, `table/th/td`, `sup/sub/s/u/small/mark/dl/dt/dd/kbd/samp`, атрибуты `img`/`a`/`table`/`th`/`td`); `ContentFormat = Literal["markdown", "html"]`, `render_content()`; поле `content_format` у `PageModule`/`LabelModule`/`BookChapterSchema`; `section_to_payload()` использует `render_content()`. `course_tools.py` — `UpdateModuleSchema.content_format`, `_update_module_impl()` рендерит `content`/`chapters[].content` через `render_content()`. Отклонение от плана: `rel` не добавлен в whitelist `a` (конфликт с `nh3` `link_rel`).
- **Шаг 2 (Python):** `moodle_client.get_module_content(..., raw_html=False)` (payload `raw_html` через `normalize_ws_bool`); `server.py` — `_get_course_materials_impl(..., raw_html=False)`, MCP-tool `get_course_materials(..., raw_html=False)`; `_build_materials_text()` при `format == "html"` не режет частично (модуль целиком в `omitted_cmids`).
- **Шаг 3 (PHP):** `content_helper::html_to_safe_fragment(string $html): string` — regex-чистка `<style>`/`<script>`/комментариев/base64 `data:`-URI без `html_to_text()`; тесты в `tests/content_test.php`.
- **Шаг 4 (PHP):** `get_module_content.php` — параметр `raw_html` (PARAM_BOOL, default false; PHP-переменная `$rawhtml` из-за phpcs), `format` `text|markdown|html`, dispatch `page`/`label`/`book` в HTML-режиме (`html_to_safe_fragment`, главы `<h2>`/`<h3>`), `read_book_chapters(\core_course\cm_info $cm, bool $rawhtml = false)`; 5 тестов в `content_test.php`.
- **Шаг 5 (PHP):** `book_helper::sync_book_chapters()` — in-place по `pagenum`: обновление существующих глав (`chapter_updated`), delta-insert (`chapter_created`), delta-delete с очисткой файлов только удаляемых глав (`chapter_deleted`); id глав и `mod_book/chapter/<id>` сохраняются. `module_processor::update_module()` — `introeditor['itemid'] = IGNORE_FILE_MERGE` (иначе `update_moduleinfo()` вытирал `mod_<name>/intro`). 3 теста в `update_module_test.php`; обновлён `test_populate_course_book_replace_syncs_chapters_and_events` под in-place семантику.
- **Шаг 6 (Docs):** версии `2026122003`/`0.12.0` (`version.php`, `pyproject.toml`, `__init__.py`, `uv.lock`); CHANGELOG `[0.12.0]`; `docs/API.md` (raw_html, `format=html`, `content_format`, in-place главы, `IGNORE_FILE_MERGE`); `.clinerules/moodle-orchestrator.md`; `moodle-api-notes.md` (промоушен фактов, ≤120 строк); `NOTES.md` сброшен.
- **Гейты:** PHPUnit `local_mcp_testsuite` — `OK (170 tests, 1073 assertions)` (PostgreSQL 17.12 dev и MySQL 8.4.13 staging); `phpcs --standard=moodle` по изменённым файлам — 0 ошибок; `php -l` — без ошибок; Python — `ruff` All checks passed, `mypy` Success (9 files), `pytest` 216 passed, `uv lock --check` OK, `check_versions.py` OK (0.12.0). `TASKS.md` очищен.
