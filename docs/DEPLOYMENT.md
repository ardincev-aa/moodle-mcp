# Руководство по развёртыванию (Production и Staging)

Руководство описывает выкладку **Moodle MCP v0.9.2** в продакшене и на staging: установку плагина `local_mcp`, настройку сервисного пользователя Moodle, запуск Python MCP-сервера в Docker или через `systemd`, критическое правило совпадения `MOODLE_URL` с `$CFG->wwwroot`, а также регламент обновления релизов и smoke-проверку.

> **v0.9.2:** патч-релиз по итогам аудита v0.9.1 — проверка токена (`validate_context`) до поиска курса/категории во всех WS, локализованный UI-мастер `/local/mcp/setup.php`, защита чтения `modinfo` (`contenterror_readfailed`/`structureerror_readfailed`), ретрайз `required_capability_exception` в `module_processor::create_module()`, валидация `courseid > 0` и NUL-байты в XML (Python), PHPUnit-страж схемы `book_chapters`. Сохранены изменения v0.9.1: автонастройка сервисного аккаунта MCP — роль `mcp_service` (34 capability), UI-мастер и CLI `local_mcp/cli/setup_service_user.php` (#50).

## 1. Архитектура развёртывания

Компоненты размещаются **раздельно** и взаимодействуют только по сети:

```text
+---------------------------+     MCP streamable-http      +--------------------------+
|  MCP-клиент / AI-агент    | <--------------------------> |  moodle-mcp (контейнер)  |
|  (Cline / Harness / др.)  |   http://127.0.0.1:8000/mcp   |  Python 3.14 + MCPServer |
+---------------------------+                              |  uv / Uvicorn            |
                                                           +------------+-------------+
                                                                        |
                                                                        | Moodle REST API
                                                                        | (HTTPS, token)
                                                                        v
                                                           +--------------------------+
                                                           |  Moodle 5.1–5.3 LTS      |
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
| Moodle | 5.1–5.3 LTS, PHP 8.3 / 8.4, MySQL 8.4 или PostgreSQL 17 | Плагин `local_mcp` устанавливается в `public/local/mcp` |
| Плагин `local_mcp` | Moodle 5.1+, `pdftotext` (`poppler-utils`) для `.pdf` | Предоставляет веб-сервис `mcp` |
| `moodle-mcp` (MCP-сервер) | Python 3.11+ (образ — Python 3.14), `uv` | Транспорт `streamable-http` (endpoint `/mcp`) |
| MCP-клиент | Поддержка `streamable-http` | Подключается к `http://<host>:8000/mcp` |

- Moodle-хост и контейнер `moodle-mcp` могут находиться на одной машине или на разных серверах — серверу MCP нужен только сетевой доступ к `MOODLE_URL` по HTTPS.
- MCP-сервер **не вызывает внешнюю LLM**: вопросы формирует агент-клиент, сервер их валидирует, собирает XML и вызывает Moodle REST API.

## 2. Критическое правило: `MOODLE_URL` должны посимвольно совпадать с `$CFG->wwwroot`

Значение `MOODLE_URL` в `.env` MCP-сервера **обязано посимвольно совпадать** с `$CFG->wwwroot` в `config.php` Moodle: та же схема (`https://`), то же имя хоста, тот же порт и тот же базовый путь (без завершающего слэша).

**Почему это критично.** Ядро Moodle использует `$CFG->wwwroot` для построения URL внутри REST-обработчиков (в том числе при проверке сессии/токена и при формировании ответа). Если запрос пришёл на другое имя хоста (например, на внутренний IP контейнера, `host.docker.internal` или внутренний домен без проброса заголовка `Host`), ядро Moodle вместо JSON-ответа Web Service возвращает **`303 See Other` с редиректом на `$CFG->wwwroot`**. Клиент (`httpx`) идёт по редиректу, получает HTML-страницу или иной ответ, что приводит к `ConnectError` / ошибке парсинга JSON, хотя технически сеть и токен исправны.

Проверка перед запуском:

```bash
# В config.php Moodle:
grep "wwwroot" config.php
# В .env MCP-сервера:
grep "MOODLE_URL" mcp-server/.env
# Значения должны быть идентичны, например: https://example.com
```

### Типовые сценарии

#### Production (рекомендуемая схема)

- Moodle доступен снаружи по `https://example.com`, и `$CFG->wwwroot = 'https://example.com'`.
- В `mcp-server/.env`: `MOODLE_URL=https://example.com` — точное совпадение.
- Контейнер `moodle-mcp` работает в стандартном **bridge-режиме** с публикацией порта только на loopback: `ports: ["127.0.0.1:8000:8000"]`.
- Наружу MCP-сервер закрыт **reverse-proxy** (Nginx или Caddy) с TLS и IP-фильтрацией MCP-клиентов. Пример Nginx:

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

Контейнер при этом сам ходит в Moodle по внешнему `https://example.com` — имя хоста совпадает с `wwwroot`, редиректа `303` не возникает.

#### Локальный Docker-тест на `localhost:8081` (Linux vs Docker Desktop / WSL2)

Локально Moodle поднимается на `http://localhost:8081` (`wwwroot`), и MCP-сервер должен обращаться именно к `http://localhost:8081`, а не к `127.0.0.1`, `host.docker.internal` или IP контейнера — иначе снова `303 See Other`.

- **Нативный Linux:** работает `network_mode: host` — контейнер использует сеть хоста, и `localhost:8081` внутри контейнера указывает на Moodle на хосте. Порт `8000` при этом слушает хост напрямую (портовая публикация в этом режиме не задаётся).
- **Docker Desktop / WSL2:** `network_mode: host` публикует порт **внутри VM `linuxkit`**, а не на `localhost` хоста — порт `8000` не появляется на хосте. Кроме того, `localhost` внутри контейнера не указывает на хост. Для локальной проверки контейнера с `MOODLE_URL=http://localhost:8081` необходимо:
  1. использовать **bridge-режим** с `ports: ["127.0.0.1:8000:8000"]` и
  2. обеспечить доступ контейнера к Moodle под именем `localhost:8081` — через **локальный TCP-relay / reverse-proxy** (например, `socat`/`nginx`, пересылающий трафик к Moodle с сохранением заголовка `Host: localhost:8081`), либо
  3. проще всего — запустить MCP-сервер **напрямую на хосте** через `uv run moodle-mcp` или `systemd` (тогда `localhost:8081` совпадает естественным образом, а порт `8000` доступен с хоста).

Пример bridge-конфигурации для локальной проверки:

```yaml
services:
  moodle-mcp:
    build: ./mcp-server
    image: moodle-mcp:0.9.2
    ports:
      - "127.0.0.1:8000:8000"
    env_file:
      - ./mcp-server/.env   # MOODLE_URL=http://localhost:8081
    restart: unless-stopped
```

> **Проверка гипотезы 303:** если в логах/ответе виден `303 See Other` на `$CFG->wwwroot` или `ConnectError` при заведомо работающем токене — сравните `MOODLE_URL` с `wwwroot` посимвольно и проверьте, что не подменяется заголовок `Host` прокси/relay.

## 3. Настройка Moodle (плагин `local_mcp`)

### 3.1 Установка плагина

* **Способ А (через веб-интерфейс Moodle из релиза — рекомендуется):**
  1. Скачайте архив `local_mcp_v0.x.x.zip` из раздела **Assets** страницы [GitHub Releases](https://github.com/ardincev-aa/moodle-mcp/releases/) (архив уже содержит корневой каталог `mcp/`).
  2. Откройте *Site administration -> Plugins -> Install plugins*, загрузите ZIP-архив и завершите обновление базы данных.

* **Способ Б (через CLI из архива или репозитория):**
  1. Распакуйте содержимое архива в `<moodle-root>/public/local/mcp` (или скопируйте `moodle-code/public/local/mcp`).
  2. Завершите установку/обновление схемы плагина и очистите кэши:

  ```bash
  php public/admin/cli/upgrade.php --non-interactive
  php public/admin/cli/purge_caches.php
  ```

  3. Убедитесь, что каталог public/local/mcp доступен веб-серверу только на чтение и что pdftotext (poppler-utils) установлен на сервере Moodle (нужен      для чтения .pdf-материалов курса)

### 3.2 Включение веб-сервисов и создание сервисного пользователя

Настроить сервисный аккаунт можно одним из трёх способов — все они используют один и тот же набор из 34 capability (`role_manager`, v0.9.0).

* **Способ А — UI-мастер (рекомендуется):** *Site administration -> Plugins -> Local plugins -> MCP service account setup* (`/local/mcp/setup.php`, право `moodle/site:config`). Страница показывает 5 проверок (веб-сервисы, REST, сервис `mcp`, 34 capability роли, пользователь и токен) и предлагает действия: синхронизировать роль, включить веб-сервисы и создать/перевыпустить сервисного пользователя. Токен показывается **однократно** в баннере вместе с готовым блоком `.env`.
* **Способ Б — CLI из плагина:**

  ```bash
  # проверить состояние (без изменений)
  docker compose exec -T -w /var/www/moodle moodle php public/local/mcp/cli/setup_service_user.php --check
  # настроить всё и напечатать блок .env (токен показывается один раз)
  docker compose exec -T -w /var/www/moodle moodle php public/local/mcp/cli/setup_service_user.php
  # опции: --username, --service, --rotate-token, --iprestriction, --validuntil
  ```

  Для staging есть тонкая обёртка `staging/setup_service_user.php` (тот же скрипт, но со staging-конфигом). При установке/обновлении плагина роль `mcp_service` с 34 capability создаётся автоматически (`db/install.php`, `db/upgrade.php`); пользователь, токен и включение веб-сервисов — только через мастер/CLI.

* **Способ В — вручную:**

1. Включите веб-сервисы (**Site administration -> Advanced features -> Enable web services**) и протокол **REST** (**Site administration -> Server -> Web services -> Manage protocols**).
2. Создайте выделенную **сервисную учётную запись** (например, `mcp_service`). Не используйте суперадминистратора `admin`.
3. Назначьте сервисному пользователю **отдельную роль с минимально необходимыми правами** в системном контексте (не `manager` целиком, если это допустимо политикой). Эталон — кастомная роль `mcp_service` с уровнями контекста `CONTEXT_SYSTEM`, `CONTEXT_COURSECAT`, `CONTEXT_COURSE` (создаётся автоматически при установке плагина или кнопкой синхронизации мастера). Минимальный набор capability для работы инструментов (строгий профиль v0.9.0):

   | Группа | Capability |
   |---|---|
   | Управление курсами и категориями | `moodle/course:create`, `moodle/course:update`, `moodle/course:changecategory`, `moodle/course:manageactivities`, `moodle/course:movesections`, `moodle/course:sectionvisibility`, `moodle/category:manage`, `moodle/category:viewhiddencategories` |
   | Создание модулей | `mod/label:addinstance`, `mod/page:addinstance`, `mod/book:addinstance`, `mod/quiz:addinstance`, `mod/resource:addinstance`, `mod/url:addinstance`, `mod/assign:addinstance` |
   | Банк вопросов и тесты | `moodle/question:add`, `moodle/question:useall`, `moodle/question:viewall`, `moodle/question:managecategory`, `mod/quiz:manage`, `mod/quiz:viewreports` |
   | Чтение курсов и материалов | `moodle/course:view`, `moodle/course:viewhiddencourses`, `moodle/course:viewhiddenactivities`, `moodle/course:viewhiddensections`, `moodle/course:ignoreavailabilityrestrictions`, `mod/page:view`, `mod/quiz:view`, `mod/resource:view`, `mod/url:view`, `mod/assign:view`, `mod/qbank:view` |
   | Загрузка draft-файлов | `moodle/user:manageownfiles` |
   | Веб-сервисы | `webservice/rest:use` |

   Примечания:
   - `mod/assign:addinstance`, `mod/assign:view` — поддержка `mod_assign` в v0.8.0;
   - `mod/quiz:manage` — обновление существующего теста (`create_quiz::update_quiz`), `moodle/question:managecategory` — создание категорий банка вопросов при импорте;
   - `moodle/course:viewhiddenactivities` — обязательна для импорта вопросов: системный банк `mod_qbank` создаётся скрытым, а `import_xml::execute()` вызывает `validate_context()` на его контексте (`require_login` требует доступ к скрытому модулю);
   - `booktool/importhtml:import` **не требуется**: главы книг создаются плагином напрямую через API `book_chapters`, HTML-импорт (`booktool/importhtml`) не используется;
   - `mod/*:view` для модулей сервиса перечислены явно, т.к. роль `user` (выдаётся всем залогиненным) не содержит `mod/quiz:view`, `mod/assign:view`, `mod/qbank:view`.
4. Включите сервис **`mcp`** (*shortname* `mcp`, компонент `local_mcp`, содержит 10 функций `local_mcp_*`) и добавьте сервисного пользователя в список **Authorised users** сервиса.
5. Выпустите для пользователя **постоянный токен** (Site administration -> Server -> Web services -> Manage tokens, либо через мастер/CLI из способов А/Б выше).

Скрипт/мастер печатают готовые `MOODLE_URL`, `MOODLE_TOKEN`, `MOODLE_SERVICE` — перенесите их в `mcp-server/.env` (вне Git); токен никуда не сохраняется и показывается один раз.

> Примечание (v0.9.0): устаревшая очистка роли `manager` (снятие назначения и возврат `webservice/rest:use`) не выполняется — право `webservice/rest:use` теперь несёт сама роль `mcp_service`, а ручные изменения роли `manager` выходят за рамки автоматической настройки.

### 3.3 Безопасность токена

- **Ограничьте IP-адреса для токена** в настройках токена веб-сервиса (`Allowed IP addresses`): перечислите только адреса/подсети сервера MCP (например, `203.0.113.10` или `10.0.0.0/24`).
- В продакшене **обязателен HTTPS** для Moodle (`$CFG->wwwroot = 'https://...'`) и для доступа к MCP-серверу (TLS на reverse-proxy). REST-токен передаётся в каждом запросе — по открытому HTTP его нельзя.
- Храните `MOODLE_TOKEN` только в `.env`/секретах (файл исключён через `.gitignore`), регулярно ротируйте токен.
- **`MCP_AUTH_TOKEN` обязателен для `streamable-http` вне loopback:** при `MCP_HOST`, отличном от `127.0.0.1`/`localhost`/`::1`, сервер без токена не стартует. MCP-клиент передаёт заголовок `Authorization: Bearer <MCP_AUTH_TOKEN>`.
- **`RESOURCE_ROOT`** ограничивает локальное чтение файлов (`file_path` в `build_or_update_course`/`upload_course_resource`): путь резолвится и обязан лежать внутри каталога, иначе возвращается `resourcerootdenied`. Пустой `RESOURCE_ROOT` отключает чтение с диска (файл передаётся через `filename` + `file_content_base64`).

## 4. Развёртывание `mcp-server`

### 4.1 Docker (рекомендуется — без клонирования репозитория)

Готовый образ публикуется в GitHub Container Registry: `ghcr.io/ardincev-aa/moodle-mcp:v0.9.2` (база `ghcr.io/astral-sh/uv:python3.14-trixie-slim`, запуск от непривилегированного пользователя `appuser`, транспорт `streamable-http` на порту `8000`). Для развёртывания в продакшене **не нужно** клонировать репозиторий или собирать образ на сервере.

1. Создайте рабочий каталог `/opt/moodle-mcp` и файл `.env` (по шаблону `mcp-server/.env.example`):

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
EOF
```
2. Создайте docker-compose.yml (или возьмите docker-compose.mcp.yml из репозитория) и запустите контейнер:

```bash
cat << 'EOF' > docker-compose.yml
name: moodle-mcp-prod
services:
  moodle-mcp:
    image: ghcr.io/ardincev-aa/moodle-mcp:v0.9.2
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
  --env-file ./.env -p 127.0.0.1:8000:8000 ghcr.io/ardincev-aa/moodle-mcp:v0.9.2
```

#### Переменные окружения (эталон — `mcp-server/.env.example`)

| Переменная | Обязательна | По умолчанию | Описание |
|---|---|---|---|
| `MOODLE_URL` | да | — | Базовый URL Moodle **без завершающего слэша**; посимвольно равен `$CFG->wwwroot` |
| `MOODLE_TOKEN` | да | — | Постоянный REST-токен сервиса `mcp` |
| `MOODLE_SERVICE` | да | `mcp` | Shortname зарегистрированного WS-сервиса плагина `local_mcp` |
| `MCP_TRANSPORT` | нет | `stdio` (`streamable-http` в Dockerfile) | `stdio`, `streamable-http` или `sse` |
| `MCP_HOST` | нет | `127.0.0.1` (`0.0.0.0` в Dockerfile) | Интерфейс привязки для `streamable-http` |
| `MCP_PORT` | нет | `8000` | Порт для `streamable-http` |
| `MCP_PATH` | нет | `/mcp` | Путь HTTP-endpoint |
| `MCP_MAX_REQUEST_BODY_SIZE` | нет | `26214400` (25 МиБ) | Лимит тела запроса, байт (запас под файлы ≤ 15 МБ в base64) |
| `MCP_AUTH_TOKEN` | да вне loopback | — | Bearer-токен для `streamable-http` (`Authorization: Bearer <token>`) |
| `RESOURCE_ROOT` | нет | — (чтение файлов отключено) | Корневой каталог для локальных `file_path` ресурсов |

### 4.2 Альтернатива: `systemd` unit на хосте

Если Docker не используется, сервер можно запускать как systemd-сервис (Python 3.11+ и `uv` установлены на хосте):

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

Перед первым запуском выполните `uv sync` в каталоге `mcp-server/`. Для удалённого доступа к такому серверу также рекомендуется reverse-proxy с TLS.

### 4.3 Сравнение `Staging (WSL2)` и `Production`

| Параметр | Staging (локально, WSL2 / Docker Desktop) | Production |
|---|---|---|
| Moodle | Локальный контейнер, `http://localhost:8081`, MySQL 8.4 (`docker-compose.staging.yml`) | Внешний сервер, HTTPS, MySQL 8.4 или PostgreSQL 17 |
| `MOODLE_URL` | `http://localhost:8081` (совпадает с `wwwroot`) | `https://example.com` (совпадает с `wwwroot`) |
| Сетевой режим MCP | Bridge или `uv run` на хосте; при `network_mode: host` на нативном Linux порт `8000` виден, в Docker Desktop/WSL2 — нет | Bridge, `ports: ["127.0.0.1:8000:8000"]` |
| Транспорт | `streamable-http` (проверка) или `stdio` локально | `streamable-http` |
| Публикация порта | `127.0.0.1:8000:8000` (или порт хоста при `uv`/`systemd`) | Только `127.0.0.1:8000:8000`, снаружи — reverse-proxy с TLS |
| Reverse-proxy / TLS | Не требуется | Обязателен (Nginx/Caddy, TLS, IP-фильтрация) |
| Токен Moodle | Постоянный токен сервиса `mcp` | Постоянный токен, ограниченный по IP, ротация, HTTPS-only |
| База данных Moodle | MySQL 8.4 | MySQL 8.4 или PostgreSQL 17 |
| Обновления | `git pull`, перезапуск | ZIP-архив + `upgrade.php` / `purge_caches.php`, обновление тега `image` + `docker compose up -d` |

## 5. Регламент обновления релизов и smoke-проверка

Пошаговый чеклист после выхода нового релиза (пример для `v0.9.0`):

1. **Обновить плагин Moodle** (если изменился `local_mcp`): загрузите новый `local_mcp_vX.Y.Z.zip` через веб-интерфейс Moodle или распакуйте в `public/local/mcp` и выполните:
   
   ```bash
   php public/admin/cli/upgrade.php --non-interactive
   php public/admin/cli/purge_caches.php
   ```

2. **Обновить тег образа и перезапустить MCP-сервер** в `/opt/moodle-mcp/docker-compose.yml` (например, заменить `v0.8.0` на `v0.9.0`):

   ```bash
   cd /opt/moodle-mcp
   docker compose pull
   docker compose up -d
   docker compose ps
   ```

3. **Smoke-проверка готовности HTTP-endpoint.** Голый `GET /mcp` у MCPServer (mcp ≥ 2.3) / Uvicorn не является валидным MCP-запросом и должен вернуть один из кодов **`400` / `405` / `406`** — это подтверждает, что процесс поднялся и слушает порт:

   ```bash
   curl -sS -o /dev/null -w "%{http_code}\n" http://127.0.0.1:8000/mcp
   ```
   Если вернулся `000`/ошибка соединения — контейнер не слушает порт; если `502`/`504` — не работает reverse-proxy.
4. **Функциональная smoke-проверка через MCP-клиент:** подключитесь к `http://127.0.0.1:8000/mcp` (или к внешнему URL через reverse-proxy) и выполните вызов `list_course_materials` для тестового курса (укажите `courseid`). Ожидается:
   - успешный JSON-ответ со структурой `sections[] -> modules[]`;
   - отсутствие `303 See Other` / `ConnectError` (иначе проверьте совпадение `MOODLE_URL` и `$CFG->wwwroot`);
   - системный `qbank` скрыт по умолчанию (проверить можно с `include_system=true`);
   - у модулей присутствуют поля `idnumber` и `is_system`.
5. **Проверка записи (по возможности на тестовом курсе):** `find_courses` -> `list_course_materials` -> `build_or_update_course` с модулем, у которого задан `idnumber` (повторный запуск должен обновить тот же `cmid`, а перенос в другую секцию — сохранить `cmid`).

### Диагностика типовых проблем

| Симптом | Вероятная причина | Решение |
|---|---|---|
| `303 See Other` на `$CFG->wwwroot`, `ConnectError`, ошибка парсинга JSON | `MOODLE_URL` не совпадает с `$CFG->wwwroot` (другой хост/схема/порт) | Приведите `MOODLE_URL` в точное соответствие `wwwroot`; проверьте заголовок `Host` на прокси |
| `invalidparameter` в ответе Moodle | Булевы параметры или неверный формат запроса | Обновите `mcp-server` (сериализация `PARAM_BOOL` через `normalize_ws_bool()`) |
| Токен отклонён / `accessdenied` | Сервисный пользователь не авторизован в сервисе `mcp`, не хватает capability или IP не в разрешённом списке токена | Проверьте Authorised users, роль, Allowed IP addresses токена |
| Порт `8000` не виден на `localhost` в Docker Desktop/WSL2 | `network_mode: host` публикует порт внутри VM `linuxkit` | Используйте bridge-режим `127.0.0.1:8000:8000` или запуск через `uv`/`systemd` на хосте |
| `pdf`-материалы пусты | Не установлен `pdftotext` или файл > 15 МБ | Установите `poppler-utils` на сервере Moodle |

