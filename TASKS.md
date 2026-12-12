# Текущий план: replace-режим — сохранение системных модулей и идемпотентность секций

**Issue:** #18

Задача (fix-bug): устранить два дефекта `local_mcp_populate_course` в `mode="replace"` на Moodle 5.1 + MySQL 8.4:
1) удаление системных/неуправляемых модулей секции (`qbank`, `forum` и любых вне `SUPPORTED_MODS`);
2) дубли именованных секций при повторном вызове (после перенумерации секций ядром).

Ограничения: только Moodle DML API / `add_moduleinfo` / `update_moduleinfo` / `course_update_section` (без сырого SQL);
`SUPPORTED_MODS` не расширяется; новых WS-полей и warning-кодов нет; `/split-file` не требуется — правки точечные (методы ≤150 строк).

Декомпозиция на 4 атомарных шага, все — слой PHP.
Шаги 1, 2 — `[CLOUD]`: правят `populate_course.php` (1094 строки) точечным `replace_in_file` по конкретным методам (§7–§8: облачная модель правит крупный файл напрямую).
Шаги 3, 4 — `local`: append-only правки `external_test.php`.

## PHP

- [x] **Шаг 1:** Не удалять системные/неуправляемые модули при `mode="replace"`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (1094 строки)
  - **Точка правки:** `index_existing_modules()`, строки 286–302 (guard после проверки `$existingcm === null`, строки 295–297); новый метод `preserved_module_cmids()` после строки 302; `execute()` replace-блок, строки 226–228 (засеять `$orderedcmids` сразу после `index_existing_modules()`).
  - **Строк изменяется:** ~30 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:**
    - `SUPPORTED_MODS` (строка 50) не меняется.
    - В `index_existing_modules()` перед построением ключа (строка 298) добавить:
      `if (!in_array(mb_strtolower(trim((string) $existingcm->modname)), self::SUPPORTED_MODS, true)) { continue; }`
      — модули вне белого списка не индексируются, не матчатся со схемой и потому не попадают в `delete_leftover_modules()`.
    - Новый метод `protected static function preserved_module_cmids(object $modinfo, array $sectioncminfo): array`
      — обходит `$sectioncminfo`, через `$modinfo->get_cm((int) $cmid)` (в try/catch `\moodle_exception`, skip при `null`) собирает `int[]` `cmid` модулей, чей `modname` НЕ входит в `SUPPORTED_MODS`.
    - В `execute()` сразу после `$existingcmlist = self::index_existing_modules(...)` (строка 227) засеять:
      `$orderedcmids = self::preserved_module_cmids($freshmodinfo, (array) $sectioncminfo);`
      (переменная уже инициализирована `[]` на строке 212) — чтобы `reorder_section_modules()` (строка 247) сохранил их в `course_sections.sequence`.
    - Системные модули сохраняются молча: без новых WS-полей и без warning-кодов. Порядок: сохранённые модули идут в начале `$orderedcmids`, управляемые из схемы добавляются после — они остаются в секции (порядок косметический).
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +` + `python3 .clinerules/tools/list_methods.py moodle-code/public/local/mcp/classes/external/populate_course.php` до/после (список после = список до + `preserved_module_cmids`)

- [x] **Шаг 2:** Идемпотентное разрешение именованных секций (без дублей).
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (1094 строки)
  - **Точка правки:** `resolve_section()`, строки 467–488 (имя первым); `resolve_and_prepare_section()`, строка 562 (регистронезависимый guard записи метаданных).
  - **Строк изменяется:** ~20 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:**
    - `resolve_section(int $sectionnum, string $name, array $allsections): object|false` — сигнатура неизменна.
      При `$name !== ''` **сначала** регистронезависимый матч по имени (`mb_strtolower(trim(...)) === $needle`), затем фолбэк на числовой `sectionnum` (`$sectionnum >= 0`).
      Причина: после `course_delete_section()` ядро перенумеровывает секции, numeric-ветка «первой» хватает чужую секцию и переименовывает её в уже занятое имя → дубль.
    - Явное создание отсутствующей секции (строки 515–540) сохраняется: нет матча по имени + `$sectionnum >= 0` → numeric-фолбэк + `course_create_sections_if_missing($course, range(1, max(1, (int) $sectionnum)))` + повторный `resolve_section()`.
    - Guard записи метаданных (строка 562): сравнение сделать регистронезависимым —
      `mb_strtolower(trim((string) $section->name)) !== mb_strtolower(trim($name))`
      (симметрично матчингу в `resolve_section()`), чтобы смена только регистра не вызывала лишний `course_update_section()`.
    - Итог: именованная секция всегда обновляется на месте; дубли имён при повторном populate не создаются.
  - **Зависимости:** нет
  - **Проверка:** `php -l` + `python3 .clinerules/tools/list_methods.py moodle-code/public/local/mcp/classes/external/populate_course.php` до/после (список после = список до)

- [x] **Шаг 3:** PHPUnit-тест сохранения системных модулей (`qbank`/`forum`) в секции 0.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/external_test.php` (2786 строк; append-only)
  - **Точка правки:** новый метод `test_populate_course_replace_preserves_system_modules()` перед финальной `}` класса (~строка 2786).
  - **Строк изменяется:** ~55 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - `$course = $this->getDataGenerator()->create_course()` (в PHPUnit `newsitems=0`, авто-форума нет), затем явно создать системные модули в секции 0:
      `create_module('forum', ['course' => $courseid, 'section' => 0])` и `create_module('qbank', ['course' => $courseid, 'section' => 0])`; зафиксировать их `cmid`.
    - `populate_course::execute($courseid, 'replace', [[ 'sectionnum' => 0, 'modules' => [['modname' => 'page', 'name' => 'Page', 'content' => '<p>x</p>']] ]])`, обернуть `external_api::clean_returnvalue(populate_course::execute_returns(), ...)`.
    - Assert: `success === true`; `$DB->record_exists('course_modules', ['id' => $forumcmid])` и то же для `$qbankcmid`; оба `cmid` присутствуют в `course_sections.sequence` секции 0; `modulesdeleted` не содержит системные модули (например, равно 0 при отсутствии управляемых лефтоверов).
    - Fallback при проблеме `create_module('qbank', ...)`: `$this->getDataGenerator()->get_plugin_generator('mod_qbank')`.
  - **Зависимости:** шаг 1
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

- [x] **Шаг 4:** PHPUnit-тест идемпотентности именованных секций.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/external_test.php` (2786 строк; append-only)
  - **Точка правки:** новый метод `test_populate_course_named_sections_idempotent()` перед финальной `}` класса.
  - **Строк изменяется:** ~45 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - `create_course()`; первый `populate_course::execute($courseid, 'replace', [[ 'sectionnum' => -1, 'name' => 'Module One', 'modules' => [page] ]])`.
    - Второй вызов с тем же именем в другом регистре: `'name' => 'module one'` (проверка регистронезависимого разрешения под `utf8mb4_unicode_ci`).
    - Assert: `success === true` в обоих; число секций курса (`count_records('course_sections', ['course' => $courseid])`) не выросло между вызовами; ровно одна секция с именем «Module One» (регистронезависимо, `mb_strtolower`); модуль обновлён на месте (`action === 'updated'`, `cmid` не изменился, дубль секции не создан).
  - **Зависимости:** шаг 2
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

## Итоговая проверка задачи

- `php -l` по всем файлам плагина.
- PHPUnit `public/local/mcp/tests/external_test.php` — полный прогон зелёный и с новыми тестами.
- Факты (системные модули не удаляются; имя секции матчится регистронезависимо и первым) промоутятся в `.clinerules/moodle-api-notes.md` (§15), затем `NOTES.md` сбрасывается к шаблону.
- CHANGELOG.md — записи о сохранении системных модулей и идемпотентности секций в `mode="replace"`.
