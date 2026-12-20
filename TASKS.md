# Текущий план: v0.11.1 — Access Control & Token Hardening

- [x] **Шаг 1:** Включить `restrictedusers => 1` для сервиса `mcp`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/db/services.php` (168), `moodle-code/public/local/mcp/db/upgrade.php` (~50), `moodle-code/public/local/mcp/version.php` (30)
  - **Точка правки:** `db/services.php` → `$services['mcp']['restrictedusers']` (строка 163); `db/upgrade.php` → `xmldb_local_mcp_upgrade()` (строки 35–46); `version.php` → `$plugin->version` (строка 27)
  - **Строк изменяется:** ~15 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `db/services.php`: `'restrictedusers' => 0` → `1` (сервис `mcp`). Семантика: при `restrictedusers=1` токен выдаётся только явно авторизованному в `external_services_users` пользователю (иначе `usernotallowed`); `mcp_service` уже авторизуется через `webservice::add_ws_authorised_user()` в `role_manager::ensure_service_user()`. `db/upgrade.php`: ветка `if ($oldversion < 2026122001) { $DB->set_field('external_services', 'restrictedusers', 1, ['shortname' => 'mcp']); upgrade_plugin_savepoint(true, 2026122001, 'local', 'mcp'); }` (идемпотентно, для существующих инсталляций). `version.php`: `$plugin->version` `2026122000` → `2026122001` (поле `release` остаётся `'0.11.0'` — его бамп в шаге 4).
  - **Ядро к проверке (`search_moodle_core`):** `\core_external\util::generate_token_for_current_user()` (семантика `restrictedusers`, `lib/external/classes/util.php`); `external_update_descriptions()` (применяет ли `restrictedusers` из `db/services.php` на upgrade — RAG-пробел, `lib/externallib.php` не в индексе). Не более 1 RAG-вызова.
  - **Зависимости:** нет
  - **Проверка:** `php -l` по трём файлам → `phpcbf`/`phpcs --standard=moodle` точечно → `php admin/cli/upgrade.php --non-interactive` + `purge_caches.php` + `admin/tool/phpunit/cli/init.php` → `vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [x] **Шаг 2:** PHPUnit-тест clamp `visible` (регресс Task 1)
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/populate_course_test.php` (2856, append-only)
  - **Точка правки:** `module_processor::update_module()` — clamp (строка 380), `set_coursemodule_visible()` (строки 441–443)
  - **Строк изменяется:** ~30 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** тест передаёт `visible => 5` и ассертит результирующий `course_modules.visible === 1` (clamped), и `visible => -1` → `0`; путь должен пройти через `set_coursemodule_visible()` с clamped значением. Новых `warningcode` нет.
  - **Ядро к проверке (`search_moodle_core`):** `set_coursemodule_visible()` (`course/lib.php`) — сигнатура/поведение. Не более 1 RAG-вызова.
  - **Зависимости:** нет
  - **Проверка:** `php -l` + `phpcs --standard=moodle` по тест-файлу → `vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [x] **Шаг 3:** PHPUnit-тест `mod/book:read` гейта (регресс Task 2)
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/content_test.php` (1075), `moodle-code/public/local/mcp/tests/course_query_test.php` (1608) — append-only
  - **Точка правки:** `get_module_content::execute()` — гейт `mod/book:read` (строки 197–203); `get_course_structure::execute()` (строки 307–312)
  - **Строк изменяется:** ~60 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** пользователь БЕЗ `mod/book:read` (но с `moodle/course:view`) получает warning `cmhidden` для модуля `book` в обоих WS; пользователь С `mod/book:read` — без предупреждения. Использовать существующие паттерны capability-гейтов из `content_test.php`/`course_query_test.php` (`role_assign` + `has_capability`). `warningcode` — существующий `cmhidden`.
  - **Ядро к проверке (`search_moodle_core`):** `get_capability_info()` / `has_capability()` (`lib/accesslib.php`) — что `mod/book:read` зарегистрирована, а `mod/book:view` нет. Не более 1 RAG-вызова.
  - **Зависимости:** нет
  - **Проверка:** `php -l` + `phpcs --standard=moodle` по тест-файлам → `vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [x] **Шаг 4:** Release v0.11.1
  - **Слой:** Docs
  - **Файлы:** `moodle-code/public/local/mcp/version.php` (release), `mcp-server/pyproject.toml`, `mcp-server/uv.lock`, `mcp-server/src/moodle_mcp/__init__.py`, `CHANGELOG.md`, `docs/tasks-archive.md`
  - **Строк изменяется:** ~40 (Release/bookkeeping — лимит 1–2 файла не действует)
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** `version.php`: `$plugin->release = '0.11.1'` (`$plugin->version` уже `2026122001` из шага 1); `pyproject.toml` `version = "0.11.1"` + `uv.lock` (moodle-mcp) + `__init__.py` `__version__ = "0.11.1"`. `CHANGELOG.md`: секция `## [0.11.1] - 2026-12-20` (НЕ добавлять `## [Unreleased]`); зафиксировать `restrictedusers=1`, backfill-тесты clamp-visible и mod/book:read, аудит-событие. `docs/tasks-archive.md`: запись v0.11.1. `python3 .github/scripts/check_versions.py` → `OK (0.11.1)`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 1
  - **Проверка:** `php -l` version.php → `python3 .github/scripts/check_versions.py` → `cd mcp-server && uv run ruff check . && uv run pytest` → `vendor/bin/phpunit --testsuite local_mcp_testsuite` → `uv lock --check`
