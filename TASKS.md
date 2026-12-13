# Текущий план: релиз v0.4.3 (#33 — дубль категории при разном регистре, #34 — maxgrade при update quiz)

**Issue:** #33 #34
**Статус:** выполнено — релиз v0.4.3 готов к ревью пользователя (2026-12-13).

> Выполненные шаги 1–5 перенесены в `docs/tasks-archive.md` (запись от 2026-12-13, релиз v0.4.3).
> Код вне версионирования/CHANGELOG в рамках релиза не менялся.

## Итоговая проверка задачи (фактические выводы гейтов)

### dev (PostgreSQL 17)
- `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/version.php` → `No syntax errors detected in public/local/mcp/version.php`; `find public/local/mcp -name '*.php' -exec php -l {} +` → `No syntax errors detected ...` (без ошибок).
- `phpcs --standard=moodle public/local/mcp/version.php` → 4 легаси-ошибки на строках 1 и 17 (file docblock, `MOODLE_INTERNAL`); на изменённых строках 18/21 ошибок нет (§4: для существующего файла — отсутствие новых ошибок на затронутых строках).
- `php admin/cli/upgrade.php --non-interactive` → `-->local_mcp ++ Успешно (0,03 секунды)`, версия `2026121301` применена.
- `php public/admin/tool/phpunit/cli/init.php` → `PHPUnit test environment setup complete.`
- `vendor/bin/phpunit --testsuite local_mcp_testsuite` → `OK (67 tests, 508 assertions)`.
- `cd mcp-server && uv run ruff check .` → `All checks passed!`; `uv run pytest` → `108 passed in 0.49s`.

### staging (MySQL 8.4)
- `docker compose -f docker-compose.staging.yml ps` → `moodle-mcp-db-staging-1` (mysql:8.4) `Up (healthy)`, `moodle-mcp-moodle-staging-1` `Up` (контейнеры уже были подняты; `up -d --wait` не требовался).
- `staging/config.php`: `$CFG->phpunit_prefix = 'phpu_'`, `$CFG->phpunit_dataroot = '/var/www/phpunitdata'` (добавлены по образцу dev; конфиг локальный, в `.gitignore`).
- `php admin/cli/upgrade.php --non-interactive` → `-->local_mcp ++ Успешно (0,04 секунды)`.
- `php admin/cli/purge_caches.php` → без ошибок.
- `php public/admin/tool/phpunit/cli/init.php` → `PHPUnit test environment setup complete.` (`EXIT=0`).
- `vendor/bin/phpunit --testsuite local_mcp_testsuite` → `OK (67 tests, 508 assertions)`.

### Версии релиза
- PHP-плагин: `$plugin->version = 2026121301`, `$plugin->release = '0.4.3'`.
- Python MCP-сервер: `0.4.3` (`pyproject.toml`, `moodle_mcp.__version__`, `uv.lock`).

## Бэклог v0.5.0 (по итогам аудита)
- W2: `ensure_course.php` — регистронезависимый поиск `shortname`.
- W3: `import_xml.php` — единая нормализация категорий с NBSP.
- W4: `find_courses.php` — пагинация/ограничение выборки.
- W5: `get_course_structure.php` — отложенный `pdftotext`/N+1.
- W6: `populate_course.php` — `mod_book` API/инвалидация кэша.
