# Текущий план: регистронезависимый поиск категорий (import_xml + find_or_create_category)

**Issue:** #19 #20

Два дефекта кросс-БД совместимости PostgreSQL (dev) -> MySQL 8.4 (prod, `utf8mb4_unicode_ci`):
сравнение имён категорий с учётом регистра ведёт к созданию дубликатов и к пропуску
дедупликации вопросов. Правки точечные (≤150 строк), `/split-file` не требуется.

## PHP

- [x] **Шаг 1:** Регистронезависимый поиск категории вопросов в `import_xml`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/import_xml.php` (606 строк)
  - **Точка правки:** `import_xml::find_existing_category_id()`, строки 517–553 (сравнение имени `top` на строке 540; `$DB->get_record` по имени на строках 546–550)
  - **Строк изменяется:** ~15 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - Сигнатура неизменна: `protected static function find_existing_category_id(?string $catpath, int $contextid, int $defaultcatid): ?int`.
    - Строка 540 → регистронезависимо: `if (!$topcategory || mb_strtolower(trim((string) $topcategory->name)) !== mb_strtolower(trim($catname))) {`
    - Строки 546–550 → выборка по числовым ключам + сравнение в PHP: `$existing = null; foreach ($DB->get_records('question_categories', ['contextid' => $contextid, 'parent' => $parent]) as $candidate) { if (mb_strtolower(trim((string) $candidate->name)) === mb_strtolower(trim($catname))) { $existing = $candidate; break; } } if (!$existing) { return null; } $parent = (int) $existing->id;`
    - `clean_param(trim(...), PARAM_TEXT)` и `array_unshift($cleaned, 'top')` не меняются (зеркалят `qformat_default::split_category_path()`).
    - Без новых WS-полей/кодов; `normalize_name()` (имя вопроса) не трогаем — различается только регистр категории.
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +` + `python3 .clinerules/tools/list_methods.py moodle-code/public/local/mcp/classes/external/import_xml.php` до/после (список после = список до)

- [x] **Шаг 2:** Регистронезависимый поиск категорий курсов в `find_or_create_category`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/find_or_create_category.php` (203 строки)
  - **Точка правки:** `find_or_create_category::execute()`, строки 113 и 137
  - **Строк изменяется:** ~2 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - Строка 113 (поиск родителя): `if (mb_strtolower(trim((string) $row->name)) === mb_strtolower(trim($parentname))) {`
    - Строка 137 (идемпотентный поиск цели): `if (mb_strtolower(trim((string) $row->name)) === mb_strtolower(trim($name)) && (int) $row->parent === $parentid) {`
    - `$name`/`$parentname` уже проходят `trim()` на строках 91–92; `mb_strtolower` накладывается поверх.
    - Сигнатура `execute(string $name, string $parentname = ''): array` и warning-коды (`parentnotfound`, `categorycreatefailed` и др.) неизменны — все уже `PARAM_ALPHANUM`.
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +` + `python3 .clinerules/tools/list_methods.py moodle-code/public/local/mcp/classes/external/find_or_create_category.php` до/после (список после = список до)

## Тесты (append-only в `external_test.php`, 2887 строк; `/split-file` не применяется)

- [ ] **Шаг 3:** PHPUnit — переиспользование категории вопросов при разном регистре.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/external_test.php` (2887 строк)
  - **Точка правки:** новый метод `test_import_xml_category_reuse_case_insensitive()` перед финальной `}` класса.
  - **Строк изменяется:** ~45 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - `create_course()`; `get_sample_xml()` (2 multichoice).
    - Первый вызов: `import_xml::execute($courseid, $xml, 'E2E MySQL Import Case')` через `external_api::clean_returnvalue(import_xml::execute_returns(), ...)` → assert `success===true`, `imported===2`, `skipped===0`, зафиксировать `categoryid` и `questionids`.
    - Второй вызов с тем же именем в другом регистре `'e2e mysql import case'` → assert `success===true`, `imported===0`, `skipped===2`, `categoryid` совпадает с первым, `questionids` (отсортированные) совпадают с первыми.
    - Без дубля категории: категорий с этим именем (регистронезависимо) в контексте банка ровно одна; `count_records('question_categories', ['contextid'=>$ctxid,'parent'=>$topid])` не выросла. Контекст: `question_bank_helper::get_default_open_instance_system_type($course, true)` → `context_module::instance($cm->id)`; `question_get_top_category($ctxid, true)->id`.
  - **Зависимости:** шаг 1
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

- [ ] **Шаг 4:** PHPUnit — регистронезависимый `find_or_create_category` (без дубликата).
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/external_test.php` (2887 строк)
  - **Точка правки:** новый метод `test_find_or_create_category_case_insensitive()` перед финальной `}` класса.
  - **Строк изменяется:** ~40 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - Первый вызов `find_or_create_category::execute('E2E-Staging-MySQL84')` через `clean_returnvalue(...)` → assert `created===true`, зафиксировать `categoryid`.
    - Второй вызов `'e2e-staging-mysql84'` → assert `success===true`, `created===false`, `categoryid` совпадает с первым.
    - Родительский сценарий (опционально): `execute('Child Cat', 'e2e-staging-mysql84')` резолвит родителя, созданного как `E2E-Staging-MySQL84` (assert `parent` ребёнка == `categoryid`).
    - Без дубля: `count_records('course_categories', ['parent' => 0])` по имени (регистронезависимо) == 1.
  - **Зависимости:** шаг 2
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

## Итоговая проверка задачи

- `php -l` по всем файлам плагина.
- PHPUnit `public/local/mcp/tests/external_test.php` — полный прогон зелёный (существующие 60 тестов + 2 новых).
- Факты о регистронезависимом сравнении имён категорий промоутятся в `.clinerules/moodle-api-notes.md` (уже добавлено), `NOTES.md` сброшен к актуальным диапазонам.
- `CHANGELOG.md` — запись о регистронезависимом переиспользовании категорий (import + категории курсов).
