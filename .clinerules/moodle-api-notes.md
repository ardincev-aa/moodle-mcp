# Moodle 5.1+ Internal API Reference (для `local_mcpquiz`)

## 1. Структура файлов локального плагина (`moodle-code/public/local/mcpquiz/`)
- `version.php`:
  ```php
  defined('MOODLE_INTERNAL') || die();
  \(plugin->component = 'local_mcpquiz';\)plugin->version   = 2026120800;
  \(plugin->requires  = 2025041400; // Moodle 5.0+\)plugin->maturity  = MATURITY_ALPHA;
  \$plugin->release   = '0.1.0';
  ```
- `lang/en/local_mcpquiz.php`:
  ```php
  defined('MOODLE_INTERNAL') || die();
  \$string['pluginname'] = 'MCP Quiz Importer';
  ```
- `db/services.php`:
  Регистрация функции в массиве `$functions` и (опционально) предустановленного сервиса в `$services`.
  Обязательные ключи функции: `classname`, `methodname`, `description`, `type` (`'write'`), `capabilities` (`'moodle/question:add'`), `ajax` (`false`).

## 2. External API (`classes/external/import_xml.php`)
- Пространство имён: `namespace local_mcpquiz\external;`
- Базовый класс: `use core_external\external_api;` (в Moodle 4.2+ и 5.x используется `core_external\external_api`, `core_external\external_function_parameters`, `core_external\external_single_structure`, `core_external\external_value`).
- Три обязательных статических метода:
  1. `execute_parameters(): external_function_parameters`
  2. `execute(int $courseid, string $xmlcontent, string $categoryname = ''): array`
  3. `execute_returns(): external_single_structure`

## 3. Импорт вопросов через `qformat_xml` в Moodle 5.1+
- Не писать прямой SQL в таблицы `mdl_question*`.
- Подключение классов импорта:
  ```php
  require_once(\$CFG->libdir . '/questionlib.php');
  require_once(\$CFG->dirroot . '/question/format.php');
  require_once(\$CFG->dirroot . '/question/format/xml/format.php');
  ```
- В Moodle 5.0+ банк вопросов привязан к модулю `mod_qbank` (экземпляру банка вопросов внутри курса) или контексту курса. Перед вызовом `$qformat->importprocess()` необходимо получить/создать категорию вопросов (`question_get_default_category($context->id, true)` или через `core_question\local\bank\question_edit_contexts`).
- Временный XML-файл сохраняется через `make_request_directory()` + `file_put_contents()`, передаётся в `$qformat->setFilename($tmpfile)`, далее `$qformat->importpreprocess()`, `$qformat->importprocess()`, `$qformat->importpostprocess()`.
- При сомнениях в сигнатурах методов ядра агенту следует прочитать:
  - `moodle-code/public/question/format.php`
  - `moodle-code/public/question/format/xml/format.php`
  - `moodle-code/public/lib/questionlib.php`

## Создание теста (`mod_quiz`) в Moodle 5.1
- Пересчёт суммы баллов теста выполнять строго через `\mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades()` (не использовать deprecated `quiz_update_sumgrades()`, и следить за нижним подчёркиванием в неймспейсе `\mod_quiz\`, а не `\mod\quiz\`).
- После пересчёта вызывать `quiz_grade_item_update($quiz)` с предварительно проставленным `$quiz->cmid = $cmid`.
- `quiz_add_quiz_question($qid, $quiz)` в Moodle 5.1 возвращает `false` только если вопрос уже есть в тесте, а при успешном добавлении возвращает `null` (void) — проверять строго через `!== false`.
- В `$moduleinfo` для `add_moduleinfo()` обязательно передавать `'cmidnumber' => ''`, иначе `course/modlib.php` кидает PHP Warning.
- Поле `warningcode` в `external_warnings()` имеет тип `PARAM_ALPHANUM` — не использовать подчёркивания `_` в кодах предупреждений.
