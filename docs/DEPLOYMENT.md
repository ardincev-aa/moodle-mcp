# Развёртывание в production (боевые серверы)

Руководство описывает выкладку **Moodle MCP** на боевые серверы: установку плагина `local_mcp`, настройку сервисного пользователя Moodle, запуск Python MCP-сервера (Docker или `systemd`), критическое правило совпадения `MOODLE_URL` с `$CFG->wwwroot`, обновление релизов и smoke-проверку.

> Локальное окружение разработки (Docker dev/staging, PHPUnit, RAG, локальный запуск MCP-сервера) — `docs/LOCAL_DEV.md`. Этот документ касается только production.

## 1. Требования и размещение

Компоненты размещаются раздельно и взаимодействуют только по сети:

```text
+---------------------------+     MCP streamable-http      +--------------------------+
|  MCP-клиент / AI-агент    | <--------------------------> |  moodle-mcp (контейнер)  |
|  (Cline / Harness / др.)  |   http://127.0.0.1:8000/mcp   |  Python 3.14 + MCPServer |
+---------------------------+                              |  uv / Uvicorn            |
                                                           +------------+-------------+
                                                                        | Moodle REST API
                                                                        | (HTTPS, token)
                                                                        v
                                                           +--------------------------+
                                                           |  Moodle 5.3+             |
                                                           |  PHP 8.3 / 8.4           |
                                                           |  плагин local_mcp        |
                                                           +------------+-------------+
                                                                        |
                                                                        v
                                                           +--------------------------+
                                                           |  MySQL 8.4 / PostgreSQL 17
                                                           +--------------------------+
```

| Компонент | Требования | Примечание |
|---|---|---|
| Moodle | 5.3+ (проверено на 5.3.2), PHP 8.3 / 8.4, MySQL 8.4 или PostgreSQL 17 | Плагин `local_mcp` — в `<moodle-root>/public/local/mcp` |
| Плагин `local_mcp` | Moodle 5.3+; `pdftotext` (`poppler-utils`) для чтения `.pdf` | Предоставляет веб-сервис `mcp` |
| `moodle-mcp` (MCP-сервер) | Python 3.11+ (образ — Python 3.14), `uv` | Транспорт `streamable-http` (endpoint `/mcp`) |
| MCP-клиент | Поддержка `streamable-http` | Подключается к `http://<host>:8000/mcp` |

- Moodle-хост и контейнер `moodle-mcp` могут быть на одной машине или на разных серверах — серверу MCP нужен только сетевой доступ к `MOODLE_URL` по HTTPS.
- MCP-сервер **не вызывает внешнюю LLM**: вопросы формирует агент-клиент, сервер их валидирует, собирает XML и вызывает Moodle REST API.

## 2. Критическое правило: `MOODLE_URL` = `$CFG->wwwroot`

Значение `MOODLE_URL` в `.env` MCP-сервера **обязано посимвольно совпадать** с `$CFG->wwwroot` Moodle: та же схема, хост, порт и базовый путь (без завершающего слэша).

**Почему это критично.** Ядро Moodle строит URL внутри REST-обработчиков по `$CFG->wwwroot`. Если запрос пришёл на другой хост (внутренний IP, `host.docker.internal`, внутренний домен без проброса `Host`), вместо JSON-ответа Web Service Moodle возвращает **`303 See Other`** с редиректом на `$CFG->wwwroot`. `httpx` идёт по редиректу, получает HTML и падает с `ConnectError`/ошибкой парсинга JSON при исправных сети и токене.

Проверка перед запуском:

```bash
grep "wwwroot" config.php
grep "MOODLE_URL" mcp-server/.env
# Значения должны быть идентичны, например: https://example.com
```

Рекомендуемая схема production:

- Moodle доступен снаружи по `https://example.com`, и `$CFG->wwwroot = 'https://example.com'`.
- В `.env` MCP-сервера: `MOODLE_URL=https://example.com`.
- Контейнер `moodle-mcp` в bridge-режиме, публикация порта только на loopback: `ports: ["127.0.0.1:8000:8000"]`.
- Снаружи MCP-сервер закрыт reverse-proxy (Nginx/Caddy) с TLS и IP-фильтрацией MCP-клиентов:

```nginx
server {
    listen 443 ssl;
    server_name mcp.example.com;

    ssl_certificate     /etc/letsencrypt/live/mcp.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/mcp.example.com/privkey.pem;

    # IP-фильтрация клиентов MCP (пример)
    allow 203.0.113.0/24;
    deny  all;

    location /mcp {
        proxy_pass http://127.0.0.1:8000/mcp;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        # streamable-http может использовать SSE/стриминг
        proxy_buffering off;
        proxy_read_timeout 3600s;
    }
}
```

Контейнер ходит в Moodle по внешнему `https://example.com` — имя хоста совпадает с `wwwroot`, редиректа `303` не возникает.

## 3. Настройка Moodle (плагин `local_mcp`)

### 3.1 Установка плагина

* **Способ А (веб-интерфейс из релиза — рекомендуется):**
  1. Скачайте `local_mcp_vX.Y.Z.zip` из **Assets** [GitHub Releases](https://github.com/ardincev-aa/moodle-mcp/releases/) (внутри архива корневой каталог `mcp/`).
  2. *Site administration -> Plugins -> Install plugins*, загрузите ZIP и завершите обновление БД.
* **Способ Б (CLI из архива или репозитория):**
  1. Распакуйте в `<moodle-root>/public/local/mcp`.
  2. Завершите установку/обновление и очистите кэши:

  ```bash
  php public/admin/cli/upgrade.php --non-interactive
  php public/admin/cli/purge_caches.php
  ```

  3. Каталог `public/local/mcp` должен быть доступен веб-серверу только на чтение; на сервере Moodle должен быть установлен `pdftotext` (`poppler-utils`) для чтения `.pdf`-материалов.

### 3.2 Включение веб-сервисов и сервисный пользователь

Все три способа используют один набор из 34 capability (роль `mcp_service`, `role_manager`).

* **Способ А — UI-мастер (рекомендуется):** *Site administration -> Plugins -> Local plugins -> MCP service account setup* (`/local/mcp/setup.php`, право `moodle/site:config`). Показывает 5 проверок (веб-сервисы, REST, сервис `mcp`, 34 capability роли, пользователь и токен) и предлагает действия: синхронизировать роль, включить веб-сервисы, создать/перевыпустить сервисного пользователя. Токен показывается **однократно** вместе с готовым блоком `.env`.
* **Способ Б — CLI из плагина:**

  ```bash
  # проверить состояние (без изменений)
  php public/local/mcp/cli/setup_service_user.php --check
  # настроить всё и напечатать блок .env (токен показывается один раз)
  php public/local/mcp/cli/setup_service_user.php
  # опции: --username, --service, --rotate-token, --iprestriction, --validuntil
  ```

  При установке/обновлении плагина роль `mcp_service` с 34 capability создаётся автоматически (`db/install.php`, `db/upgrade.php`); пользователь, токен и включение веб-сервисов — только через мастер/CLI.
* **Способ В — вручную:**
  1. Включите веб-сервисы (*Site administration -> Advanced features -> Enable web services*) и протокол **REST** (*Site administration -> Server -> Web services -> Manage protocols*).
  2. Создайте выделенную сервисную учётную запись (например, `mcp_service`); не используйте суперадминистратора `admin`.
  3. Назначьте сервисному пользователю роль `mcp_service` (уровни контекста `CONTEXT_SYSTEM`, `CONTEXT_COURSECAT`, `CONTEXT_COURSE`; создаётся при установке плагина или кнопкой синхронизации мастера). Минимальный набор capability:

   | Группа | Capability |
   |---|---|
   | Управление курсами и категориями | `moodle/course:create`, `moodle/course:update`, `moodle/course:changecategory`, `moodle/course:manageactivities`, `moodle/course:movesections`, `moodle/course:sectionvisibility`, `moodle/category:manage`, `moodle/category:viewhiddencategories` |
   | Создание модулей | `mod/label:addinstance`, `mod/page:addinstance`, `mod/book:addinstance`, `mod/quiz:addinstance`, `mod/resource:addinstance`, `mod/url:addinstance`, `mod/assign:addinstance` |
   | Банк вопросов и тесты | `moodle/question:add`, `moodle/question:useall`, `moodle/question:viewall`, `moodle/question:managecategory`, `mod/quiz:manage`, `mod/quiz:viewreports` |
   | Чтение курсов и материалов | `moodle/course:view`, `moodle/course:viewhiddencourses`, `moodle/course:viewhiddenactivities`, `moodle/course:viewhiddensections`, `moodle/course:ignoreavailabilityrestrictions`, `mod/page:view`, `mod/quiz:view`, `mod/resource:view`, `mod/url:view`, `mod/assign:view`, `mod/qbank:view` |
   | Загрузка draft-файлов | `moodle/user:manageownfiles` |
   | Веб-сервисы | `webservice/rest:use` |

   Примечания:
   - `moodle/course:viewhiddenactivities` обязательна для импорта вопросов: системный банк `mod_qbank` создаётся скрытым, а `import_xml::execute()` валидирует его контекст;
   - `booktool/importhtml:import` не требуется: главы книг создаются плагином напрямую через API `book_chapters`;
   - `mod/*:view` перечислены явно, т.к. роль `user` не содержит `mod/quiz:view`, `mod/assign:view`, `mod/qbank:view`.
  4. Включите сервис **`mcp`** (shortname `mcp`, компонент `local_mcp`, содержит все функции `local_mcp_*`) и добавьте сервисного пользователя в **Authorised users**.
  5. Выпустите постоянный токен (*Site administration -> Server -> Web services -> Manage tokens* либо через мастер/CLI).

Мастер/CLI печатают `MOODLE_URL`, `MOODLE_TOKEN`, `MOODLE_SERVICE` — перенесите их в `mcp-server/.env` (вне Git). Токен не сохраняется и показывается один раз.

### 3.3 Безопасность

- **Ограничьте IP-адреса токена** (`Allowed IP addresses` в настройках токена): только адреса/подсети сервера MCP.
- В production **обязателен HTTPS** и для Moodle (`$CFG->wwwroot = 'https://...'`), и для MCP-сервера (TLS на reverse-proxy): REST-токен передаётся в каждом запросе.
- Храните `MOODLE_TOKEN` только в `.env`/секретах (`.env` в `.gitignore`), регулярно ротируйте токен.
- **`MCP_AUTH_TOKEN` обязателен для `streamable-http` вне loopback:** при `MCP_HOST` ≠ `127.0.0.1`/`localhost`/`::1` сервер без токена не стартует. Клиент передаёт `Authorization: Bearer <MCP_AUTH_TOKEN>`.
- **`RESOURCE_ROOT`** ограничивает локальное чтение файлов (`file_path` в `build_or_update_course`/`upload_course_resource`/`update_module`): путь резолвится и обязан лежать внутри каталога, иначе `resourcerootdenied`. Пустой `RESOURCE_ROOT` отключает чтение с диска (файл передаётся через `filename` + `file_content_base64`).


## 4. Развёртывание `mcp-server`

### 4.1 Docker (рекомендуется — без клонирования репозитория)

Готовый образ публикуется в GitHub Container Registry: `ghcr.io/ardincev-aa/moodle-mcp:v0.10.1` (база `ghcr.io/astral-sh/uv:python3.14-trixie-slim`, непривилегированный `appuser`, `streamable-http` на порту `8000`). Клонировать репозиторий и собирать образ на сервере не нужно.

1. Создайте `/opt/moodle-mcp` и `.env` (по шаблону `mcp-server/.env.example`):

```bash
mkdir -p /opt/moodle-mcp && cd /opt/moodle-mcp

cat << 'EOF' > .env
MOODLE_URL=https://example.com
MOODLE_TOKEN=ваш_боевой_токен
MOODLE_SERVICE=mcp
MCP_TRANSPORT=streamable-http
MCP_HOST=0.0.0.0
MCP_PORT=8000
MCP_PATH=/mcp
MCP_MAX_REQUEST_BODY_SIZE=26214400
MCP_AUTH_TOKEN=длинный_случайный_токен
EOF
```

2. Создайте `docker-compose.yml` (production-вариант без relay) и запустите:

```bash
cat << 'EOF' > docker-compose.yml
name: moodle-mcp-prod
services:
  moodle-mcp:
    image: ghcr.io/ardincev-aa/moodle-mcp:v0.10.1
    container_name: moodle-mcp
    ports:
      - "127.0.0.1:8000:8000"
    env_file:
      - ./.env
    restart: unless-stopped
EOF

docker compose up -d
docker compose ps
docker compose logs -f --tail=100
```

Без compose:

```bash
docker run -d --name moodle-mcp --restart unless-stopped \
  --env-file ./.env -p 127.0.0.1:8000:8000 ghcr.io/ardincev-aa/moodle-mcp:v0.10.1
```

### 4.2 Переменные окружения (эталон — `mcp-server/.env.example`)

| Переменная | Обязательна | По умолчанию | Описание |
|---|---|---|---|
| `MOODLE_URL` | да | — | Базовый URL Moodle **без завершающего слэша**; посимвольно равен `$CFG->wwwroot` |
| `MOODLE_TOKEN` | да | — | Постоянный REST-токен сервиса `mcp` |
| `MOODLE_SERVICE` | да | `mcp` | Shortname WS-сервиса плагина `local_mcp` |
| `MCP_TRANSPORT` | нет | `stdio` (`streamable-http` в Dockerfile) | `stdio`, `streamable-http` или `sse` |
| `MCP_HOST` | нет | `127.0.0.1` (`0.0.0.0` в Dockerfile) | Интерфейс привязки для `streamable-http` |
| `MCP_PORT` | нет | `8000` | Порт для `streamable-http` |
| `MCP_PATH` | нет | `/mcp` | Путь HTTP-endpoint |
| `MCP_MAX_REQUEST_BODY_SIZE` | нет | `26214400` (25 МиБ) | Лимит тела запроса, байт (запас под файлы ≤ 15 МБ в base64) |
| `MCP_AUTH_TOKEN` | да вне loopback | — | Bearer-токен для `streamable-http` (`Authorization: Bearer <token>`) |
| `RESOURCE_ROOT` | нет | — (чтение файлов отключено) | Корневой каталог для локальных `file_path` ресурсов |

### 4.3 Альтернатива: `systemd` unit на хосте

Если Docker не используется (на хосте Python 3.11+ и `uv`; перед первым запуском `uv sync` в `mcp-server/`):

```ini
# /etc/systemd/system/moodle-mcp.service
[Unit]
Description=Moodle MCP Server (streamable-http)
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=moodle-mcp
Group=moodle-mcp
WorkingDirectory=/opt/moodle-mcp/mcp-server
EnvironmentFile=/opt/moodle-mcp/mcp-server/.env
ExecStart=/usr/local/bin/uv run --no-dev moodle-mcp --transport streamable-http --host 127.0.0.1 --port 8000
Restart=on-failure
RestartSec=5

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now moodle-mcp
sudo systemctl status moodle-mcp
```

Для удалённого доступа к такому серверу также нужен reverse-proxy с TLS.

## 5. Обновление релизов, smoke-проверка и диагностика

Чеклист после выхода нового релиза:

1. **Обновить плагин Moodle** (если изменился `local_mcp`): загрузить новый `local_mcp_vX.Y.Z.zip` через веб-интерфейс или распаковать в `public/local/mcp`, затем:

   ```bash
   php public/admin/cli/upgrade.php --non-interactive
   php public/admin/cli/purge_caches.php
   ```

2. **Обновить тег образа и перезапустить MCP-сервер** в `/opt/moodle-mcp/docker-compose.yml` (заменить `vX.Y.Z`) и выполнить:

   ```bash
   cd /opt/moodle-mcp
   docker compose pull
   docker compose up -d
   docker compose ps
   ```

3. **Smoke HTTP-endpoint:** голый `GET /mcp` у MCPServer/Uvicorn не является валидным MCP-запросом и должен вернуть `400`/`405`/`406` — процесс поднялся и слушает порт:

   ```bash
   curl -sS -o /dev/null -w "%{http_code}\n" http://127.0.0.1:8000/mcp
   ```

   `000`/ошибка соединения — контейнер не слушает порт; `502`/`504` — не работает reverse-proxy.
4. **Функциональная smoke-проверка через MCP-клиент:** подключитесь к `http://127.0.0.1:8000/mcp` (или внешнему URL через reverse-proxy) и вызовите `list_course_materials` для тестового курса. Ожидается JSON `sections[] -> modules[]`, отсутствие `303 See Other`/`ConnectError`, скрытый по умолчанию `qbank`, поля `idnumber`/`is_system` у модулей.
5. **Проверка записи (на тестовом курсе):** `find_courses` -> `list_course_materials` -> `build_or_update_course` с модулем, у которого задан `idnumber` (повторный запуск обновляет тот же `cmid`, перенос в другую секцию сохраняет `cmid`).

| Симптом | Вероятная причина | Решение |
|---|---|---|
| `303 See Other` на `$CFG->wwwroot`, `ConnectError`, ошибка разбора JSON | `MOODLE_URL` не совпадает с `$CFG->wwwroot` | Привести `MOODLE_URL` в точное соответствие `wwwroot`; проверить заголовок `Host` на прокси |
| `invalidparameter` в ответе Moodle | Булевы параметры или неверный формат запроса | Обновите `mcp-server` (сериализация `PARAM_BOOL` через `normalize_ws_bool()`) |
| Токен отклонён / `accessdenied` | Пользователь не авторизован в сервисе `mcp`, не хватает capability или IP вне списка | Проверить Authorised users, роль, Allowed IP addresses токена |
| `pdf`-материалы пусты | Не установлен `pdftotext` или файл > 15 МБ | Установить `poppler-utils` на сервере Moodle; проверить размер файла |
| MCP-сервер не стартует с `streamable-http` вне loopback | Не задан `MCP_AUTH_TOKEN` | Задать `MCP_AUTH_TOKEN` в `.env` |

