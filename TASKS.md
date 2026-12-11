# Текущий план: Поддержка чтения mod_quiz в get_module_content (Issue #3)

Задача: в `local_mcp_get_module_content` (и, значит, в Python-инструменте `get_course_materials`)
добавить чтение модулей `mod_quiz` — структура теста и вопросы из Moodle API, без прямого SQL по
таблицам `mdl_question*`.

Декомпозиция на 5 атомарных шагов, каждый — строго один слой и 1 файл.
Шаг 1 — `[CLOUD]` (файл 457 строк + структурная фича + интеграция с ядром `quiz_settings`/`question_bank`);
шаги 2–5 — `local`.

- [x] **Шаг 1:** Серверное чтение теста: capability-gate + `case 'quiz'` + хелперы `read_quiz()`/`format_question()`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/get_module_content.php` (457 строк)
  - **Точка правки:** `get_module_content::execute()` — вставка `case 'quiz':` перед `default:` (строки 245–253); новые методы после `read_book_chapters()` (~строка 382)
  - **Строк изменяется:** ~130 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:**
    - В `case 'quiz':` до чтения проверять право видеть вопросы: `has_capability('mod/quiz:viewreports', $cm->context) || has_capability('moodle/question:viewall', $context) || has_capability('moodle/question:useall', $context)`; при отсутствии — warning `accessdenied` (переиспользует существующую строку `contentwarning_accessdenied`), контент пустой, `break`.
    - `read_quiz(\core_course\cm_info $cm): array{0:string,1:string}` → `\mod_quiz\quiz_settings::create((int)$cm->instance)->get_structure()->get_slots()`; для каждого слота с `questionid > 0` — `\question_bank::load_question((int)$slot->questionid)` в `try/catch` (битый/missing вопрос → `continue`, не роняет батч); пустой/незагружаемый тест → `['', 'markdown']`.
    - `format_question(\question_definition $question, int $number, float $maxmark): string` → Markdown-блок: номер, `$question->qtype->name()`, `$question->name`, очищенный `$question->questiontext` (через `content_helper::html_to_clean_text()`), варианты `$question->options->answers[]` с `[✓]` при `fraction > 0` и баллами (`format_float(..., 2, false, true)`).
    - Формат результата `markdown`; warning-коды строго alphanumeric (без `_`).
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [ ] **Шаг 2:** Пометить quiz как поддерживаемый в фазе структуры (end-to-end).
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/get_course_structure.php` (398 строк)
  - **Точка правки:** `get_course_structure::evaluate_module_content_support()`, вставка `case 'quiz':` перед `default:` (строки 327–329)
  - **Строк изменяется:** ~15 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `case 'quiz':` → в `try/catch`: `$slots = \mod_quiz\quiz_settings::create((int)$cm->instance)->get_structure()->get_slots(); return [true, (int)(count($slots) * 200)];`; при исключении — `[true, 0]`. Без чтения тяжёлых тел (только число слотов).
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [ ] **Шаг 3:** PHPUnit-тесты чтения quiz (admin читает вопросы; студент получает `accessdenied`).
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/external_test.php` (1817 строк; append-only, под `/split-file` не подпадает)
  - **Точка правки:** добавление тест-методов в конец класса `external_test` (после существующих тестов `get_module_content`, ~строка 830)
  - **Строк изменяется:** ~110 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** сетап через `getDataGenerator()->create_module('quiz', ['course' => $course->id])`, `get_plugin_generator('core_question')` → `create_question_category(['contextid' => \context_module::instance($quiz->cmid)->id])` → `create_question('multichoice', ...)` → `quiz_add_quiz_question($qid, $quiz)`. Тесты: (1) admin → `success=true`, `format=markdown`, контент содержит имя вопроса, текст, `multichoice`, `[✓]`; (2) студент (`enrol_user(..., 'student')` + `setUser()`) → warning `accessdenied`, контент пустой.
  - **Зависимости:** шаг 1
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

- [ ] **Шаг 4:** Обновить docstring `get_course_materials` (указать поддержку `quiz`).
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/server.py` (1050 строк)
  - **Точка правки:** `get_course_materials()`, docstring (строка ~889: перечень типов `(page, book, label, resource)` → `(page, book, label, resource, quiz)`)
  - **Строк изменяется:** ~2 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** без изменения сигнатуры инструмента и логики `_get_course_materials_impl` (она модуль-агностична).
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [ ] **Шаг 5:** Тест контракта docstring `get_course_materials`.
  - **Слой:** Python
  - **Файлы:** `mcp-server/tests/test_moodle_mcp.py` (1434 строки; append-only)
  - **Точка правки:** добавление теста в секцию `# === get_course_materials` (~строка 560)
  - **Строк изменяется:** ~15 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `test_get_course_materials_docstring_mentions_quiz` — импортировать публичный инструмент `get_course_materials` из `moodle_mcp.server` и проверить `"quiz" in get_course_materials.__doc__`.
  - **Зависимости:** шаг 4
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`
