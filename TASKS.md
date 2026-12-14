# Текущий план: Этап 1 релиза v0.5.0 (синхронизация вики → Moodle)

> Мульти-issue план (#31, #32, W2, W3, W5, W6) — единый заголовок `**Issue:**` отсутствует по правилу «ровно один Issue».
> Все шаги — PHP-слой (WS-контракты и Python-клиент не меняются). Первый шаг — `local`, для `/next-task` переключить модель на `qwen4-35b-a3b`.

- [x] **Шаг 1 (#32):** capability-фикс загрузки черновых файлов
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/upload_draft_file.php` (195 строк)
  - **Точка правки:** `upload_draft_file::execute()` — строки 109–110
  - **Строк изменяется:** ~5 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `require_capability('moodle/user:manageownfiles', \context_user::instance($USER->id))` вместо `context_system::instance()`. `validate_context` оставить на `context_system` (гейт токена). `execute_parameters()`/`execute_returns()` и коды `warningcode` не меняются.
  - **Ядро к проверке (`search_moodle_core`):** capability `moodle/user:manageownfiles` (`lib/db/access.php`, contextlevel `CONTEXT_USER`) — если индекс не покрывает, расширить `TARGET_PATHS`
  - **Зависимости:** нет
  - **Проверка:** `php -l` + `phpcbf`/`phpcs --standard=moodle` (точечно) + `vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 2 (фундамент):** единый ключ коллации `content_helper::collation_key()`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/content_helper.php` (305 строк), `moodle-code/public/local/mcp/classes/external/find_or_create_category.php` (261 строк)
  - **Точка правки:** новый метод `content_helper::collation_key()`; делегирование в `find_or_create_category::category_name_key()` — строки 241–243
  - **Строк изменяется:** ~15 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `public static function collation_key(string $name): string` → `\core_text::strtolower(trim(str_replace("\u{00A0}", ' ', $name)))`. `category_name_key()` становится тонкой обёрткой над `collation_key()` (поведение не меняется).
  - **Ядро к проверке (`search_moodle_core`):** `core_text::strtolower` (паритет регистра)
  - **Зависимости:** нет
  - **Проверка:** `php -l` + `phpcbf`/`phpcs` (точечно) + `vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 3 (W3):** NBSP-нормализация категорий в `import_xml`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/import_xml.php` (621 строк)
  - **Точка правки:** `import_xml::find_existing_category_id()` — строки 523–567 (сравнения `mb_strtolower(trim(...))` на строках 546 и 556)
  - **Строк изменяется:** ~10 (≤150)
  - **Модель:** local (точечный багфикс одного метода)
  - **Риск:** medium
  - **Контракт:** заменить `mb_strtolower(trim(...))` на `\local_mcp\content_helper::collation_key(...)` для имени `top` и вложенных сегментов (NBSP → пробел, паритет с MySQL PAD SPACE/регистром). Выборка кандидатов — по числовым `contextid`+`parent` (без LIKE), сравнение в PHP.
  - **Ядро к проверке (`search_moodle_core`):** `question_get_top_category()` (`lib/questionlib.php`), `qformat_default::split_category_path()`/`create_category_path()` (`question/format.php`)
  - **Зависимости:** шаг 2
  - **Проверка:** `php -l` + `phpcbf`/`phpcs` (точечно) + `vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 4 (W2 + #31):** коллационный паритет `shortname` + перенос категории в `ensure_course`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/ensure_course.php` (259 строк)
  - **Точка правки:** `ensure_course::execute()` — поиск (строка 153) и ветка обновления/переноса (строки 190–206)
  - **Строк изменяется:** ~40 (≤150)
  - **Модель:** local
  - **Риск:** high
  - **Контракт:** (1) shortname — двухпроходный поиск: точное `trim() === shortname` → коллационное `collation_key() === collation_key()`; кандидатов выбирать по числовым id (SITEID исключить), фильтр в PHP без регистрозависимого SQL. (2) перенос — при `(int)$existing->category !== (int)$categoryid` → `require_capability('moodle/course:changecategory', $cctx)` и `move_courses([$existing->id], $categoryid)` (двигает `course.category` + `context->update_moved()` + событие). Метаданные (fullname/summary) обновлять через `update_course()` **без** поля `category`.
  - **Ядро к проверке (`search_moodle_core`):** `move_courses()` (`course/lib.php`), `update_course()` (не двигает контекст при смене `category`), `core_course_category::get()`
  - **Зависимости:** шаг 2
  - **Проверка:** `php -l` + `phpcbf`/`phpcs` (точечно) + `vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 5 (W5):** отложенный `pdftotext` в `get_course_structure`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/get_course_structure.php` (446 строк)
  - **Точка правки:** `get_course_structure::evaluate_module_content_support()` — ветка `resource`, строки 332–347
  - **Строк изменяется:** ~25 (≤150)
  - **Модель:** local (точечная правка одного метода)
  - **Риск:** medium
  - **Контракт:** не вызывать `content_helper::extract_resource_text()` при инспекции структуры. `supported` — по `is_supported_file()`; `char_count_estimate` — дешёвая оценка: для `txt/md/html` — чтение контента напрямую (без subprocess), для `docx/pdf` — `0` (неизвестно). `pdftotext` запускается только в `get_module_content`. Семантика поля — эвристика (обновить PHPDoc).
  - **Ядро к проверке (`search_moodle_core`):** `нет` (используется только собственный `content_helper`); при необходимости `stored_file::get_content()` (`lib/filestorage/stored_file.php`)
  - **Зависимости:** нет
  - **Проверка:** `php -l` + `phpcbf`/`phpcs` (точечно) + `vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 6 (W6):** корректный сброс кэша глав `mod_book` при replace
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (1317 строк)
  - **Точка правки:** `populate_course::add_book_chapters()` (строки 984–1027) и `populate_course::sync_book_chapters()` (строки 1226–1272) — ручной `$DB->set_field('book', 'revision', ...)`
  - **Строк изменяется:** ~20 (≤150)
  - **Модель:** local (точечный багфикс, 2 однотипных метода)
  - **Риск:** medium
  - **Контракт:** заменить ручной bump `book.revision` на штатный API `mod_book` (`book_update_instance()` из `mod/book/lib.php`) и/или `course_modinfo::purge_course_module_cache()` + `rebuild_course_cache($courseid, false, true)`. Устранить двойной bump (в `update_module()` `update_moduleinfo()` уже вызывает `book_update_instance()`). Учесть: `book_preload_chapters()` читает БД напрямую, MUC-кэша глав нет — инвалидация нужна для content-кэша `core/coursemodinfo`.
  - **Ядро к проверке (`search_moodle_core`):** `book_update_instance()` (`mod/book/lib.php`), `book_preload_chapters()` (`mod/book/locallib.php`), `book_get_coursemodule_info()`, `course_modinfo::purge_course_module_cache()` / `rebuild_course_cache()` (`lib/modinfolib.php`). Если индекс не покрывает `mod/book/lib.php` — расширить `TARGET_PATHS`.
  - **Зависимости:** нет
  - **Проверка:** `php -l` + `phpcbf`/`phpcs` (точечно) + `vendor/bin/phpunit --testsuite local_mcp_testsuite`

## Тесты (в `tests/external_test.php`, append-mostly — вне `/split-file`)
- Шаг 1 — `test_upload_draft_file_non_admin_user()`.
- Шаг 3 — `test_import_xml_category_nbsp_case_dedup()`.
- Шаг 4 — `test_ensure_course_shortname_collation_parity()` + ассерт на смену context path в `test_ensure_course_moves_course_between_categories`.
- Шаг 5 — обновить `test_get_course_structure_resource_char_estimate()` под новую семантику `char_count_estimate`.
- Шаг 6 — `test_populate_course_book_replace_bumps_revision()`.

## Финализация (§16)
- После зелёных проверок — перенос подтверждённых фактов в `.clinerules/moodle-api-notes.md` (move_courses semantics, `moodle/user:manageownfiles` = CONTEXT_USER, `book.revision`/content-cache).
- `[x]` шаги архивировать в `docs/tasks-archive.md`; `NOTES.md` держать ≤150 строк.
