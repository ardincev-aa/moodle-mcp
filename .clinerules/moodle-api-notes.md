# Moodle 5.1+ Internal API Reference (для `local_mcp`)

> Гигиена: только подтверждённые тестами факты. Цель — ≤120 строк; ссылки на ядро — по символу (`путь/файл.php:Class::method`), не по номеру строки (номера дрейфуют между версиями). Ре-якорка существующих ссылок — отдельной задачей (follow-up).

## 1. Структура файлов локального плагина (`moodle-code/public/local/mcp/`)
- `version.php`:
  ```php
  defined('MOODLE_INTERNAL') || die();
  $plugin->component = 'local_mcp';
  $plugin->version   = 2026121200;        // YYYYMMDDXX
  $plugin->requires  = 2025100600;        // Moodle 5.1+ (MOODLE_501_STABLE)
  $plugin->maturity  = MATURITY_ALPHA;
  $plugin->release   = '0.4.1';
  ```
- `lang/en/local_mcp.php`:
  ```php
  defined('MOODLE_INTERNAL') || die();
  $string['pluginname'] = 'MCP Quiz Importer';
  ```
- `db/services.php`:
  Регистрация функции в массиве `$functions` и (опционально) предустановленного сервиса в `$services`.
  Обязательные ключи функции: `classname`, `methodname`, `description`, `type` (`'write'`), `ajax` (`false`); `capabilities` — список через запятую, который `external_api::validate_context()` требует **целиком** (логическое И). Если у веток функции разные права (как у `ensure_course`: create / update / changecategory), поле оставляют пустым (`''`), а `require_capability` вызывают в `execute()` под конкретную ветку.

## 2. External API (`classes/external/import_xml.php`)
- Пространство имён: `namespace local_mcp\external;`
- Базовый класс: `use core_external\external_api;` (в Moodle 4.2+ и 5.x используется `core_external\external_api`, `core_external\external_function_parameters`, `core_external\external_single_structure`, `core_external\external_value`).
- Три обязательных статических метода:
  1. `execute_parameters(): external_function_parameters`
  2. `execute(int $courseid, string $xmlcontent, string $categoryname = ''): array`
  3. `execute_returns(): external_single_structure`

## 3. Импорт вопросов через `qformat_xml` в Moodle 5.1+
- Не писать прямой SQL в таблицы `mdl_question*`.
- Подключение классов импорта:
  ```php
  require_once($CFG->libdir . '/questionlib.php');
  require_once($CFG->dirroot . '/question/format.php');
  require_once($CFG->dirroot . '/question/format/xml/format.php');
  ```
- В Moodle 5.0+ банк вопросов привязан к модулю `mod_qbank` (экземпляру банка вопросов внутри курса) или контексту курса. Перед вызовом `$qformat->importprocess()` необходимо получить/создать категорию вопросов (`question_get_default_category($context->id, true)` или через `core_question\local\bank\question_edit_contexts`).
- Временный XML-файл сохраняется через `make_request_directory()` + `file_put_contents()`, передаётся в `$qformat->setFilename($tmpfile)`, далее `$qformat->importpreprocess()`, `$qformat->importprocess()`, `$qformat->importpostprocess()`.
- При сомнениях в сигнатурах методов ядра сверяйся через `search_moodle_core(query)` (по одной функции/классу); прямое чтение ядра локальной моделью запрещено (§9). Целевые символы: `question/format.php:qformat_default`, `question/format/xml/format.php:qformat_xml`, `lib/questionlib.php:question_get_default_category`.

## Чтение структуры курса (`local_mcp_get_course_structure`)
- Тип сервиса: `read`; capability на уровне функции не декларируется, в `execute()` — `moodle/course:view` либо `is_enrolled()`; аргумент — только `courseid`.
- Источники данных: метаданные курса (`get_course()`), `get_fast_modinfo($course)` + `$modinfo->get_section_info_all()`, модули из `$modinfo->get_cms` / секций; имена секций при пустом `name` — через `get_section_name()`.
- Секция 0 («Общее») включается в ответ всегда.
- Для каждого модуля: пропуск при `!$cm->uservisible`; точечная проверка `has_capability('mod/<modname>:view')` только если capability зарегистрирована (`get_capability_info($cap)`), т.к. у `label` capability нет; `supported` и `char_count_estimate` вычисляются без чтения тяжёлых тел. `char_count_estimate` — эвристика без извлечения: `page/label/book/quiz` — длины HTML/слотов, `resource` — `estimate_resource_chars()` (txt/md/html читаются `stored_file::get_content()` в процессе, docx/pdf → `0`, «неизвестно»; файл > `MAX_RESOURCE_FILE_BYTES` → `0`). `pdftotext` и temp-копии запускаются только в `local_mcp_get_module_content` (#22, W5).

## Поиск курсов (`local_mcp_find_courses`)
- Тип `read`, сервисной capability нет: `execute()` валидирует `context_system::instance()` (проверка токена), затем читает `course` через `$DB->get_records()` и фильтрует подстроку в PHP (`mb_stripos` по `shortname`/`fullname`) — кросс-БД без `LIKE`.
- Аргументы: `query` (PARAM_TEXT, `''` = без фильтра), `categoryid` (PARAM_INT, 0 = все категории), `limit` (PARAM_INT, зажимается 1..100, по умолчанию 20). `SITEID` исключается; скрытые курсы пропускаются без `moodle/course:viewhiddencourses` (проверка на `context_course::instance($id)`); `fullname` отдаётся через `format_string(..., true)`, `shortname` — сырой (для точного сравнения на стороне клиента).

## Чтение материалов курса (`local_mcp_get_module_content`)
- Аргументы: `courseid` (PARAM_INT) и `cmids[]` (индексный синтаксис массива в REST-запросе). Возвращает по каждому `cmid`: `content`, `format` (`text|markdown`), `truncated` (PHP отдаёт полный текст; обрезка батча — только в MCP-сервере) и помодульные warnings.
- Dispatch: `page`/`label` → очищенный HTML; `book` → главы в Markdown с заголовками `##`/`###`; `resource` → извлечение текста по расширению через `content_helper::extract_resource_text()`.

## Чтение файлов ресурсов (`classes/content_helper.php`)
- Никогда не обращаться к хранилищу напрямую и не использовать `$FILEAREA`-псевдонимы: для `.docx/.pdf` сначала получить временную копию через `$file->copy_content_to_temp()` (метод существует в `lib/filestorage/stored_file.php` Moodle 5.1), затем разобрать файл; временный файл удалять (`@unlink`).
- `.txt/.md`: отдавать контент как есть; `.html`: очищать через `html_to_clean_text()` поверх ядрового `html_to_text()`.
- `.docx`: только `ZipArchive` + `DOMDocument` (`word/document.xml`, теги `w:p`/`w:t`) — без composer-зависимостей.
- `.pdf`: внешний бинарник `pdftotext` (пакет `poppler-utils`, ставится в кастомном Dockerfile образа Moodle); проверять наличие через `is_pdftotext_available()` и возвращать предупреждающий код, а не падать; файл крупнее 15 МБ — код `filetoolarge`.

## Создание теста (`mod_quiz`) в Moodle 5.1
- Пересчёт суммы баллов теста выполнять строго через `\mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades()` (не использовать deprecated `quiz_update_sumgrades()`, и следить за нижним подчёркиванием в неймспейсе `\mod_quiz\`, а не `\mod\quiz\`).
- `quiz_update_instance()` (`mod/quiz/lib.php`) держит `$quiz->grade = $oldquiz->grade`: `$data->grade` через `update_moduleinfo()` отбрасывается. Максимум теста меняется только через `grade_calculator::update_quiz_maximum_grade()` (сам обновляет `quiz.grade`, рескейлит `quiz_grades`/`quiz_feedback`, вызывает `quiz_grade_item_update()`; no-op при `abs(delta) < ALMOST_ZERO`). (#34)
- После пересчёта вызывать `quiz_grade_item_update($quiz)` с предварительно проставленным `$quiz->cmid = $cmid`.
- `quiz_add_quiz_question($qid, $quiz)` в Moodle 5.1 возвращает `false` только если вопрос уже есть в тесте, а при успешном добавлении возвращает `null` (void) — проверять строго через `!== false`.
- В `$moduleinfo` для `add_moduleinfo()` обязательно передавать `'cmidnumber' => ''`, иначе `course/modlib.php` кидает PHP Warning.
- Поле `warningcode` в `external_warnings()` имеет тип `PARAM_ALPHANUM` — не использовать подчёркивания `_` в кодах предупреждений.

## Наполнение курса (`local_mcp_populate_course`)
- `create_module()` вызывает `require_capability('mod/' . $modtype . ':addinstance', \context_course::instance((int) $course->id))` для `label`/`page`/`book`/`quiz`: `add_moduleinfo()` эту capability не проверяет сам. `process_module()` перехватывает `\required_capability_exception` и пробрасывает её, чтобы отказ по правам не превращался в warning «DB error».
- Матчинг существующих модулей в режиме `replace` идёт по ключу `mb_strtolower(modname) . '|' . mb_strtolower(trim(name))` — одинаково в `index_existing_modules()` и `process_module()`, чтобы регистр имени не вызывал лишнее пересоздание модуля (потеря `cmid`/попыток).

## Модуль книги (`mod_book`) и сброс кэша курса
- `book_update_instance()` (`mod/book/lib.php`) сам инкрементирует `book.revision` и вызывается из `update_moduleinfo()` внутри `update_module()` — ручной bump `book.revision` в плагине даёт двойной revision; дублировать его нельзя.
- `rebuild_course_cache(int $courseid = 0, bool $clearonly = false, bool $partialrebuild = false): void` (`lib/modinfolib.php`) — сброс application + static кэшей курса; 2-й аргумент `true` = только очистка без перестроения.
- `book_preload_chapters()` (`mod/book/locallib.php`) читает БД напрямую, MUC-кэша глав нет — инвалидация нужна для content-кэша `core/coursemodinfo`. `book_get_coursemodule_info()` в Moodle 5.1 отсутствует.

## Ресурс-файл (`mod_resource`, `local_mcp_upload_draft_file`)
- `course/modlib.php` `add_moduleinfo()` передаёт `$moduleinfo` целиком в `resource_add_instance()`, поэтому `display`/`files`/`printintro`/`popupwidth`/`popupheight` должны быть выставлены до вызова.
- `mod/resource/lib.php` вызывает `resource_set_display_options()`: при `RESOURCELIB_DISPLAY_POPUP` нужны `popupwidth`/`popupheight`, иначе PHP Warning об undefined property. Затем `resource_set_mainfile()` (`mod/resource/locallib.php`): при `$data->files = 0` файл не трогается, а `file_save_draft_area_files()` вызывается только при `$draftitemid != 0`.
- `resource_update_instance()` сам делает `$data->revision++`; `insert_record('resource', $data)` отбрасывает лишние свойства (`modulename`, `course`), поэтому передача полного `$moduleinfo` безопасна.
- `set_moduleinfo_defaults()` (`course/modlib.php`) НЕ задаёт `display`/`files`, а ветка `default` в `build_module_info()` их не даёт: обязателен явный `case 'resource'`, иначе `display = null` → warning.
- Draft-зона: `local_mcp_upload_draft_file` кладёт файл в filearea `user`/`draft` (приватные файлы пользователя, `lib/filelib.php`); WS `local_mcp_populate_course` получает `draftitemid` + `display` и передаёт их в resource-модуль. Лимит файла — 15 МБ.
- Capability `moodle/user:manageownfiles` объявлена с contextlevel `CONTEXT_USER`: `require_capability` на `context_system` отрезает не-админов, правильный гейт — `context_user::instance($USER->id)`; `validate_context(context_system::instance())` остаётся проверкой токена. Подтверждено PHPUnit (`test_upload_draft_file_non_admin_user`, #32).

## Идемпотентный курс (`local_mcp_ensure_course`)
- Сервисная декларация `'capabilities' => ''`; в `execute()` — `moodle/course:create` при создании, `moodle/course:update` при обновлении, `moodle/course:changecategory` при фактическом переносе в другую категорию. Список через запятую в `db/services.php` трактуется `validate_context()` как И, поэтому его здесь не используют.
- Перенос между категориями — только `move_courses([$courseid], $categoryid)` (`course/lib.php:move_courses`): он пишет `course.category`/`sortorder`, вызывает `context_course::instance()->update_moved()` и триггерит `course_updated`. `update_course()` (`course/lib.php:update_course`) переносит лишь колонку `category`, путь контекста остаётся в старой категории. После переноса запись перечитывать перед `update_course()`, чтобы не затереть свежий `sortorder`. Подтверждено PHPUnit (`test_ensure_course_moves_course_between_categories`, ассерт context path).
- Поиск по `shortname` — двухпроходный в PHP (`find_course_by_shortname()`): точное `trim()` совпадение, затем `content_helper::collation_key()`; кандидаты брать по числовым `id` (SITEID исключать), без `get_record(['shortname' => ...])` — на PostgreSQL это регистрозависимо, на MySQL нет. Подтверждено PHPUnit (`test_ensure_course_shortname_collation_parity`).

## Удаление пустых секций (`local_mcp_delete_empty_sections`)
- `execute(int $courseid, bool $dryrun = false)`: `validate_context(\context_system::instance())` (токен) → `get_course()` → `require_capability('moodle/course:update', \context_course::instance($courseid))`. Возвращает `{success, courseid, deletedcount, sections[{section, name}], warnings}`.
- Пустые секции ищутся через `get_fast_modinfo()` → `get_section_info_all()`: видимая (`visible != 0`) секция с номером > 0 без `cm_info` — кандидат; сортировка по возрастанию номера. Секция 0 («Общее») и скрытые секции не удаляются.
- Удаление — `course_delete_section($course, $sectionno, false)`: возврат `false` (секция уже удалена/не найдена) — не ошибка. warning-коды (alphanumeric): `deleteerrorcoursenotfound`, `deleteerrordb`, `deleteerroraccessdenied`.

## Создание недостающих секций в `populate_course` (Issue #13)
- `course_create_sections_if_missing($course, $numbers)` НЕ создаёт ровно запрошенные номера: `formatactions::section::create_from_object()` (`course/format/classes/local/sectionactions.php:41-74`) вставляет секцию в конец (`$lastsection + 1`) и только затем `move_section_to($position)`. На курсе с одной секцией 0 запрос `range(1,3)` даёт секции 1,2,3, а одиночный запрос `3` — только секцию 1.
- Чтобы гарантировать точный номер, передавать весь диапазон `range(1, max(1, $sectionnum))`; после создания перечитывать `course_sections` через `$DB->get_records()` (кэш `get_fast_modinfo` не обновляет локальный массив).
- Внешний `catch (\Throwable)` в `populate_course::process_module()` перехватывает `required_capability_exception` из вложенных try — ретрайз обязателен ПЕРЕД ним, иначе отказ по правам превращается в `populatedb`-failure.

## Фикстуры секций в PHPUnit (`course/lib.php`)
- `course_create_sections_if_missing($course, $numbers)`: второй аргумент — **список** относительных номеров; скаляр `3` создаёт ТОЛЬКО секцию 3, а не 1–3. Для «секции 1–3» передавать `[1, 2, 3]`.
- `course_delete_section()` **перенумеровывает** оставшиеся секции после удаления — не ассертить конкретный номер `section`; проверять `$cmid → $DB->get_record('course_modules', ['id' => $cmid])->section > 0`.
- `create_course(['numsections' => 0])` — курс только с секцией 0; дефолтный `create_course()` создаёт секции 1–5.

## Чтение вопросов теста (`get_module_content`, `mod_quiz`)
- `\question_bank::load_question()` возвращает НЕ сырой stdClass, а объект `question_definition` (`make_question()`): у него **нет** `options->answers` (опции загружаются лениво, `load_question_options()` в конструкторе не вызывается). Ответы лежат в публичном `$question->answers[]` (элементы `question_answer` с `->answer`, `->fraction`). Фолбэк в `format_question()`: если `$question->options->answers` не массив → `$question->answers ?? null`.

## Чтение вариантов `truefalse` и разметки в текстах (`get_module_content`)
- `qtype_truefalse` не кладёт варианты в `question_definition->answers`: на определении только `trueanswerid`, `falseanswerid`, `rightanswer`; строки читать `$DB->get_records_list('question_answers', 'id', [$trueanswerid, $falseanswerid])`, fraction ставить по `rightanswer` (1 → true = 100%, иначе false = 100%).
- Тексты ответов `truefalse` в Moodle XML должны быть строго `true`/`false` (после trim/lower): иначе Moodle угадывает правильный ответ по порядку, а не по `fraction` — `validate_quiz_xml` (Python) возвращает это как warning, не ошибку (#21).
- `strip_tags()` склеивает слова, если разделителем был тег (`Термин<br>определение` → `Терминопределение`): заменять теги на пробел, затем `html_entity_decode(ENT_QUOTES | ENT_HTML5)`, NBSP/ZWSP → пробел и `preg_replace('/\s+/u', ' ', …)`.
- В Moodle 4.0+ поля `question.category` нет: категория — `question_bank_entries.questioncategoryid`, связь через `question_versions.questionbankentryid`. После прямого `set_field('question', 'name', …)` в PHPUnit обязателен `\question_bank::notify_question_edited($qid)`, иначе `load_question()` вернёт закэшированное старое имя.

## Дедупликация импорта вопросов (`local_mcp_import_xml`)
- `load_existing_question_names()` возвращает map `normalisedname => questionid` (`ORDER BY q.id DESC` — берётся новейший дубль). При полностью дублирующем импорте `$reuseids` собирает ID пропущенных дублей и **мержится в `questionids`** и в полном, и в частичном сценарии — иначе `populate_course` строил quiz с 0 слотами и `sumgrades=0`.

## Локале-зависимый `gradepass` перед `update_moduleinfo()` (PHP)
- `get_moduleinfo_data()` (`course/modlib.php`) кладёт `gradepass` в `$data` через `format_float()` — на русской локали это `"0,00"`. `edit_module_post_actions()` сравнивает `"0,00" != 0` (PHP 8: нечисловая строка) и пишет строку обратно в `grade_items.gradepass` → PostgreSQL `invalid input syntax for type numeric: "0,00"`.
- Фикс: перед `update_moduleinfo()` снимать локале-зависимые поля `gradepass` и `gradepass_<itemname>` (суффикс ПОСЛЕ имени, `component_gradeitems::get_field_name_for_itemnumber`, `grade/classes/component_gradeitems.php:134-149`).

## REST-сериализация `PARAM_BOOL` из Python-клиента
- `lib/external/classes/external_api.php:325-333` для `PARAM_BOOL` принимает только `bool`/`0`/`1`/`'0'`/`'1'`; `lib/classes/param.php:618-621` сравнивает `$param != $cleaned`, а `httpx` кодирует Python-`bool` как `'true'/'false'` (`primitive_value_to_str`) → `invalid_parameter_exception`.
- Решение в клиенте: `moodle_client.py` `normalize_ws_bool()` рекурсивно преобразует `bool` → `1`/`0` и применяется в `_post_ws()` ко всем payload (закрывает `invalidparameter` у `local_mcp_delete_empty_sections`).


## Регистронезависимое сравнение имён категорий (`course_categories` / `question_categories`)
- MySQL 8.4 (`utf8mb4_unicode_ci`) сравнивает имена без учёта регистра, PostgreSQL 17 — с учётом; PHP-`===` регистрозависим всегда. Поэтому сравнение имён в PHP делать коллационно-эквивалентно: `core_text::strtolower(trim(...))` с обеих сторон (паритет PostgreSQL/MySQL), **без** сворачивания пунктуации и внутренних пробелов.
- **Проверено на MySQL 8.4.13** (колонка `mdl_course_categories.name` = `utf8mb4_unicode_ci`): эквивалентны регистр (`'ABC' = 'abc'`), хвостовые пробелы (`PAD SPACE`: `'a' = 'a   '`) и `U+00A0` ≡ пробел (`' ' = NBSP`). Пунктуация и внутренние пробелы **значимы**: `'C' != 'C++'`, `'e2e-staging' != 'e2e_staging'`, `'Python 3' != 'Python3'`, `'a-b' != 'a‐b'` (U+2010). Поэтому нельзя вырезать `\p{P}\p{Z}\p{C}` при нормализации — это склеивает разные категории.
- `local_mcp_find_or_create_category::execute()`: двухпроходный поиск (родитель и цель) — сначала точное совпадение сырого имени `trim((string) $row->name) === $name`, и только затем совпадение по ключу `category_name_key()` = `\core_text::strtolower(trim(str_replace("\u{00A0}", ' ', $name)))`.
- Единый ключ коллации — `\local_mcp\content_helper::collation_key(string $name): string` (все пути дедупликации имён делегируют в него; `category_name_key()` в `find_or_create_category` — тонкая обёртка).
- `local_mcp_import_xml::find_existing_category_id()`: категории-кандидаты выбирать по числовым `contextid` + `parent` (`$DB->get_records`), имя сегмента и имя `top`-категории сравнивать в PHP через `\local_mcp\content_helper::collation_key()` (регистр + NBSP ≡ пробел, паритет MySQL `PAD SPACE`/`utf8mb4_unicode_ci`). Подтверждено PHPUnit (`test_import_xml_category_nbsp_case_dedup`, W3).
- Ядровый `qformat_default::create_category_path()` (`question/format.php:622-623`) ищет `$DB->get_record('question_categories', ['name' => $catname, ...])` — на PostgreSQL регистрозависимо. Регистронезависимая дедупликация плагина (`find_existing_category_id`) — первая линия защиты: при полном дубле `qformat` не запускается вовсе.


## Модуль `url` (`mod_url`) — колонки и запись через `url_add_instance`/`url_update_instance`
- Таблица `url` (`mod/url/db/install.xml`): `externalurl`, `display`, `displayoptions`, `parameters` — колонки `printintro` НЕТ; `printintro` хранится внутри сериализованного `displayoptions` (`a:1:{s:10:"printintro";i:0;}` при `display` 0/1/2). `url_update_instance()` переприсваивает `$data->id = $data->instance` и делает `update_record('url', $data)`.
- PHPUnit-конвенции плагина: ответ WS чистить `external_api::clean_returnvalue(X::execute_returns(), ...)`; `populate_course::execute(int $courseid, string $mode = 'replace', array $sections = [])` — 3 аргумента, `sections` = `[['sectionnum'=>1,'modules'=>[...]]]`; хелпер `find_structured_module(array $result, int $cmid)` ищет модуль структуры по `cmid`. Стандарт `phpcs --standard=moodle` запрещает `unserialize()` в коде (использовать `assertStringContainsString` по сырой строке). Подтверждено PHPUnit (76 tests, 568 assertions, W3).
