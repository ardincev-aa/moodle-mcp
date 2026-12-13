# Текущий план: Исправление #33 (дубль категории при разном регистре) и #34 (maxgrade не применяется при update quiz)

**Issue:** #33 #34

> Скоупы уточнены по телам Issue (gh): #33 — PHP `find_or_create_category` сравнивает имена через `mb_strtolower(trim())`, но MySQL `utf8mb4_unicode_ci` (UCA) игнорирует `-`/`_`/пробелы, поэтому `E2E-Staging-MySQL84` и `e2e_staging_mysql84` дают дубль категории; #34 — `create_quiz::update_quiz()` принимает `$maxgrade`, но не применяет (а `quiz_update_instance()` отбрасывает `$data->grade`), поэтому оценка существующего теста не меняется.
> Изоляция слоёв: все шаги PHP/Docs не трогают Python. `ensure_course.php` менять не нужно (перенос курса в дубль — отдельная задача #31).

## PHP

- [x] **Шаг 1:** #33 — коллационно-эквивалентное сравнение имён категорий в `find_or_create_category`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/find_or_create_category.php` (203 строки)
  - **Точка правки:** `find_or_create_category::execute()`, строки 112–151 (двухпроходный поиск родителя) и 153–186 (двухпроходный поиск цели); новый хелпер `category_name_key()` перед `failure()` (229–243).
  - **Строк изменяется:** ~20 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - Новый `protected static function category_name_key(string $name): string` = `\core_text::strtolower(trim(str_replace("\u{00A0}", ' ', $name)))` — воспроизводит проверенную на MySQL 8.4.13 эквивалентность `utf8mb4_unicode_ci`: регистр, `PAD SPACE`, `U+00A0` ≡ пробел. Пунктуация и внутренние пробелы значимы, поэтому `\p{P}\p{Z}\p{C}` НЕ вырезаются.
    - Двухпроходный поиск (родитель 112–151, цель 153–186): сначала точное `trim((string) $row->name) === $name` (для цели — в пределах `$parentid`), затем `self::category_name_key(...)`.
    - Уточнить docblock класса (строки 33–37) и `category_name_key()`: сравнение соответствует реальной коллации `utf8mb4_unicode_ci`, а не «mb_strtolower + strip пунктуации».
    - Без изменений: `execute_parameters()`/`execute_returns()`, warning-коды (PARAM_ALPHANUM), capabilities, сигнатура `execute()`.
  - **Ядро к проверке (`search_moodle_core`):** `core_text::strtolower()` (`lib/classes/text.php`); `core_course_category::get()`/`create()` (сигнатуры не меняются).
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/find_or_create_category.php` + `phpcbf --standard=moodle` + `phpcs --standard=moodle` (точечно) + `python3 .clinerules/tools/list_methods.py moodle-code/public/local/mcp/classes/external/find_or_create_category.php` (после = до + `category_name_key`)

- [x] **Шаг 2:** #33 — PHPUnit-тест на коллационную эквивалентность имён (регистр, PAD SPACE, NBSP) и значимость пунктуации.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/external_test.php` (3531 строка, append-only; `/split-file` не применяется)
  - **Точка правки:** новый метод `test_find_or_create_category_collation_equivalence()` после `test_find_or_create_category_case_insensitive()` (строки 3290–3360).
  - **Строк изменяется:** ~45 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - `test_find_or_create_category_collation_equivalence()`: `setAdminUser()` + `resetAfterTest(true)`.
    - `execute('Collation Probe Category')` → `success=true`, `created=true`, `categoryid=X`.
    - Варианты `'collation probe category'` (регистр), `'Collation Probe Category   '` (хвостовые пробелы), `"Collation\u{00A0}Probe Category"` (NBSP) → `created=false`, `categoryid === X`.
    - Негатив: `execute('C')` и `execute('C++')` → оба `created=true` и разные `categoryid` (пунктуация значима, как в `utf8mb4_unicode_ci`).
    - Ассерт: ровно 1 top-level строка `course_categories` с каноническим именем.
  - **Ядро к проверке (`search_moodle_core`):** нет (проверяется только поведение плагина через `find_or_create_category::execute()`).
  - **Зависимости:** шаг 1
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

- [x] **Шаг 3:** #34 — применение `$maxgrade` в `create_quiz::update_quiz()`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/create_quiz.php` (565 строк; точечный багфикс одного метода — допустимо локально через `replace_in_file`)
  - **Точка правки:** `create_quiz::update_quiz()`, строки 452–459 (блок пересчёта оценки после `update_moduleinfo()`).
  - **Строк изменяется:** ~10 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - После `recompute_quiz_sumgrades()` (строка 453) вставить: `\mod_quiz\quiz_settings::create((int) $quiz->id)->get_grade_calculator()->update_quiz_maximum_grade(max(0.0, (float) $maxgrade));`
    - `update_quiz_maximum_grade()` сам обновляет `quiz.grade`, рескейлит `quiz_grades`/`quiz_feedback`, вызывает `quiz_grade_item_update()` + `quiz_update_grades()`, логирует `quiz_grade_updated`; no-op при `abs(текущий − новый) < ALMOST_ZERO`.
    - Сигнатура `update_quiz(int $courseid, int $cmid, string $name, string $intro = '', array $questionids = [], float $maxgrade = 10.0, int $visible = -1)` не меняется; warning-коды не меняются.
    - Оговорка в docblock: `maxgrade` дефолт 10.0 (Python-схема всегда сериализует конкретное значение).
  - **Ядро к проверке (`search_moodle_core`):** `grade_calculator::update_quiz_maximum_grade()` (`mod/quiz/classes/grade_calculator.php`); `quiz_settings::get_grade_calculator()` (`mod/quiz/classes/quiz_settings.php`); `quiz_update_instance()` (`mod/quiz/lib.php` — держит `$quiz->grade = $oldquiz->grade`, поэтому grade меняется только через `update_quiz_maximum_grade`).
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/create_quiz.php` + `phpcbf --standard=moodle` + `phpcs --standard=moodle` (точечно) + `python3 .clinerules/tools/list_methods.py moodle-code/public/local/mcp/classes/external/create_quiz.php` (после = до, новые методы не добавляются)

- [x] **Шаг 4:** #34 — PHPUnit-тест применения `maxgrade` при `populate_course(mode="replace")`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/external_test.php` (3531 строка, append-only)
  - **Точка правки:** новый метод после `test_populate_course_quiz_replace_idempotent()` (строки 3358–3457).
  - **Строк изменяется:** ~45 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - `test_populate_course_quiz_replace_applies_maxgrade()`: `setAdminUser()`, `resetAfterTest(true)`.
    - Импорт `get_sample_xml()` → `questionids`.
    - 1-й прогон `populate_course(mode='replace')` с `maxgrade=15.5` + `questionids` → `$DB->get_field('quiz','grade',['id'=>$quizid])` == 15.5 (с допуском float).
    - 2-й прогон `maxgrade=20.0` без `questionids` → `action='updated'`, тот же `cmid`, `quiz.grade` == 20.0, `grade_item.grademax` (`itemtype=mod`, `itemmodule=quiz`, `iteminstance=$quizid`) == 20.0.
  - **Ядро к проверке (`search_moodle_core`):** нет (проверяется поведение плагина и записи `quiz`/`grade_items` через DML).
  - **Зависимости:** шаг 3
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

## Docs

- [ ] **Шаг 5:** Обновить `moodle-api-notes.md` (факты шагов 1–3) + сброс `NOTES.md`.
  - **Слой:** Docs
  - **Файлы:** `.clinerules/moodle-api-notes.md` (127 строк; разделы «Регистронезависимое сравнение имён категорий» и «Создание теста (mod_quiz)»), `NOTES.md` (сброс к `NOTES.md.example`)
  - **Точка правки:** заменить утверждение «паритет через `mb_strtolower(trim(...))`» на «коллационно-эквивалентное сравнение (`core_text::strtolower` + strip `\p{P}\p{Z}\p{C}`)»; добавить факт «`quiz_update_instance()` игнорирует grade, максимум теста меняется только через `grade_calculator::update_quiz_maximum_grade()`».
  - **Строк изменяется:** ~15 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** только факты, подтверждённые PHPUnit/шагами 1–4; без кусков кода; `NOTES.md` ≤ 150 строк, без кусков кода.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 1, 3
  - **Проверка:** визуальная сверка разделов + `wc -l NOTES.md` (≤ 150)

## Итоговая проверка задачи

- `php -l` + `phpcbf`/`phpcs --standard=moodle` точечно по изменённым PHP-файлам (шаги 1, 3).
- PHPUnit `public/local/mcp/tests/external_test.php` — полный прогон зелёный (+2 новых теста).
- После каждого шага — `python3 .clinerules/tools/list_methods.py` до/после: после = до + только заявленный метод (`category_name_key`), без дублей/исчезновений.
- `version.php`/`db/services.php` не меняются → `upgrade.php`/`purge_caches.php`/`init.php` не требуются.
- `CHANGELOG.md` и bump версии — вне скоупа (отдельная задача релиза v0.4.3).
