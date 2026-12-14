# Текущий план: Этап 2 релиза v0.5.0 — streamable-http и удалённая передача файлов

- [x] **Шаг 1:** Транспорт `streamable-http` (конфиг + точка входа)
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/server.py` (1184 строки)
  - **Точка правки:** `main()` — якорь; строки 1177–1183 — подсказка; добавить `parse_transport_args()` и `TransportConfig` непосредственно перед `main()`
  - **Строк изменяется:** ~60 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - `class TransportConfig(TypedDict)`: `transport: Literal["stdio","streamable-http","sse"]`, `host: str`, `port: int`, `streamable_http_path: str`, `max_request_body_size: int`.
    - `parse_transport_args(argv: Sequence[str] | None = None) -> TransportConfig` — argparse + фолбэк на env (`MCP_TRANSPORT`, `MCP_HOST`, `MCP_PORT`, `MCP_PATH`, `MCP_MAX_REQUEST_BODY_SIZE`); CLI-флаги `--transport/--host/--port/--path/--max-request-body-size`. Дефолты: `transport="stdio"`, `host="127.0.0.1"`, `port=8000`, `path="/mcp"`, `max_request_body_size=26_214_400` (25 МиБ).
    - `main()`: `config = parse_transport_args()`; `mcp.run(transport=config["transport"], ...)`; для `streamable-http` пробрасывать `host`, `port`, `streamable_http_path`, `max_request_body_size`; для `stdio` — без kwargs (обратная совместимость).
    - Новая константа `DEFAULT_STREAMABLE_HTTP_BODY_SIZE = 26_214_400` (комментарий: 15 МБ файла → ≈20 МиБ base64 + JSON-конверт; выравнивание с `post_max_size=25M`).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 2:** `upload_course_resource` — удалённая передача `file_content_base64`
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/server.py` (1184 строки)
  - **Точка правки:** `_upload_course_resource_impl()` — якорь; строки 620–706; `upload_course_resource()` (`@mcp.tool()`) — строки 1071–1102; новый `_decode_resource_content()` рядом с `_read_resource_file()` — строки 175–200
  - **Строк изменяется:** ~130 (≤150)
  - **Модель:** local
  - **Риск:** medium (безопасность: Path Traversal + лимит размера)
  - **Контракт:**
    - Сигнатура инструмента: `upload_course_resource(course_id, section, name, file_path: str = "", intro: str = "", display: int = 0, filename: str = "", file_content_base64: str = "")` — `file_path` становится необязательным, добавляются `filename` и `file_content_base64`.
    - `_upload_course_resource_impl(..., file_path="", intro="", display=0, *, filename="", file_content_base64="", moodle_transport=None)` — новые параметры keyword-only (не ломают существующие позиционные вызовы в тестах).
    - Новый `_prepare_resource_source(file_path, filename, file_content_base64) -> tuple[str, bytes] | ToolFailure`: строго один источник — `file_path` XOR (`filename` + `file_content_base64`); оба/ни одного → `_failure(..., errorcode="invalidparameters")`.
    - Новый `_decode_resource_content(filename, content_base64) -> tuple[str, bytes] | ToolFailure`: 1) `filename` после `strip()` непустой; защита Path Traversal — отклонять `\x00`, `/`, `\`, сегменты `..`, абсолютные пути; `Path(filename).name` обязан совпадать со входом после trim (иначе `invalidfilename`); 2) строгий `base64.b64decode(content, validate=True)` → `binascii.Error`/`ValueError` → `invalidbase64`; 3) `len(decoded) > MAX_DRAFT_FILE_SIZE` (15 МБ) → `filetoolarge`.
    - Декодированный `bytes` передаётся напрямую в `client.upload_draft_file(filename, bytes)` **без создания временного файла** (общая ФС с сервером не предполагается). Если реализация когда-либо материализует temp-файл — он обязан создаваться в приватной `tempfile`-директории и удаляться в `finally` после отправки в Moodle.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 1
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 3:** pytest — транспорт `streamable-http`
  - **Слой:** Python
  - **Файлы:** `mcp-server/tests/test_moodle_mcp.py` (2326 строк, append-mostly)
  - **Точка правки:** `test_parse_transport_args_*()` — новые тесты в конце файла; импорт `parse_transport_args` добавить в блок `from moodle_mcp.server import (...)` (строки 36–52)
  - **Строк изменяется:** ~60 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `test_parse_transport_args_defaults_stdio()` (дефолт `stdio`, `127.0.0.1`, `8000`, `/mcp`, 25 МиБ); `test_parse_transport_args_env_vars()` (`MCP_TRANSPORT=streamable-http`, `MCP_HOST`, `MCP_PORT`, `MCP_PATH`, `MCP_MAX_REQUEST_BODY_SIZE`); `test_parse_transport_args_cli_overrides_env()`; `test_parse_transport_args_rejects_unknown_transport()`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 1
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 4:** pytest — удалённая передача файла
  - **Слой:** Python
  - **Файлы:** `mcp-server/tests/test_moodle_mcp.py` (2326 строк, append-mostly)
  - **Точка правки:** `test_upload_course_resource_remote_*()` — рядом с существующими тестами `test_upload_course_resource_*` (строки 2113–2255)
  - **Строк изменяется:** ~120 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** `test_upload_course_resource_remote_file_success()` (base64 → декод → `local_mcp_upload_draft_file` с верным `contentbase64` round-trip → `populate_course(mode=append)` с `draftitemid`); `test_upload_course_resource_both_sources_rejected()`; `test_upload_course_resource_no_source_rejected()`; `test_upload_course_resource_base64_invalid()`; `test_upload_course_resource_filename_path_traversal()` (`../x`, `a/b.txt`, `\x00`); `test_upload_course_resource_remote_too_large()` (>15 МБ → `filetoolarge`). Все негативные кейсы — без сетевых вызовов (`MockTransport`, `calls == []`).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 2
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 5:** Документация транспорта и удалённой передачи
  - **Слой:** Docs
  - **Файлы:** `README.md` (14 992 байт), `docs/ARCHITECTURE.md`, `mcp-server/.env.example` (11 строк)
  - **Точка правки:** `README.md` — раздел «Настройка и запуск MCP-сервера» (строки 45–86) и «Загрузка ресурса-файла» (строка 19); `docs/ARCHITECTURE.md` — схема транспорта (строки 9–27), описание инструмента №10 (строка 54), «Python MCP-сервер» (строки 33–34)
  - **Строк изменяется:** ~90 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** описать запуск `streamable-http` (env + CLI + проброс порта в Docker, `max_request_body_size`); обновить описание `upload_course_resource` (взаимоисключающие `file_path` vs `file_content_base64`+`filename`, Path Traversal, лимит); `.env.example` — добавить `MCP_TRANSPORT/MCP_HOST/MCP_PORT/MCP_PATH/MCP_MAX_REQUEST_BODY_SIZE`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 1–4
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest` (регрессия после правки документации)

> **Релизная мета вне плана:** бамп версии (`pyproject.toml`, `__init__.py`) и `CHANGELOG.md` обновляются в финальном `/release` после Этапа 3 (параметр `visible`), а не в Шаге 5.
