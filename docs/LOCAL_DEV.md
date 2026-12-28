# Локальная разработка и локальный стенд

Документ описывает **локальное** окружение разработки Moodle MCP (Docker, PHPUnit, pytest, локальный запуск MCP-сервера, RAG ядра). Развёртывание на боевых серверах — `docs/DEPLOYMENT.md`.

## 1. Стек Docker Compose

| Стенд | Compose | Moodle | БД | Порт |
|---|---|---|---|---|
| dev (основной) | `docker-compose.yml` | сервис `moodle` (PHP+Apache, `./moodle-code/public` → `/var/www/moodle`) | PostgreSQL 17 | `localhost:8080` |
| staging (локальная проверка MySQL-совместимости) | `docker-compose.staging.yml` | сервис `moodle-staging` | MySQL 8.4 (`utf8mb4_unicode_ci`, `ONLY_FULL_GROUP_BY`, `PAD SPACE`) | `localhost:8081` |

- Плагин: `moodle-code/public/local/mcp` (монтируется в контейнер). Файл `moodle-code/Dockerfile` ставит `poppler-utils` (нужен `pdftotext` для `.pdf`).
- Фактическая версия ядра — `moodle-code/public/version.php` (сейчас **5.3.2**, ветка `503`).
- `staging/config.php` создаётся из `staging/config.php.example` и в Git не коммитится; для PHPUnit в нём заданы `phpunit_prefix`/`phpunit_dataroot`.
- staging — это **локальный** стенд для отлова MySQL-специфики (`ONLY_FULL_GROUP_BY`, регистронезависимая коллация), а не боевой сервер.

```bash
docker compose up -d --wait moodle
docker compose -f docker-compose.staging.yml up -d --wait db-staging moodle-staging
```

## 2. Проверки PHP (dev и staging)

По каждому изменённому PHP-файлу плагина:

```bash
docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/<файл>
docker compose exec -T -w /var/www/moodle moodle phpcbf --standard=moodle public/local/mcp/<файл>
docker compose exec -T -w /var/www/moodle moodle phpcs --standard=moodle public/local/mcp/<файл>
```

После изменения `db/services.php`, `db/access.php`, `version.php`:

```bash
docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive
docker compose exec -T -w /var/www/moodle moodle php admin/cli/purge_caches.php
docker compose exec -T -w /var/www/moodle moodle php public/admin/tool/phpunit/cli/init.php
```

PHPUnit по всему сьюту плагина:

```bash
# dev (PostgreSQL 17)
docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite

# staging (MySQL 8.4) — обязателен перед релизом
docker compose -f docker-compose.staging.yml exec -T -w /var/www/moodle moodle-staging php public/admin/tool/phpunit/cli/init.php
docker compose -f docker-compose.staging.yml exec -T -w /var/www/moodle moodle-staging vendor/bin/phpunit --testsuite local_mcp_testsuite
```

## 3. Проверки Python

```bash
cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest
```

Тесты используют `httpx.MockTransport` и не обращаются к сети.

## 4. Запуск MCP-сервера локально

```bash
cd mcp-server && uv sync
```

`mcp-server/.env` (шаблон — `mcp-server/.env.example`):

```env
MOODLE_URL=http://localhost:8080
MOODLE_TOKEN=<постоянный токен сервиса mcp>
MOODLE_SERVICE=mcp
```

- `stdio` (по умолчанию): `uv run moodle-mcp` запускается MCP-клиентом.
- `streamable-http`: `MCP_TRANSPORT=streamable-http MCP_HOST=127.0.0.1 MCP_PORT=8000 uv run moodle-mcp`. Вне loopback (`127.0.0.1`/`localhost`/`::1`) обязателен `MCP_AUTH_TOKEN`, иначе сервер не стартует.
- Транспорт настраивается env или CLI-флагами: `MCP_TRANSPORT`, `MCP_HOST`, `MCP_PORT`, `MCP_PATH`, `MCP_MAX_REQUEST_BODY_SIZE`.

Конфигурации для MCP-клиентов (`stdio`/`streamable-http`, заголовок `Authorization`, проверка подключения) — в `docs/MCP_CLIENTS.md`.

## 5. Локальный Docker-тест MCP-сервера (Linux vs WSL2 / Docker Desktop)

`MOODLE_URL` обязан посимвольно совпадать с `$CFG->wwwroot`: при несовпадении хоста ядро Moodle отвечает `303 See Other` на `wwwroot` вместо JSON.

- **Нативный Linux:** работает `network_mode: host` — контейнер видит `localhost:8081` хоста, порт `8000` слушает хост.
- **Docker Desktop / WSL2:** `localhost` внутри контейнера — это сам контейнер, а `network_mode: host` публикует порт внутри VM `linuxkit`. Используйте `docker-compose.mcp.yml` (bridge `127.0.0.1:8000:8000` + сервис `moodle-relay` с `relay/nginx.conf` в `network_mode: service:moodle-mcp`, который проксирует `localhost:8081` → `moodle-staging`, сохраняя `Host: localhost:8081`).
- Проще всего — запускать MCP-сервер на хосте (`uv run moodle-mcp`, `MCP_TRANSPORT=streamable-http`).

`docker-compose.mcp.yml` (с relay) ориентирован на локальный WSL2-стенд; production-развёртывание использует собственный compose без relay — см. `docs/DEPLOYMENT.md`.

## 6. RAG ядра Moodle (`moodle-rag`)

- `.tools/moodle-rag/` — tree-sitter + LanceDB, MCP-сервер `moodle-rag`, инструмент `search_moodle_core(query, limit)`; каталог в `.gitignore`.
- Пересборка индекса после изменения `TARGET_PATHS` в `indexer.py`:

```bash
cd .tools/moodle-rag && uv run python indexer.py
```

## 7. Диагностика локальных проблем

| Симптом | Причина | Решение |
|---|---|---|
| `303 See Other` на `$CFG->wwwroot`, `ConnectError`, ошибка парсинга JSON | `MOODLE_URL` ≠ `wwwroot` (хост/схема/порт) | Привести `MOODLE_URL` в точное соответствие с `wwwroot`; проверить заголовок `Host` в relay |
| Порт `8000` не виден на `localhost` (Docker Desktop / WSL2) | `network_mode: host` публикует порт внутри VM `linuxkit` | bridge-режим `127.0.0.1:8000:8000` или запуск через `uv`/`systemd` на хосте |
| `invalidparameter` в ответе Moodle | Клиент передал булевы параметры как `true`/`false` | Обновить `mcp-server` (сериализация `PARAM_BOOL` через `normalize_ws_bool()` → `1`/`0`) |
| `pdf`-материалы пусты | Нет `pdftotext` или файл > 15 МБ | Проверить `poppler-utils` в образе Moodle |
