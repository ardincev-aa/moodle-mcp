# Moodle 5.1+ Internal API Reference (для `local_mcp`)

> Только подтверждённые тестами факты. Якоря ядра — `путь/файл.php:Class::method` / `:function_name()` (без номеров строк: дрейфуют между версиями).

## Каркас плагина
- `version.php`: `component=local_mcp`, `version=2026121701`, `requires=2025100600` (Moodle 5.1+), `maturity=MATURITY_ALPHA`, `release='0.9.1'`.
- `db/services.php`: функция в `$functions` (+опц. сервис в `$services`); ключи `classname`/`methodname`/`description`/`type('write')`/`ajax(false)`; `capabilities` — список через запятую, `external_api::validate_context()` требует его **целиком** (И). Разные права у веток (`ensure_course`: create/update/changecategory) → `''`, `require_capability` в `execute()` под ветку.
- External API: `namespace local_mcp\external;`, база `core_external\external_api`; три статики `execute_parameters()` / `execute(...)` / `execute_returns()`.

## Настройка роли `mcp_service` (`role_manager`, v0.9.0)
- Ядро: `create_role($name,$shortname,$desc,$archetype=''): int` (`lib/accesslib.php:1303`); `set_role_contextlevels($roleid,array $lvl): void` (`:3602`); `assign_capability($cap,$perm,$roleid,$ctxid,$overwrite=false,array $hints=[]): bool` (`:1411`, кидает `coding_exception` если cap не в БД → `get_capability_info()` до); `role_assign($roleid,$userid,$contextid,$component='',$itemid=0,$tm=''): int` (`:1579`); `external_generate_token($type,$serviceorid,$userid,$contextorid,$validuntil=0,$iprestriction=''): string` (`lib/externallib.php:62`); `EXTERNAL_TOKEN_PERMANENT`; modern `\core_external\util::generate_token(...)` (`lib/external/classes/util.php:193`).
- Кэш роли `assign_capability()` НЕ чистит: прод — `accesslib_clear_all_caches(true)`; PHPUnit — `accesslib_clear_all_caches_for_unit_testing()` (`:203`, кидает вне `PHPUNIT_TEST`). `CONTEXT_SYSTEM`/`CONTEXT_COURSECAT`/`CONTEXT_COURSE` — define-константы → массив уровней не в `class const`, а в приватном статическом методе. PHPUnit 11: `expectException` несовместим с бросающим `debugging()` — оборачивать вызов в `try/catch` + `fail()`, затем `assertDebuggingCalled()` после блока.
- WS/UI (RAG-пробелы): `webservice::get_ws_authorised_user($sid,$uid)`/`add_ws_authorised_user($user)` (`externalserviceid`,`userid`; `webservice/lib.php`); `\core\user::create_user(\stdClass $u, bool $upd=true, bool $trig=true): int` (`lib/classes/user.php`, @since 5.3 — замена `user_create_user()` deprecated 5.3, `lib/deprecatedlib.php`; гейт `method_exists(\core\user::class,'create_user')`, fallback `user_create_user($u,false,false)`); `admin_externalpage($name,$heading,$url,$cap)` в `$ADMIN->add('localplugins',…)` + `admin_externalpage_setup()` (`lib/adminlib.php`). Shortname сервиса плагина — `mcp` (не `local_mcp`).
- `upgrade_plugin_savepoint($result,$version,$type,$plugin)` в 5.1 — 4 аргумента обязательны (`(true, 2026121700, 'local', 'mcp')`; 3 → `ArgumentCountError`). `user_create_user()` валидирует `lang` (`core_user::validate()`) → невалидный для сайта язык даёт `debugging()` (notice в PHPUnit) → проверять `get_string_manager()->get_list_of_translations()`. phpcs moodle: `db/install.php`/`db/upgrade.php` с `defined('MOODLE_INTERNAL')` → `// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalNotNeeded` (отдельной строкой, не после `{`); CLI с условным `require config.php` → `// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState` … `phpcs:enable`.

## Импорт вопросов (`qformat_xml`)
- Без прямого SQL в `mdl_question*`; только `qformat_xml` (require_once — §1.1 db-and-workflow.md).
- Банк вопросов 5.0+ привязан к `mod_qbank`/контексту курса: до `importprocess()` получить категорию `question_get_default_category($context->id, true)`. Временный файл: `make_request_directory()`+`file_put_contents()` → `setFilename()` → `importpreprocess()`/`importprocess()`/`importpostprocess()`.
- Символы: `question/format.php:qformat_default`, `question/format/xml/format.php:qformat_xml`, `lib/questionlib.php:question_get_default_category`.

## Структура курса (`local_mcp_get_course_structure`)
- `read`; capability не декларируется, в `execute()` — `moodle/course:view`/`is_enrolled()`; аргументы `courseid` и `include_system` (bool, `false` скрывает модули `qbank`); секция 0 — всегда.
- Данные: `get_course()` + `get_fast_modinfo()` + `get_section_info_all()`; имя пустой секции — `get_section_name()`.
- Модуль: пропуск при `!$cm->uservisible`; `has_capability('mod/<name>:view')` только если capability зарегистрирована (`get_capability_info`), у `label` её нет. `supported`/`char_count_estimate` — эвристика без чтения тел: `page/label/book/quiz` — длина HTML/слотов, `resource` — `estimate_resource_chars()` (txt/md/html через `stored_file::get_content()`, docx/pdf→0; >`MAX_RESOURCE_FILE_BYTES`→0). `pdftotext`/temp — только в `get_module_content` (#22).
- `visible` (int 0/1) у секции и модуля; `url` (string) у `mod_url` — `get_module_external_url(cm_info)` (`''` не для url, иначе `$DB->get_field('url','externalurl',['id'=>$cm->instance])`).

## Поиск курсов (`local_mcp_find_courses`)
- `read`, capability нет: `validate_context(context_system::instance())` (токен) → SQL-фильтрация через DML API (`get_records_sql`/`count_records_sql`), кросс-БД без `LIKE` в PHP.
- Аргументы: `query` (PARAM_TEXT, `''`=все), `categoryid` (PARAM_INT, 0=все), `offset` (PARAM_INT, 0), `limit` (PARAM_INT, 50, clamp 1..200). `SITEID` исключён (`c.id <> :siteid`); фильтр по категории (`c.category = :categoryid` при `categoryid > 0`); поиск по подстроке через `$DB->sql_like($DB->sql_compare_text('c.shortname', 255), :search1, false)` + то же для `c.fullname` с `search1/search2 = '%' . sql_like_escape($search) . '%'`; без `moodle/course:viewhiddencourses` — `c.visible = 1`; `ORDER BY c.fullname ASC, c.id ASC`; `total` = `count_records_sql`, `has_more` = `($offset + count($courses)) < $total`.
- Формат course-строки без изменений: `id`, `shortname` сырой, `fullname` через `format_string(...,true)`, `categoryid`, `categoryname` через `format_string(...,true)`, `visible` bool.
- `format_string($text, true, ['context' => $context])` экранирует `&`→`&amp;` и угловые скобки (`<`/`>`); кавычки не трогает (entity-энкодинг только для `<`/`>`).
- **RAG-пробел:** `lib/dml/moodle_database.php` (`sql_like`, `sql_compare_text`, `sql_like_escape`, `get_records_sql`, `count_records_sql`) не входит в `TARGET_PATHS` — сигнатуры сверяются вручную (см. TASKS.md Шаг 6).

## Материалы курса (`local_mcp_get_module_content`)
- Аргументы `courseid` + `cmids[]` (индексный синтаксис REST). На `cmid`: `content`, `format` (text|markdown), `truncated` (PHP отдаёт полный текст; батч-обрезка — только MCP-сервер), помодульные warnings. Dispatch: `page`/`label`→чищеный HTML; `book`→Markdown (`##`/`###`); `resource`→`content_helper::extract_resource_text()`.

## Файлы ресурсов (`content_helper`)
- `.docx/.pdf` — только temp-копия `$file->copy_content_to_temp()` (`lib/filestorage/stored_file.php:stored_file::copy_content_to_temp()`), потом `@unlink`; к хранилищу напрямую не обращаться. `.txt/.md` — как есть; `.html` — `html_to_clean_text()` поверх `html_to_text()`. `.docx` — `ZipArchive`+`DOMDocument` (`word/document.xml`, `w:p`/`w:t`), без composer. `.pdf` — `pdftotext` (poppler-utils, кастомный Dockerfile); `is_pdftotext_available()`, >15 МБ — код `filetoolarge`.

## Тест (`mod_quiz`)
- Сумма баллов: только `\mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades()` (не deprecated `quiz_update_sumgrades()`; неймспейс `\mod_quiz\`).
- `quiz_update_instance()` (mod/quiz/lib.php) держит `$quiz->grade`: `$data->grade` через `update_moduleinfo()` отбрасывается. Максимум — только `grade_calculator::update_quiz_maximum_grade()` (обновляет `quiz.grade`, рескейлит `quiz_grades`/`quiz_feedback`, зовёт `quiz_grade_item_update()`; no-op при `abs(delta)<ALMOST_ZERO`) (#34).
- После пересчёта — `quiz_grade_item_update($quiz)` с `$quiz->cmid = $cmid`.
- `quiz_add_quiz_question($qid,$quiz)` (5.1): `false` только если вопрос уже есть; успех — `null` (void), проверять `!== false`.
- `quiz_slots` в Moodle 5.1 НЕ имеет колонки `questionid` (колонка — `questionbankentryid`): `get_records('quiz_slots', ..., 'id, questionid')` бросает `dml_read_exception`; порядок вопросов читать через `quiz_settings::create($quizid)->get_structure()->get_slots()` (`->questionid`).
- В `$moduleinfo` для `add_moduleinfo()` обязательно `'cmidnumber' => ''` (иначе Warning из course/modlib.php). `warningcode` в `external_warnings()` — `PARAM_ALPHANUM`: без `_` в кодах.

## Наполнение (`local_mcp_populate_course`)
- `create_module()`: `require_capability('mod/'.$modtype.':addinstance', context_course)` для label/page/book/quiz/url (add_moduleinfo не проверяет); `process_module()` пробрасывает `required_capability_exception` (не «DB error»).
- Матчинг `replace` — ключ `mb_strtolower(modname).'|'.mb_strtolower(trim(name))` одинаково в `index_existing_modules()` и `process_module()`.
- Сигнатура: `execute(int $courseid, string $mode='replace', array $sections=[], bool $allow_shrink=false)`; `sections=[['sectionnum'=>1,'modules'=>[...]]]`; ответ чистить `external_api::clean_returnvalue(X::execute_returns(),...)`.
- Защита от усечения теста (#43): в `replace` уменьшение числа вопросов quiz при `allow_shrink=false` бросает `\moodle_exception` с `errorcode='quizshrinkblocked'` (текст содержит старое/новое число и `allow_shrink`); `process_module()` ретрайзит его до внешнего `catch (\Throwable)` (§74).
- `idnumber` модуля (шаг 2 v0.7.0): параметр `idnumber` (PARAM_RAW_TRIMMED, default ''); `apply_idnumber()` в `process_module()` обеих веток (updated/created cmid) — пустое значение не затирает, `\core_text::strlen()>100` → warning `populateidnumbertoolong`; `set_coursemodule_idnumber($cmid, $idnumber)` доступна через `require_once(course/modlib.php)` (тот сам тянет `course/lib.php`).
- Матчинг по `idnumber` (v0.7.0): `cm_info::$idnumber` (`course/classes/cm_info.php`) — `@property-read string`. Перемещение/удаление модулей: `course_delete_module()`/`moveto_module()` deprecated 5.2 → `\core_courseformat\local\cmactions` (`course/format/classes/local/cmactions.php`, RAG-пробел): `new cmactions(\stdClass $course)`; `delete(int $cmid, bool $async=false): void`; `move_end_section(int $cmid, int $targetsectionid): bool`; `move_before(int $cmid, int $beforecmid): bool`. Гейт `class_exists(\core_courseformat\local\cmactions::class)`, fallback — legacy-функции (Moodle 5.1).

## Книга (`mod_book`) и кэш курса
- `book_update_instance()` (mod/book/lib.php) сам инкрементит `book.revision` (из update_moduleinfo→update_module): ручной bump даёт двойной revision.
- `rebuild_course_cache(int $courseid=0, bool $clearonly=false, bool $partialrebuild=false): void` (lib/modinfolib.php): app+static кэши; 2-й аргумент `true` — только очистка.
- `book_preload_chapters()` (mod/book/locallib.php) читает БД напрямую (MUC-кэша глав нет) — нужна инвалидация `core/coursemodinfo`; `book_get_coursemodule_info()` в 5.1 отсутствует. Публичного API для добавления глав в 5.1 нет: `book_helper` пишет/чистит `book_chapters` напрямую (`$DB->insert_record`/`delete_records`) + ручные события `chapter_created`/`chapter_deleted` — риск при изменении схемы `mod_book`.

## Ресурс (`mod_resource`, `local_mcp_upload_draft_file`)
- `add_moduleinfo()` передаёт `$moduleinfo` целиком в `resource_add_instance()`: display/files/printintro/popupwidth/popupheight — до вызова.
- `resource_set_display_options()` (mod/resource/lib.php): при `RESOURCELIB_DISPLAY_POPUP` нужны popupwidth/height (иначе Warning). `resource_set_mainfile()` (mod/resource/locallib.php): `files=0` — файл не трогает; `file_save_draft_area_files()` только при `draftitemid!=0`.
- `resource_update_instance()` сам `revision++`; `insert_record('resource',...)` отбрасывает лишние свойства (modulename/course) — полный `$moduleinfo` безопасен.
- `set_moduleinfo_defaults()` НЕ задаёт display/files; ветка `default` в `build_module_info()` их не даёт — обязателен явный `case 'resource'` (иначе `display=null` → Warning).
- Draft: файл в filearea `user`/`draft` (приватные, lib/filelib.php); `populate_course` получает `draftitemid`+`display`. Лимит 15 МБ.
- `moodle/user:manageownfiles` (contextlevel CONTEXT_USER): гейт `context_user::instance($USER->id)`, не `context_system`; `validate_context(context_system::instance())` — проверка токена (#32).

## Идемпотентный курс (`local_mcp_ensure_course`)
- `'capabilities'=>''`; в `execute()` — `moodle/course:create` (создание), `:update` (обновление), `:changecategory` (фактический перенос).
- Перенос — только `move_courses([$courseid],$categoryid)` (course/lib.php:move_courses): пишет category/sortorder, `context_course::instance()->update_moved()`, триггерит `course_updated`. `update_course()` (course/lib.php:update_course) переносит лишь `category` — путь контекста остаётся. После переноса перечитать запись перед `update_course()` (не затереть sortorder).
- `find_course_by_shortname()`: двухпроходный — точное `trim()`, затем `content_helper::collation_key()`; кандидаты по числовым id (SITEID вне), без `get_record(['shortname'=>...])` (PostgreSQL регистрозависим, MySQL нет).

## Пустые секции (`local_mcp_delete_empty_sections`)
- `execute(int $courseid, bool $dryrun=false)`: `validate_context(context_system)` → `get_course()` → `require_capability('moodle/course:update', context_course)`. Возврат `{success, courseid, deletedcount, sections[{section,name}], warnings}`.
- Кандидат: `get_fast_modinfo()`→`get_section_info_all()`, `visible!=0`, номер>0, без `cm_info`; сортировка по возрастанию; секция 0 и скрытые не трогать.
- `course_delete_section($course,$sectionno,false)`: `false` (уже удалена/не найдена) — не ошибка. warning-коды: `deleteerrorcoursenotfound`/`deleteerrordb`/`deleteerroraccessdenied`.

## Секции в `populate_course` (Issue #13)
- `course_create_sections_if_missing($course,$numbers)` НЕ создаёт точные номера: `formatactions::section::create_from_object()` (course/format/classes/local/sectionactions.php) вставляет в конец (`$lastsection+1`), затем `move_section_to()`. На 1 секции 0: `range(1,3)`→1,2,3; одиночный `3`→только 1.
- Гарантия точного номера — `range(1, max(1,$sectionnum))`; после создания перечитать `course_sections` через `$DB->get_records()`.
- Внешний `catch (\Throwable)` в `process_module()` перехватывает `required_capability_exception` из вложенных try — ретрайз ПЕРЕД ним (иначе `populatedb`-failure).
- `course_update_section($courseorid, $section, $data)` → `formatactions::section($courseorid)->update($sectioninfo, $data)` (`course/format/classes/local/sectionactions.php`, в т.ч. `transfer_visibility_to_cms()`); `visible` из `$sectiondata` сохраняется и для вновь созданной секции.

## Фикстуры секций PHPUnit (course/lib.php)
- `course_create_sections_if_missing($course,$numbers)`: 2-й аргумент — **список**; скаляр `3` создаёт только секцию 3. Для 1–3 — `[1,2,3]`.
- `course_delete_section()` **перенумеровывает** остальные — не ассертить номер `section`; проверять `$DB->get_record('course_modules',['id'=>$cmid])->section > 0`; `create_course(['numsections'=>0])` — только секция 0, дефолтный `create_course()` — 1–5.

## Вопросы теста (`get_module_content`, `mod_quiz`)
- `\question_bank::load_question()` → объект `question_definition` (не stdClass): нет `options->answers` (ленивая `load_question_options()`). Ответы — публичный `$question->answers[]` (`question_answer`: `->answer`, `->fraction`). Фолбэк: `options->answers` не массив → `$question->answers ?? null`.
- `qtype_truefalse`: варианты не в `question_definition->answers`; только `trueanswerid`/`falseanswerid`/`rightanswer`. Строки — `$DB->get_records_list('question_answers','id',[$trueanswerid,$falseanswerid])`; fraction по `rightanswer` (1→true=100%, иначе false=100%). Тексты `truefalse` в XML — строго `true`/`false` (trim/lower), иначе Moodle угадывает по порядку; `validate_quiz_xml` (Python) — warning, не ошибка (#21).
- `strip_tags()` склеивает слова (`Термин<br>определение`→`Терминопределение`): теги→пробел, `html_entity_decode(ENT_QUOTES|ENT_HTML5)`, NBSP/ZWSP→пробел, `preg_replace('/\s+/u',' ',…)`.
- 4.0+: поля `question.category` нет — категория `question_bank_entries.questioncategoryid`, связь `question_versions.questionbankentryid`. После `set_field('question','name',…)` в PHPUnit — `\question_bank::notify_question_edited($qid)`.

## Дедупликация импорта (`local_mcp_import_xml`)
- `load_existing_question_names()` → map `normalisedname=>questionid` (`ORDER BY q.id DESC` — новейший). `$reuseids` (ID пропущенных дублей) **мержится в `questionids`** в полном и частичном сценарии (иначе quiz с 0 слотами, sumgrades=0).
- Прямой SQL (`question_bank_entries`/`question_versions`/`question`) здесь **намеренный** (исключение из §1.1): штатный `question_bank::get_finder()->get_questions_from_categories()` (`question/engine/bank.php:632`) возвращает только `questionid => questionid` (без имён) и лишь статус `QUESTION_STATUS_READY`; API с map «нормализованное имя → questionid» включая HIDDEN в ядре 5.1 нет. Сырой SQL остаётся (READY+HIDDEN, `ORDER BY q.id DESC`).

## Локале-зависимый `gradepass` (PHP)
- `get_moduleinfo_data()` кладёт `gradepass` через `format_float()` — на ru-локали `"0,00"`; `edit_module_post_actions()` сравнивает `"0,00" != 0` (PHP8) и пишет строку в `grade_items.gradepass` → PostgreSQL `invalid input syntax for type numeric: "0,00"`. Фикс: перед `update_moduleinfo()` снять `gradepass` и `gradepass_<itemname>` (суффикс ПОСЛЕ имени, `grade/classes/component_gradeitems.php:component_gradeitems::get_field_name_for_itemnumber`). Общий хелпер `\local_mcp\content_helper::strip_localised_grade_fields($data)` — зовут `create_quiz` (делегирует) и `module_processor::update_module()` (все типы, вкл. assign).

## REST-сериализация `PARAM_BOOL` (Python-клиент)
- `lib/external/classes/external_api.php:external_api::validate_parameters()` для PARAM_BOOL принимает только `bool/0/1/'0'/'1'`; `lib/classes/param.php:param::validate_param()` в BOOL-ветке кидает `invalid_parameter_exception` при `$param != $cleaned`; `httpx` кодирует Python-`bool` как `'true'/'false'`. Решение: `moodle_client.py` `normalize_ws_bool()` (bool→1/0) в `_post_ws()` ко всем payload (закрывает `invalidparameter` у `delete_empty_sections`). Ответ-WS при `moodle_exception` содержит `exception` (имя PHP-класса, напр. `core\exception\moodle_exception`), `errorcode` и `message` (человекочитаемый текст lang-строки). Клиент обязан предпочитать `message`; `exception` — только fallback при отсутствии `message` (#44).

## Коллация имён категорий (`course_categories`/`question_categories`)
- MySQL 8.4 (`utf8mb4_unicode_ci`) — регистронезависимо, PostgreSQL 17 — регистрозависимо; PHP `===` всегда регистрозависим. Сравнение — коллационно: `collation_key()` с обеих сторон. MySQL 8.4.13 (`mdl_course_categories.name`=utf8mb4_unicode_ci): эквивалентны регистр, хвостовые пробелы (PAD SPACE), `U+00A0`≡пробел. Значимы пунктуация: `'C'!='C++'`, `'e2e-staging'!='e2e_staging'`, `'a-b'!='a‐b'`(U+2010). Не вырезать `\p{P}`. `collation_key()` (#41): NBSP/ZWSP/BOM→пробел, `preg_replace('/\s+/u',' ')` (двойные/крайние пробелы схлопываются — MySQL PAD SPACE их НЕ игнорирует), затем `core_text::strtolower(trim())`. `'Python 3'!='Python3'` по-прежнему верно (пробел между словами значим).
- `find_or_create_category::canonical_name()`: та же нормализация пробелов, но без lowercase — каноническое имя сохраняется в БД (`core_course_category::create()`); единый ключ — `\local_mcp\content_helper::collation_key(string $name): string` (`category_name_key()` — обёртка).
- `import_xml::find_existing_category_id()`: кандидаты по числовым `contextid`+`parent` (`$DB->get_records`), имя сегмента и top сравнивать `collation_key()` (паритет PAD SPACE) (#W3).
- Ядровый `qformat_default::create_category_path()` (question/format.php) ищет `get_record('question_categories',['name'=>...])` — на PostgreSQL регистрозависимо; дедупликация плагина — первая линия (полный дубл не запускает qformat).

## Модуль `url` (`mod_url`)
- Таблица `url` (mod/url/db/install.xml): `externalurl, display, displayoptions, parameters` — колонки `printintro` НЕТ (хранится в сериализованном `displayoptions`, `a:1:{s:10:"printintro";i:0;}` при display 0/1/2). `url_add_instance()`/`url_update_instance()` (mod/url/lib.php): читают externalurl, display, popupwidth/height (POPUP), printintro (AUTO/EMBED/FRAME); нормализация `url_fix_submitted_url()` (mod/url/locallib.php: trim+html_entity_decode+префикс `http://`). `url_update_instance()`: `$data->id=$data->instance` + `update_record('url',$data)`. PHPUnit: phpcs запрещает `unserialize()`; `find_structured_module(array $result, int $cmid)` — по cmid. Пустой `externalurl` нормализуется в `'http://'` (`url_fix_submitted_url()`, mod/url/locallib.php) — при чтении контента `http://`/`https://` считать пустым (#42); `get_course_materials` для `mod_url` возвращает только `externalurl` без `intro` («URL only»). `module_processor::update_module()` разбирает `page.displayoptions` через `unserialize(..., ['allowed_classes' => false])` (phpcs:ignore) — сырой unserialize сохранённых данных формы, защищён запретом классов.

## Рефакторинг `populate_course` / оптимизация `find_or_create_category` (v0.7.0)
- `populate_course`: методы вынесены в `local_mcp\external\populate\{module_processor,quiz_helper,book_helper,assign_helper}` (`SUPPORTED_MODS` — в `module_processor`), в `populate_course` — тонкие обёртки; тесты разбиты на `tests/{quiz_test,populate_course_test,content_test,course_query_test,category_test}.php` (хелперы продублированы). `find_or_create_category`: `get_records_select('course_categories', 'name = ?' [AND 'parent = ?'], [...], 'sortorder ASC')` → PHP-сверка `trim(name)`/`collation_key()`; fallback `find_category_row_by_key()` (`get_records` по `['parent'=>$id]` или вся таблица). `name` — varchar(255), `=` кросс-БД; **RAG-пробел:** `sql_compare_text` в индексе отсутствует (dml не в `TARGET_PATHS`). `get_module_content` resource warning-коды: `unsupportedfile`, `filetoolarge`, `filemissing`; course-level failure → `contenterroraccessdenied`/`contenterrorcourseinvalid`.

## Модуль `assign` (`mod_assign`)
- `assign_add_instance()`/`assign_update_instance()` (`mod/assign/lib.php`) → `assign::add_instance()/update_instance()` (`mod/assign/locallib.php`); `update_instance()` сам зовёт `assign_grade_item_update()` через `update_gradebook()` — вручную не звать.
- `assign::add_instance()` читает поля формы напрямую → `assign_helper::apply_module_fields()` задаёт дефолты (`sendnotifications`/`sendlatenotifications`/`sendstudentnotifications`, `cutoffdate`, `gradingduedate`, `teamsubmission*`, `blindmarking`, `hidegrader`, `attemptreopenmethod`, `maxattempts`, `marking*`, `activityformat`, `timelimit`, `submissionattachments`).
- Колонка `assign.grade` — `bigint` (целая): дробный `grade` (75.5) даёт `invalid input syntax for type bigint` → `round()`; флаги сдачи — `assignsubmission_<type>_enabled` (через `save_plugin_settings()`), `assign_plugin_config.value` — TEXT → сравнение через `$DB->sql_compare_text('value')`.
