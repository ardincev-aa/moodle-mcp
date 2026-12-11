# Текущий план: Issue #1 — сохранение cmid в режиме replace (populate_course / build_or_update_course)

Цель: в режиме `replace` не пересоздавать модули, а обновлять существующие на месте (сохраняя `cmid` и `instance id`), матча их по `(modname, name)` внутри секции. Возвращать в ответе WS поле `action` (`created` | `updated`) и счётчик `modulesupdated`.

Базовые факты, подтверждённые чтением ядра Moodle 5.1 (не редактировать ядро):
- `course_modules.section` хранит `course_sections.id` (не номер секции). `course_sections.sequence` — строка из `cmid`, разделённых запятыми.
- Обновление на месте выполняется через `update_moduleinfo($cm, $moduleinfo, $course)` (`course/modlib.php`), который сам проставляет `$moduleinfo->coursemodule = $cm->id`, `instance` (через `set_moduleinfo_defaults()`) и вызывает `{modname}_update_instance()`.
- `update_moduleinfo` для модулей с `FEATURE_MOD_INTRO` читает `$moduleinfo->introeditor['text'|'format'|'itemid']` и требует `visible`/`visibleoncoursepage`/`cmidnumber`.
- `label_update_instance($label)`: `$label->id = $label->instance`, имя пересчитывается через `get_label_name($label)` (если `$label->name` непусто — берётся оно).
- `page_update_instance($data, $mform)`: требует `$data->coursemodule`, `$data->instance`, `$data->page['text'|'format'|'itemid']`, `$data->revision` (делает `$data->revision++`), `display`, `printintro`, `printlastmodified`.
- `book_update_instance($data, $mform)`: требует `$data->instance`, `$data->coursemodule`, поля `numbering`/`navstyle`/`customtitles`; главы живут в `mdl_book_chapters` (ключ `bookid`, порядок `pagenum`).
- `quiz_update_instance($quiz, $mform)` в `mod/quiz/lib.php` принудительно сохраняет старые `sumgrades`/`grade`; слоты пересобираются отдельно.
- Слоты теста: `\mod_quiz\quiz_settings::create($quizid)->get_structure()`; `remove_slot($slotnumber)` бросает исключение, если есть попытки (`quiz_has_attempts($quizid)`); добавление — `quiz_add_quiz_question($qid, $quiz)` (возвращает `false`, только если вопрос уже в тесте), пересчёт — `get_grade_calculator()->recompute_quiz_sumgrades()` + `quiz_grade_item_update($quiz)` с `$quiz->cmid`.
- `course_delete_module($cmid)` — удаление без параметра `$course`.

---

- [x] **Шаг 1:** Переписать reconciliation в `execute()` `populate_course.php`: матчинг по `(modname, name)` вместо delete-all + create-all; добавить `modulesupdated` и `modules[]` (с `action`) в ответ.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php`
  - **Контракт:**
    - `execute_returns()` добавляет поля (после `modulescreated`, до `modulesdeleted` допустимо в любом порядке):
      - `'modulesupdated' => new external_value(PARAM_INT, 'Number of existing modules updated in place (cmid preserved)')`
      - `'modules' => new external_multiple_structure(new external_single_structure([
            'modname' => new external_value(PARAM_ALPHA, 'Module type'),
            'name' => new external_value(PARAM_TEXT, 'Final module name'),
            'action' => new external_value(PARAM_ALPHA, 'created or updated'),
            'cmid' => new external_value(PARAM_INT, 'Course module id (for updated = preserved id)'),
        ]), 'Per-module action report', VALUE_DEFAULT, [])`
    - `execute()` в `replace`-ветке вместо цикла `course_delete_module` по всем cmid секции:
      1. Получить существующие cmid секции в порядке sequence: `$modinfo = get_fast_modinfo($course); $existingcmids = $modinfo->get_sections()[(int)$section->section] ?? [];`
      2. Собрать записи `['cmid' => int, 'modname' => string, 'name' => string]` через `$modinfo->get_cm($cmid)` (поля `->modname`, `->name`).
      3. Построить FIFO-мапу: ключ `mb_strtolower(trim($name)) . '|' . $modname` → список `cmid` в порядке sequence.
      4. Для каждого schema-модуля (в порядке `$modules`): ключ по `modname`+`name`; если в мапе есть непустой список — `array_shift` берёт первый `cmid` → `update_module(...)` (Шаг 2/3), `action='updated'`, `modulesupdated++`; иначе `create_module(...)`, `action='created'`, `modulescreated++`. Каждый результат фиксируется в `$orderedcmids[]` (итоговый cmid) и в `$modules[]` отчёте.
      5. Оставшиеся в мапе `cmid` удалить через `course_delete_module((int)$cmid)`, `modulesdeleted++`, warning `populatemoddeletefailed` при неудаче.
      6. Переупорядочить sequence под порядок схемы: `$DB->set_field('course_sections', 'sequence', implode(',', $orderedcmids), ['id' => (int)$section->id]);` (cross-DB safe: одна строка по числовому id). Выполнять только если список непуст.
    - `append`-режим не меняется (только create), но тоже заполняет `modules[]` с `action='created'`.
    - `failure()` добавляет `'modulesupdated' => 0` и `'modules' => []` в возвращаемый массив (иначе `clean_returnvalue` на false-пути упадёт).
    - Дубликаты имён: детерминированный позиционный FIFO — первый модуль схемы с именем X обновляет первый существующий модуль с именем X, второй — второй, и т.д.; не попавшие — удаляются. Без отдельного warning.
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`
  - **Примечание:** на этом шаге `update_module()`/обновление quiz ещё не существуют — временно вызывайте заглушку `update_module()` которая бросает `\moodle_exception` с TODO-комментарием, либо объедините Шаг 1+2+3 в одну правку файла перед проверкой (слой один — PHP).

- [x] **Шаг 2:** Добавить в `populate_course.php` метод `update_module()` (label/page/book) + синхронизацию глав книги.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php`
  - **Контракт:**
    - `protected static function update_module(object $course, object $section, object $cm, array $module, array &$warnings): array|false` возвращает `['action'=>'updated','cmid'=>(int)$cm->id]` или `false` (+ warning `populatemodupdatefailed`).
    - Тело:
      ```php
      require_once($CFG->dirroot . '/course/modlib.php');
      $modtype = mb_strtolower(trim((string)($module['modname'] ?? '')));
      $name = trim((string)($module['name'] ?? ''));
      $intro = (string)($module['intro'] ?? '');
      $content = (string)($module['content'] ?? '');
      $visible = max(0, min(1, (int)($module['visible'] ?? 1)));
      $data = get_moduleinfo_data($cm, $course);       // course/modlib.php
      $data->name = $name;
      $data->intro = $intro;
      $data->introformat = FORMAT_HTML;
      $data->introeditor = ['text' => $intro, 'format' => FORMAT_HTML, 'itemid' => 0];
      $data->visible = $visible;
      if ($modtype === 'page') {
          $data->page = ['text' => ($content !== '' ? $content : $name), 'format' => FORMAT_HTML, 'itemid' => 0];
      }
      list($cm2, $moduleinfo) = update_moduleinfo($cm, $data, $course);
      ```
    - `book`: после `update_moduleinfo` вызвать `self::sync_book_chapters((int)$cm->instance, $name, (array)($module['chapters'] ?? []), $warnings);`.
    - `quiz` здесь НЕ обрабатывать — делегировать в Шаг 3.
    - Новый метод `protected static function sync_book_chapters(int $bookid, string $title, array $chapters, array &$warnings): void`:
      - Удалить старые главы: `$DB->delete_records('book_chapters', ['bookid' => $bookid]);`
      - Перезаписать новые через `$DB->insert_record('book_chapters', [...])` (тот же набор колонок, что в `add_book_chapters`, `pagenum` с 1).
      - Увеличить `revision`: `$book = $DB->get_record('book', ['id'=>$bookid], 'id,revision', MUST_EXIST); $DB->set_field('book', 'revision', (int)$book->revision + 1, ['id' => $book->id]);`
      - Ошибки → warning `populatebookchaptersyncfailed`.
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [x] **Шаг 3:** Добавить обновление quiz на месте в `create_quiz.php` (метод `update_quiz`) и вызвать его из `populate_course`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/create_quiz.php`, `moodle-code/public/local/mcp/classes/external/populate_course.php`
  - **Контракт:**
    - `public static function update_quiz(int $courseid, int $cmid, string $name, string $intro = '', array $questionids = [], float $maxgrade = 10.0): array` возвращает `['success' => bool, 'quizid' => int, 'cmid' => int, 'warnings' => array]`.
    - Тело (внутри `create_quiz` уже подключены `course/modlib.php`, `mod/quiz/lib.php`, `mod/quiz/locallib.php`, `mod/quiz/classes/quiz_settings.php`):
      1. `$cm = get_coursemodule_from_id('quiz', $cmid, $courseid, false, MUST_EXIST);`
      2. `$quiz = $DB->get_record('quiz', ['id' => (int)$cm->instance], '*', MUST_EXIST);`
      3. `$data = get_moduleinfo_data($cm, get_course($courseid));` → переопределить `name`, `intro`, `introformat`, `introeditor` (как в Шаге 2), `visible` сохранить из `$cm`.
      4. `list($cm, $moduleinfo) = update_moduleinfo($cm, $data, get_course($courseid));` — обновляет метаданные, cmid и instance сохраняются.
      5. Слоты: `if (!quiz_has_attempts((int)$quiz->id)) { $structure = \mod_quiz\quiz_settings::create((int)$quiz->id)->get_structure(); $slotnumbers = array_column($structure->get_slots(), 'slot'); rsort($slotnumbers); foreach ($slotnumbers as $sn) { $structure->remove_slot((int)$sn); } $quiz->cmid = $cmid; foreach (self::sanitize_question_ids($questionids) as $qid) { question_require_capability_on($qid, 'use'); quiz_add_quiz_question($qid, $quiz); } } else { $warnings[] = ['warningcode'=>'populatequizattempts','item'=>$name,'message'=>get_string('populateerror_quizattempts','local_mcp')]; }`
      6. Пересчёт: `\mod_quiz\quiz_settings::create((int)$quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades(); $quiz = $DB->get_record('quiz', ['id'=>(int)$quiz->id]); $quiz->cmid = $cmid; quiz_grade_item_update($quiz);`
      7. Возврат `['success'=>true,'quizid'=>(int)$quiz->id,'cmid'=>(int)$cmid,'warnings'=>$warnings]`; ошибки → `['success'=>false, ...]` без исключения наружу.
    - В `populate_course::update_module()` ветка `$modtype === 'quiz'`: вызвать `create_quiz::update_quiz(...)` и вернуть `['action'=>'updated','cmid'=>...]`; при `success=false` → warning `populatequizupdatefailed`, вернуть `false`.
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [x] **Шаг 4:** Поднять версию плагина и добавить lang-строки для новых warning-кодов.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/version.php`, `moodle-code/public/local/mcp/lang/en/local_mcp.php`
  - **Контракт:**
    - `version.php`: `$plugin->version = 2026121100;` (больше текущего `2026121008`), комментарий обновить.
    - `lang/en/local_mcp.php` — добавить (ключ ↔ код строго alphanumeric):
      - `$string['populateerror_modupdatefailed'] = 'The existing activity module could not be updated in place. Check the server logs for details.';` (код `populatemodupdatefailed`)
      - `$string['populateerror_bookchapterssyncfailed'] = 'Book chapters could not be synchronised on the updated book instance. Check the server logs for details.';` (код `populatebookchaptersyncfailed`)
      - `$string['populateerror_quizattempts'] = 'The quiz has existing attempts, so its question slots were not rebuilt; only the quiz settings were updated.';` (код `populatequizattempts`)
      - `$string['populateerror_quizupdatefailed'] = 'The quiz could not be updated in place. Check the server logs for details.';` (код `populatequizupdatefailed`)
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive && docker compose exec -T -w /var/www/moodle moodle php admin/cli/purge_caches.php`

- [x] **Шаг 5:** PHPUnit-тесты на сохранение cmid и поле `action`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/external_test.php`
  - **Контракт:** добавить в класс `external_test` (паттерн — как в существующих тестах `populate_course`, через `external_api::clean_returnvalue(populate_course::execute_returns(), ...)`):
    1. `test_populate_course_replace_preserves_cmid_same_name()`:
       - `populate_course($courseid, 'replace', [[ 'sectionnum'=>0, 'modules'=>[ ['modname'=>'book','name'=>'Инструкция','chapters'=>[['title'=>'Ch1','content'=>'old']]] ] ]])`.
       - Получить `cmid` через `get_course_structure::execute()` (хелпер `find_structured_module`).
       - Повторный вызов с тем же именем, но `content` главы изменён → `$res['modulesupdated'] === 1`, `$res['modules'][0]['action'] === 'updated'`, `$res['modules'][0]['cmid'] === $cmid`.
       - `$DB->count_records('course_modules', ['id' => $cmid]) === 1` (cmid жив).
    2. `test_populate_course_replace_creates_new_for_different_name()`: второй вызов с другим именем → `action='created'`, `modulesupdated=0`, старый cmid удалён.
    3. `test_populate_course_replace_deletes_removed_modules()`: секция с двумя модулями, затем replace с одним → `modulesdeleted >= 1`, в секции остался 1 модуль.
    4. `test_populate_course_quiz_update_preserves_cmid()`: создать quiz через `populate_course` (или `create_quiz`) с вопросом, зафиксировать `cmid`, повторный `replace` с тем же именем и тем же `questionids` → `cmid` не изменился, `quiz_slots` не продублированы, `action='updated'`.
    5. `test_populate_course_new_warning_codes_alphanumeric()`: проверить, что все коды из `$res['warnings']` и `$res['modules']` (поле `action`) удовлетворяют `/^[a-zA-Z0-9]+$/`.
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

- [x] **Шаг 6:** Обновить TypedDict-результаты и docstring в Python-клиенте и сервере.
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py`, `mcp-server/src/moodle_mcp/server.py`
  - **Контракт:**
    - В `moodle_client.py` добавить:
      ```python
      class ModuleAction(TypedDict):
          modname: str
          name: str
          action: str  # "created" | "updated"
          cmid: int
      ```
      и расширить `PopulateCourseResult`: `modulesupdated: int`, `modules: NotRequired[list[ModuleAction]]`.
    - В `server.py` расширить `BuildCourseResult`: `modulesupdated: int`, `modules: NotRequired[list[object]]`; в `_build_or_update_course_impl` после `client.populate_course(...)` прочитать и вернуть `modulesupdated = int(result_data["modulesupdated"])` и `modules = result_data.get("modules") or []`.
    - Обновить docstring инструмента `build_or_update_course` и метода `MoodleClient.populate_course`: явно указать, что `replace` теперь обновляет модули на месте (сохраняя `cmid`), удаляет только отсутствующие в схеме, и что ответ содержит `modulesupdated` и `modules[].action`.
  - **Проверка:** `cd mcp-server && uv run ruff check .`

- [x] **Шаг 7:** pytest-тесты на новые поля результата.
  - **Слой:** Python
  - **Файлы:** `mcp-server/tests/test_moodle_mcp.py`
  - **Контракт:**
    - В `_build_course_mock_transport()` ответ `local_mcp_populate_course` дополнить: `"modulesupdated": 1, "modules": [{"modname":"book","name":"Книга","action":"updated","cmid":71}]`.
    - В `test_build_or_update_course_impl_happy_path` (и/или отдельный тест) добавить assert `result["modulesupdated"] == 1` и `result["modules"][0]["cmid"] == 71`, `result["modules"][0]["action"] == "updated"`.
    - Добавить тест `test_build_or_update_course_replace_documented()` — что docstring инструмента содержит упоминание сохранения `cmid` (через `mcp.list_tools()` и `tool.description`, аналогично существующему `test_build_or_update_course_tool_jsonschema_exposes_course_schema`).
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`
