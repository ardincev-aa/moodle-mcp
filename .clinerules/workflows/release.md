# Релиз
(Роль: инженер релиза. Профиль исполнения: `cloud` — подходящая облачная модель, выбранная пользователем для версионирования и CHANGELOG; локальную не использовать. См. §7–§8 `.clinerules/db-and-workflow.md`.)

Подготовка релиза PHP-плагина `local_mcp` и Python MCP-сервера, включая **обязательный перед продом** прогон PHPUnit на MySQL 8.4 (staging). Коммиты/теги делает пользователь после ревью диффа (`.clinerules/db-and-workflow.md` §3); git-команды агентом не выполняются.

## Шаги
1. **Версии, CHANGELOG и архив задач (Docs):**
   - `moodle-code/public/local/mcp/version.php`: `$plugin->version = YYYYMMDDXX`, `$plugin->release = 'X.Y.Z'`.
   - `mcp-server/pyproject.toml` (при изменении версии обновить `uv lock` при необходимости) и `CHANGELOG.md`: новая секция `## [X.Y.Z] - YYYY-MM-DD`.
   - Проверить синхронность версий: `python3 .github/scripts/check_versions.py` (должен вернуть exit 0).
   - Перенести выполненные `[x]`-шаги из `TASKS.md` в `docs/tasks-archive.md` и очистить `TASKS.md`.
2. **PHP-проверки (`.clinerules/db-and-workflow.md` §4):** `php -l` → `phpcbf` → `phpcs --standard=moodle` по изменённым файлам; затем `find ... -exec php -l` по всему плагину.
3. **Обновление плагина и PHPUnit на PostgreSQL (dev, §4):**
   - `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive`
   - `docker compose exec -T -w /var/www/moodle moodle php admin/cli/purge_caches.php`
   - `docker compose exec -T -w /var/www/moodle moodle php public/admin/tool/phpunit/cli/init.php`
   - `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite` (весь сьют плагина).
4. **Python (§4):** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`.
5. **MySQL 8.4 (staging) — обязательный перед продом:**
   - **Предусловие:** в `staging/config.php` заданы `phpunit_*`-настройки (по образцу dev). Если их нет — **стоп** и сообщи пользователю: без них PHPUnit не запустится.
   - `docker compose -f docker-compose.staging.yml up -d --wait db-staging moodle-staging` (поднимает сервисы и дожидается `healthy`).
   - Первый запуск (staging уже установлен — `install_database.php` НЕ нужен, PHPUnit создаёт свою префиксную БД): `docker compose -f docker-compose.staging.yml exec -T -w /var/www/moodle moodle-staging php public/admin/tool/phpunit/cli/init.php`
   - Прогон PHPUnit плагина против staging-Moodle (MySQL): `docker compose -f docker-compose.staging.yml exec -T -w /var/www/moodle moodle-staging vendor/bin/phpunit --testsuite local_mcp_testsuite`.
6. **Итог:** сводка версий и фактических выводов проверок; команды для пользователя (не выполняй, строго в два этапа из-за `ci-gate` в `release-artifacts.yml`):
   - **Этап 1:** `git add ... && git commit -m "..." && git push origin main` — дождаться зелёного завершения `ci.yml` в GitHub Actions.
   - **Этап 2 (только после зелёного CI):** `git tag vX.Y.Z && git push origin vX.Y.Z`.

## Запрещено
- Выполнять `git commit`/`push`/`tag`/`reset` (делает пользователь).
- Считать релиз готовым без зелёного прогона на MySQL 8.4 (staging).
- Менять код вне версионирования/CHANGELOG в рамках релиза (правки — отдельными задачами).
