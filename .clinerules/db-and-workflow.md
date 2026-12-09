# Правила разработки и воркфлоу (PHP + Python MCP)

## 1. Совместимость БД: PostgreSQL (dev) -> MySQL/MariaDB (prod)
- Использовать ТОЛЬКО Moodle DML API (`$DB->get_records()`, `$DB->get_record()`, `get_fast_modinfo()`).
- Запрещены сырые SQL-запросы с `LIKE`, конкатенацией `||`, сравнением `TEXT`-полей через `=` в `WHERE` (использовать `$DB->sql_like()`, `$DB->sql_concat()`, `$DB->sql_compare_text()`).
- Избегать сложных `GROUP BY` в SQL — выбирать записи по числовым ID (`courseid`, `cmid`) и собирать/сортировать дерево в PHP.

## 2. Изоляция задач по слоям (для qwen4-35b-a3b)
- Одна задача в `TASKS.md` должна затрагивать строго один слой: либо PHP-плагин `local_mcp`, либо Python `mcp-server`, либо документацию. Не смешивать PHP и Python в одном коммите/задаче.

## 3. Обязательный чек-лист завершения задачи

### Если менялся PHP-плагин (`moodle-code/public/local/mcp/`):
1. Проверить синтаксис:
   `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`
2. Если менялись `db/services.php`, `db/access.php` или `version.php` — обновить плагин и переинициализировать PHPUnit:
   `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive`
   `docker compose exec -T -w /var/www/moodle moodle php admin/cli/purge_caches.php`
   `docker compose exec -T -w /var/www/moodle moodle php public/admin/tool/phpunit/cli/init.php`
3. Запустить PHPUnit:
   `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`

### Если менялся Python MCP-сервер (`mcp-server/`):
1. Прогнать линтер и тесты:
   `cd mcp-server && uv run ruff check . && uv run pytest`

## 4. Бюджет контекста локальной модели
- Целевой лимит контекста `qwen4-35b-a3b@iq2_s`: **65536 токенов**.
- Дефолтный лимит выдачи текста материалов курса (`max_chars`): **60000 символов**.
