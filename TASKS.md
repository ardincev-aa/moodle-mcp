# Текущий план: Декомпозиция `populate_course.php` (extract method, поведение не меняется)

Файл: `moodle-code/public/local/mcp/classes/external/populate_course.php` (847 строк, > 400 → правки structural → `[CLOUD]` по §8 `db-and-workflow.md`).
Цель: разгрузить перегруженные методы `execute()` (278 стр.), `update_module()` (122 стр.), `create_module()` (82 стр.),
вынеся самодостаточные блоки в `protected static` хелперы того же класса. Публичный WS-контракт
(`execute`, `execute_parameters`, `execute_returns`) и поведение не меняются; после каждого шага PHPUnit зелёный.

- [x] **Шаг 1:** Вынести `index_existing_modules()` — построение FIFO-мапы существующих модулей (каркас хелпера + тест).
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (847 строк), `moodle-code/public/local/mcp/tests/external_test.php`
  - **Точка правки:** `execute()`, строки 253–267 (цикл `foreach ($sectioncminfo as $cmid)`).
  - **Строк изменяется:** ~18
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:**
    - Новый метод: `protected static function index_existing_modules(object $modinfo, array $sectioncminfo): array`
    - Возвращает мапу `ключ "mb_strtolower(trim(modname)) . '|' . trim(name)" => список cm_info` (FIFO, как сейчас).
    - Внутри: `$modinfo->get_cm()` с try/catch `\moodle_exception` → `error_log` + `continue`; `null` → `continue`.
    - В `execute()` вместо цикла: `$existingcmlist = self::index_existing_modules($freshmodinfo, (array) $sectioncminfo);`
    - Тест: regression-тест, подтверждающий FIFO-матчинг дубликатов имён в режиме `replace`.
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +` и `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

- [x] **Шаг 2:** Вынести `delete_leftover_modules()` — удаление несоответствующих модулей + дописка failed-delete cmids.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (847 строк)
  - **Точка правки:** `execute()`, строки 338–365.
  - **Строк изменяется:** ~30
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:**
    - `protected static function delete_leftover_modules(array $existingcmlist, array &$orderedcmids, array &$warnings, int &$modulesdeleted): void`
    - Тело: двойной `foreach` по `$existingcmlist` → `course_delete_module()`; при `\moodle_exception` — `error_log`, `$faileddeletecmids[]`, warning `populatemoddeletefailed`; затем дописка `$faileddeletecmids` в `$orderedcmids` (без дублей, как сейчас).
  - **Зависимости:** шаг 1
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +` и `... vendor/bin/phpunit public/local/mcp/tests/external_test.php`

- [x] **Шаг 3:** Вынести `resolve_and_prepare_section()` — разрешение/создание секции, обновление метаданных, перезагрузка списка.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (847 строк)
  - **Точка правки:** `execute()`, строки 178–230.
  - **Строк изменяется:** ~55
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:**
    - `protected static function resolve_and_prepare_section(int $sectionnum, string $name, string $summary, int $visible, int $index, int $courseid, object $course, array &$allsections, array &$warnings): array`
    - Возврат: `['section' => ?object, 'failure' => ?array]`; `section===null && failure===null` = «skip» (warning `populatesectionnotfound` уже добавлен в `$warnings` внутри метода).
    - `&$warnings` добавлен в сигнатуру, т.к. внутри метода добавляется warning `populatesectionnotfound` (код alphanumeric, без `_`).
    - Логика: `self::resolve_section()` → при `false` и `$sectionnum<0` создать через `course_create_section()`; при `false` и `$sectionnum>=0` — записать warning `populatesectionnotfound` и вернуть skip; обновить метаданные через `course_update_section()`; перезагрузить `$allsections = self::load_sections($courseid)` (по ссылке).
    - `return self::failure(...)` в этом блоке заменяется на `['failure' => self::failure(...)]`; в `execute()` — `if ($result['failure'] !== null) { return $result['failure']; }` и `if ($result['section'] === null) { continue; }`.
  - **Зависимости:** шаг 2
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +` и `... vendor/bin/phpunit public/local/mcp/tests/external_test.php`

- [x] **Шаг 4:** Вынести `process_module()` — диспетчер create/update одного модуля схемы.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (847 строк)
  - **Точка правки:** `execute()`, строки 270–335 (цикл `foreach ($modules …)`).
  - **Строк изменяется:** ~65
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:**
    - `protected static function process_module(object $course, object $section, array $module, string $mode, array &$existingcmlist, array &$orderedcmids, array &$modulereport, array &$warnings, int &$modulescreated, int &$modulesupdated, int $index, int $mindex): ?array`
    - Возвращает `?array` — failure-payload для короткого замыкания (`null` = успех). Тело повторяет текущую логику: нормализация, FIFO-матч в replace-режиме, `self::update_module()`/`self::create_module()` с их try/catch, инкремент счётчиков, заполнение `$orderedcmids[]` и `$modulereport[]`.
    - В `execute()` цикл сворачивается до: `$failure = self::process_module(...); if ($failure !== null) { return $failure; }`.
  - **Зависимости:** шаг 3
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +` и `... vendor/bin/phpunit public/local/mcp/tests/external_test.php`

- [x] **Шаг 5:** Вынести `update_quiz_module()` — ветка quiz в `update_module()`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (847 строк)
  - **Точка правки:** `update_module()`, строки 670–695.
  - **Строк изменяется:** ~25
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:**
    - `protected static function update_quiz_module(object $course, object $cm, string $name, string $intro, array $questionids, float $maxgrade, array &$warnings): array|false`
    - Тело: делегирование `\local_mcp\external\create_quiz::update_quiz(...)`; при `success` — проброс `$result['warnings']` и `return ['action'=>'updated','cmid'=>(int)$cm->id]`; при неудаче — warning `populatequizupdatefailed` и `false`.
    - В `update_module()` ветка `if ($modtype === 'quiz')` заменяется на `return self::update_quiz_module(...)`.
  - **Зависимости:** шаг 4
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +` и `... vendor/bin/phpunit public/local/mcp/tests/external_test.php`

- [x] **Шаг 6:** Вынести `create_quiz_module()` — ветка quiz в `create_module()`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (847 строк)
  - **Точка правки:** `create_module()`, строки 479–502.
  - **Строк изменяется:** ~23
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:**
    - `protected static function create_quiz_module(object $course, object $section, string $name, string $intro, array $questionids, float $maxgrade, array &$warnings): array|false`
    - Тело: делегирование `\local_mcp\external\create_quiz::execute(...)`; при `success` — `return ['cmid'=>(int)$result['cmid'], 'instance'=>(int)$result['quizid']]`; при неудаче — warning `populatequizfailed` и `false`.
    - В `create_module()` ветка `if ($modtype === 'quiz')` заменяется на `return self::create_quiz_module(...)`.
  - **Зависимости:** шаг 5
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +` и `... vendor/bin/phpunit public/local/mcp/tests/external_test.php`
