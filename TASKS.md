# Текущий план: Автосоздание теста (mod_quiz) и добавление вопросов

- [x] **Шаг 1:** Вернуть `questionids` из `import_xml`.
  - **Файлы:** `moodle-code/public/local/mcpquiz/classes/external/import_xml.php`
  - **Контракт:**
    - Добавить `use core_external\external_multiple_structure;`.
    - В `execute_returns()` добавить: `'questionids' => new external_multiple_structure(new external_value(PARAM_INT, 'Question id'), 'IDs of imported (or matched) questions', VALUE_DEFAULT, [])`.
    - В success-return после импорта: `'questionids' => array_values(array_map('intval', $qformat->questionids))`.
    - В раннем success-return «всё дубликаты»: `'questionids' => []`.
    - В `failure()`: `'questionids' => []`.
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcpquiz -name '*.php' -exec php -l {} +`

- [x] **Шаг 2:** Новый класс `create_quiz` + языковые строки ошибок.
  - **Файлы:** `moodle-code/public/local/mcpquiz/classes/external/create_quiz.php`, `moodle-code/public/local/mcpquiz/lang/en/local_mcpquiz.php`
  - **Контракт:**
    - `namespace local_mcpquiz\external;` + `use core_external\{external_api, external_function_parameters, external_multiple_structure, external_single_structure, external_value, external_warnings};`
    - `require_once($CFG->dirroot . '/course/modlib.php'); require_once($CFG->dirroot . '/mod/quiz/lib.php'); require_once($CFG->dirroot . '/mod/quiz/locallib.php');`
    - `execute_parameters()`: `courseid` (PARAM_INT), `name` (PARAM_TEXT), `intro` (PARAM_RAW, VALUE_DEFAULT ''), `section` (PARAM_INT, VALUE_DEFAULT 1), `questionids` (`external_multiple_structure(external_value(PARAM_INT), VALUE_DEFAULT, [])`), `maxgrade` (PARAM_FLOAT, VALUE_DEFAULT 10.0).
    - `execute_returns()`: `success` (PARAM_BOOL), `quizid` (PARAM_INT), `cmid` (PARAM_INT), `url` (PARAM_URL), `addedcount` (PARAM_INT), `warnings` (external_warnings).
    - `execute(int $courseid, string $name, string $intro='', int $section=1, array $questionids=[], float $maxgrade=10.0): array`:
      1. `validate_parameters(...)`; `get_course($courseid)` в try/catch (как в `import_xml`).
      2. `$ctx = \context_course::instance($courseid); self::validate_context($ctx); require_capability('moodle/course:manageactivities', $ctx); require_capability('mod/quiz:addinstance', $ctx);`
      3. `$module = $DB->get_record('modules', ['name' => 'quiz'], '*', MUST_EXIST);`
      4. Собрать `$moduleinfo` (stdClass): `modulename='quiz'`, `module=(int)$module->id`, `name=trim($name)`, `intro`, `introformat=FORMAT_HTML`, `section=(int)$section`, `visible=1`, `groupmode=0`, `groupingid=0`, `completion=COMPLETION_DISABLED`, `completionview=COMPLETION_VIEW_NOT_REQUIRED`, `completionexpected=0`, `grade=max(0.0, (float)$maxgrade)`, `sumgrades=0` + набор `$defaultquizsettings` из `mod_quiz_generator::create_instance()` (`timeopen=0, timeclose=0, preferredbehaviour='deferredfeedback', attempts=0, grademethod=QUIZ_GRADEHIGHEST, questionsperpage=1, shuffleanswers=1, quizpassword='', subnet='', browsersecurity='', navmethod=QUIZ_NAVMETHOD_FREE, timelimit=0, overduehandling='autosubmit', graceperiod=86400, delay1=0, delay2=0, showuserpicture=0, showblocks=0, decimalpoints=2, questiondecimalpoints=-1, attemptonlast=0` и все `*during/*immediately/*open/*closed` review-поля = 1, кроме `overallfeedbackduring=0`).
      5. `$mod = add_moduleinfo($moduleinfo, $course);` → `$quizid=(int)$mod->instance; $cmid=(int)$mod->coursemodule;`
      6. `$quiz = $DB->get_record('quiz', ['id'=>$quizid], '*', MUST_EXIST); $quiz->cmid = $cmid;` затем `foreach ($questionids as $qid) { if (quiz_add_quiz_question((int)$qid, $quiz)) { $addedcount++; } }` (обернуть в try/catch `moodle_exception`/`coding_exception`).
      7. `\mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades();` затем `$quiz = $DB->get_record('quiz', ['id'=>$quizid]); $quiz->cmid=$cmid; quiz_grade_item_update($quiz);`
      8. `$url = new \moodle_url('/mod/quiz/view.php', ['id'=>$cmid]);` → вернуть `['success'=>true,'quizid'=>$quizid,'cmid'=>$cmid,'url'=>$url->out(false),'addedcount'=>$addedcount,'warnings'=>[]]`.
    - Приватный `failure(string $code, string $item, string $message): array` (аналог `import_xml`).
    - Строки в `lang/en/local_mcpquiz.php`: `createquizerror_courseinvalid`, `createquizerror_db`, `createquizerror_unknown`, `createquiz_error_questionadd` и т.п.
  - **Проверка:** `php -l` по обоим файлам.

- [x] **Шаг 3:** Зарегистрировать WS `local_mcpquiz_create_quiz` + bump версии.
  - **Файлы:** `moodle-code/public/local/mcpquiz/db/services.php`, `moodle-code/public/local/mcpquiz/version.php`
  - **Контракт:**
    - В `$functions` добавить `'local_mcpquiz_create_quiz' => ['classname' => \local_mcpquiz\external\create_quiz::class, 'methodname' => 'execute', 'classpath' => '', 'description' => 'Create a Quiz activity and add questions to it.', 'type' => 'write', 'capabilities' => 'moodle/course:manageactivities,mod/quiz:addinstance', 'ajax' => false]`.
    - В `$services['mcpquiz']['functions']` добавить `'local_mcpquiz_create_quiz'`.
    - Поднять `$plugin->version` (напр. `2026121002`).
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive` затем `... purge_caches.php`, затем `curl -s "http://localhost:8080/webservice/rest/server.php?wstoken=$TOKEN&wsfunction=local_mcpquiz_create_quiz&moodlewsrestformat=json" -d "courseid=2&name=Test+Quiz&section=1&questionids[0]=1&maxgrade=10.0"` → `{"success":true,"quizid":…,"cmid":…,"url":"…","addedcount":…}`.

- [ ] **Шаг 4:** Метод `create_quiz` в `MoodleClient` + типы.
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py`
  - **Контракт:**
    - `WS_FUNCTION_CREATE_QUIZ = "local_mcpquiz_create_quiz"`.
    - `class CreateQuizResult(TypedDict): success: Literal[True]; quizid: int; cmid: int; url: str; addedcount: int; warnings: NotRequired[list[object]]`.
    - В `ImportResult` добавить `questionids: NotRequired[list[int]]`.
    - `def create_quiz(self, courseid: int, name: str, intro: str = "", section: int = 1, questionids: list[int] | None = None, maxgrade: float = 10.0) -> CreateQuizResult:` — собирает `payload` с `wsfunction=WS_FUNCTION_CREATE_QUIZ`, `courseid/name/intro/section/maxgrade` и `for idx, qid in enumerate(questionids or []): payload[f"questionids[{idx}]"] = qid`; та же схема обработки ошибок, что в `import_quiz_xml` (validate_config → post → HTTP-check → json → exception/errorcode → success).
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest` (существующие тесты зелёные).

- [ ] **Шаг 5:** MCP-инструмент `create_quiz` в `server.py`.
  - **Файлы:** `mcp-server/src/moodle_mcp/server.py`
  - **Контракт:**
    - Импорт `CreateQuizResult` из `moodle_client`.
    - `def _create_quiz_impl(settings, courseid, name, intro="", section=1, questionids=None, maxgrade=10.0, *, moodle_transport=None) -> CreateQuizResult | ToolFailure:` — валидация `courseid`/`name`/`questionids` (список целых), `settings.validate_config()`, `with build_client(...) as client: data = client.create_quiz(...)`, маппинг `MoodleApiError` в `ToolFailure`.
    - `@mcp.tool() def create_quiz(courseid: int, name: str, intro: str = "", section: int = 1, questionids: list[int] | None = None, maxgrade: float = 10.0) -> CreateQuizResult | ToolFailure:` → `_create_quiz_impl(Settings(), ...)`.
    - Обновить docstring `import_quiz_xml` (возвращает `questionids`).
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run python -c 'import asyncio; from moodle_mcp.server import mcp; print(sorted(t.name for t in asyncio.run(mcp.list_tools())))'` → 4 инструмента.

- [ ] **Шаг 6:** Тесты `create_quiz` и `questionids` в `pytest`.
  - **Файлы:** `mcp-server/tests/test_moodle_mcp.py`
  - **Контракт (MockTransport, без сети):**
    - `test_create_quiz_success`: handler проверяет `wsfunction == "local_mcpquiz_create_quiz"`, `courseid == "2"`, `name`, `questionids[0] == "7"`, `questionids[1] == "8"`, `maxgrade == "10.0"`; возвращает `{"success": True, "quizid": 5, "cmid": 9, "url": "http://moodle.test/mod/quiz/view.php?id=9", "addedcount": 2}`.
    - `test_create_quiz_empty_questionids`: в форме нет ключей `questionids[`….
    - `test_create_quiz_invalid_name` / `test_create_quiz_non_int_questionid`: structured `ToolFailure`.
    - `test_import_result_includes_questionids`: `_import_quiz_xml_impl` пробрасывает `questionids` из ответа WS.
    - Обновить `test_server_registers_three_tools` → 4 инструмента (`create_quiz` добавлен).
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

## Ключевые trade-offs
- Вместо deprecated `quiz_update_sumgrades()` используется `mod_quiz\grade_calculator::recompute_quiz_sumgrades()` (4.2+).
- Минимальный набор полей теста берётся из генератора Moodle (`mod_quiz_generator::create_instance`) — это гарантирует, что `quiz_process_options()` не упадёт на `review*`-полях.
- REST-кодирование массива — `questionids[0]=…` (подтверждено `webservice/rest/locallib.php`).

## Риски
- `section=1` по ТЗ — в Moodle секция `0` это общая/верхняя секция; параметр конфигурируемый.
- `quiz_add_quiz_question` бросает `coding_exception` для random-типа — ловить и складывать в `warnings`.
- Вопросы из чужого курса/банка не отсекаются на уровне кода (опционально `question_require_question_use()` на каждый id).
