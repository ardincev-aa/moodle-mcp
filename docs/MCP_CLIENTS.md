# Подключение MCP-клиентов

Документ описывает настройку MCP-клиента (Cline, Claude Desktop, Harness и любой другой с поддержкой MCP) на сервер `moodle-mcp`. Запуск сервера локально — `docs/LOCAL_DEV.md`; развёртывание в production — `docs/DEPLOYMENT.md`; контракты инструментов — `docs/API.md`.

## 1. Выбор транспорта

| Транспорт | Когда использовать | Подключение клиента |
|---|---|---|
| `stdio` (по умолчанию) | Клиент и сервер на одной машине, локальная разработка | Клиент сам запускает `uv run moodle-mcp` |
| `streamable-http` | Контейнер/Docker, удалённый сервер, несколько клиентов | URL `http://<host>:<port>/mcp` + Bearer-токен |

Имя сервера, которое видят клиенты: **`moodle-mcp`**.

## 2. stdio (локальный запуск)

Клиент запускает процесс сам; переменные окружения (`MOODLE_URL`, `MOODLE_TOKEN`, `MOODLE_SERVICE`) передаются в конфигурации или берутся из `mcp-server/.env` (файл ищется рядом с пакетом; шаблон — `mcp-server/.env.example`).

```json
{
  "mcpServers": {
    "moodle-mcp": {
      "command": "uv",
      "args": [
        "--directory",
        "/abs/path/to/moodle-mcp/mcp-server",
        "run",
        "moodle-mcp"
      ],
      "env": {
        "MOODLE_URL": "http://localhost:8080",
        "MOODLE_TOKEN": "ваш_rest_токен_moodle",
        "MOODLE_SERVICE": "mcp"
      }
    }
  }
}
```

- `MOODLE_URL` обязан посимвольно совпадать с `$CFG->wwwroot` Moodle.
- Запуск из Windows при сервере в WSL2: используйте `"command": "wsl.exe"` и передайте вызов `uv` через аргументы.
- Файлы `resource` (`file_path`) читаются только из `RESOURCE_ROOT`; пустое значение отключает чтение с диска — передавайте `filename` + `file_content_base64`.

## 3. streamable-http (Docker / удалённый сервер)

Сервер поднимается на `MCP_TRANSPORT=streamable-http` (в Docker-образе — по умолчанию) и слушает `MCP_HOST:MCP_PORT`, endpoint — `MCP_PATH` (по умолчанию `/mcp`).

Клиент подключается по URL, вместо запуска команды:

```json
{
  "mcpServers": {
    "moodle-mcp": {
      "url": "http://127.0.0.1:8000/mcp",
      "headers": {
        "Authorization": "Bearer <MCP_AUTH_TOKEN>"
      }
    }
  }
}
```

- Вне loopback (`127.0.0.1`/`localhost`/`::1`) **обязателен `MCP_AUTH_TOKEN`** — без него сервер не стартует. Клиент передаёт `Authorization: Bearer <MCP_AUTH_TOKEN>`.
- За reverse-proxy (production) используйте внешний HTTPS-URL, например `https://mcp.example.com/mcp`; TLS и IP-фильтрация — на прокси (`docs/DEPLOYMENT.md`).
- Формат конфигурации `url`/`headers` может отличаться у разных клиентов; ключевое — MCP-транспорт `streamable-http` и заголовок `Authorization`.

## 4. Переменные транспорта и сервера

| Переменная | CLI-флаг | По умолчанию | Описание |
|---|---|---|---|
| `MOODLE_URL` | — | — | Базовый URL Moodle без завершающего слэша (`=$CFG->wwwroot`) |
| `MOODLE_TOKEN` | — | — | Постоянный REST-токен сервиса `mcp` |
| `MOODLE_SERVICE` | — | `mcp` | Shortname WS-сервиса плагина `local_mcp` |
| `RESOURCE_ROOT` | — | — (выкл.) | Каталог, из которого разрешено читать `file_path` |
| `MCP_TRANSPORT` | `--transport` | `stdio` (`streamable-http` в Dockerfile) | `stdio`, `streamable-http` или `sse` |
| `MCP_HOST` | `--host` | `127.0.0.1` (`0.0.0.0` в Dockerfile) | Интерфейс привязки |
| `MCP_PORT` | `--port` | `8000` | Порт |
| `MCP_PATH` | `--path` | `/mcp` | Путь endpoint |
| `MCP_MAX_REQUEST_BODY_SIZE` | `--max-request-body-size` | `26214400` (25 МиБ) | Лимит тела запроса (файлы ≤ 15 МБ в base64) |
| `MCP_AUTH_TOKEN` | — | — | Bearer-токен (обязателен вне loopback) |

## 5. Проверка подключения

- В списке инструментов клиента должно быть **11** инструментов: `generate_quiz_xml`, `validate_quiz_xml`, `import_quiz_xml`, `create_quiz`, `list_course_materials`, `get_course_materials`, `find_courses`, `cleanup_empty_sections`, `upload_course_resource`, `update_module`, `build_or_update_course`.
- Первый безопасный вызов: `find_courses()` (поиск) или `list_course_materials(courseid)`.
- `401`/`403` по HTTP — проверьте `Authorization: Bearer <MCP_AUTH_TOKEN>` (HTTP-транспорт) и валидность `MOODLE_TOKEN`.
- Ошибки `303 See Other`/`ConnectError` при вызовах — несовпадение `MOODLE_URL` и `wwwroot`; диагностика — `docs/OPERATIONS.md` §3, локальная — `docs/LOCAL_DEV.md` §7.
