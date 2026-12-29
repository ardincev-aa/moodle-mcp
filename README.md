# Moodle MCP

MCP-сервер и плагин для **Moodle 5.3+**: сборка и валидация Moodle XML тестовых вопросов, импорт в банк вопросов курса, чтение материалов курса, идемпотентное создание/обновление курсов и их модулей.

Проект связывает AI-агентов (Cline, Claude Desktop, Harness и др.) с Moodle через MCP. Внешняя LLM сервером **не вызывается**: вопросы присылает MCP-клиент, сервер их валидирует, собирает XML и вызывает REST API Moodle.

## Возможности

- **`generate_quiz_xml`** — детерминированная сборка `<quiz>` XML из структурированных вопросов (`multichoice`, `truefalse`, `shortanswer`); `fraction` и подписи вариантов выставляет сервер; санитайзер HTML экранирует «голый» `&`, плейсхолдеры `<порт>` и теги вне безопасного whitelist.
- **`validate_quiz_xml`** — проверка синтаксиса/структуры XML, связки `fraction` ↔ `feedback` у `truefalse` (тексты ответов строго `true`/`false`), `<usecase>` и ответа с `fraction="100"` у `shortanswer`, отсутствия CJK-иероглифов, предупреждение о неэкранированных `<...>`.
- **`import_quiz_xml`** — импорт в банк вопросов курса (`mod_qbank`/`CONTEXT_MODULE`) через `qformat_xml`, с дедупликацией вопросов и автосозданием категорий.
- **`create_quiz`** — создание `mod_quiz` с привязкой вопросов и пересчётом баллов; `intro` санитизируется (`nh3`).
- **`list_course_materials`** — дерево `sections[] -> modules[]` без контента: `visible`, `idnumber`, `is_system`, `url`, `supported`, `char_count_estimate`; системный `qbank` скрыт по умолчанию (`include_system=true` — вернуть).
- **`get_course_materials`** — пакетное чтение очищенного текста/Markdown модулей `page`, `book`, `label`, `resource` (`.txt/.md/.html/.docx/.pdf`), `quiz`, `assign`, `url`; обрезка под бюджет `max_chars` (по умолчанию 60000, маркер `[TRUNCATED: ...]`, `omitted_cmids`).
- **`build_or_update_course`** — идемпотентное создание/наполнение курса по Markdown-схеме `CourseSchema` за один вызов: категория → курс → секции → модули `label`/`page`/`book`/`resource`/`url`/`quiz`/`assign`; Markdown → очищенный HTML; матчинг модулей по `idnumber` с переносом между секциями и сохранением `cmid`; гейт `quizshrinkblocked` против усечения теста без `allow_shrink=true`.
- **`find_courses`** — поиск по `shortname`/`fullname` на стороне БД (`sql_like` + `sql_compare_text`), фильтр категории, пагинация `offset`/`limit` (1..200), поля `total`/`has_more`.
- **`cleanup_empty_sections`** — удаление пустых видимых секций (`dry_run=true` — только отчёт); секция 0 и скрытые не трогаются.
- **`upload_course_resource`** — загрузка файла (≤ 15 МБ) в draft-зону и создание/обновление модуля `resource`; источник — `file_path` **или** `file_content_base64` + `filename`.
- **`update_module`** — точечное обновление одного модуля по `cmid` (`page`/`book`/`url`/`resource`/`label`): `name`/`intro`/`content`/главы, `externalurl`/`display`, файл ресурса, `idnumber` (≤100), `visible` (0|1).
- **Автонастройка сервисного аккаунта:** UI-мастер *Site administration -> Plugins -> Local plugins -> MCP service account setup* (`/local/mcp/setup.php`) и CLI `php public/local/mcp/cli/setup_service_user.php` (`--check`, `--rotate-token`, `--iprestriction`, `--validuntil`) включают веб-сервисы/REST, создают/синхронизируют роль `mcp_service` ([права роли](moodle-code/public/local/mcp/classes/setup/role_manager.php)), сервисного пользователя, авторизуют его в сервисе `mcp` и выпускают постоянный токен (CLI маскирует его в stdout; запись в файл — `--token-file`, явный показ — `--show-token`).

## Архитектура

1. **`moodle-code/public/local/mcp/`** — PHP-плагин `local_mcp` для Moodle 5.3+ (все WS-функции `local_mcp_*` в сервисе `mcp`).
2. **`mcp-server/`** — Python 3.11+ MCP-сервер (`mcp[cli]>=2.4.1,<2.5`, `httpx`, `pydantic-settings`, `markdown`, `nh3`); `Dockerfile` (Python 3.14, `appuser`, `streamable-http`) и `docker-compose.mcp.yml`.

## Документация

- [docs/API.md](docs/API.md) — справочник API: MCP-инструменты (параметры, схемы, ответы) и контракты веб-сервисов Moodle.
- [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) — компоненты, поток данных, правила доступа и ключевые особенности реализации.
- [docs/LOCAL_DEV.md](docs/LOCAL_DEV.md) — локальное окружение: Docker dev/staging, PHPUnit, pytest, локальный запуск MCP-сервера, RAG ядра.
- [docs/MCP_CLIENTS.md](docs/MCP_CLIENTS.md) — подключение MCP-клиентов (stdio / streamable-http, токены, проверка).
- [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) — развёртывание в **production** (боевые серверы): плагин, сервисный аккаунт, Docker/`systemd`, TLS.
- [docs/OPERATIONS.md](docs/OPERATIONS.md) — эксплуатация в production: обновления, smoke-проверка, диагностика, безопасная ротация токена.
- [docs/SECURITY.md](docs/SECURITY.md) — security-инварианты и закрытые находки аудита.
- [CHANGELOG.md](CHANGELOG.md) — история релизов.

## Требования

- **Moodle:** 5.3+ (проверено на 5.3.2; dev — PostgreSQL 17, staging — MySQL 8.4).
- **Python:** 3.11+ и [uv](https://astral.sh); зависимости — `mcp[cli]>=2.4.1,<2.5`, `httpx`, `pydantic-settings`, `markdown`, `nh3` (`mcp-server/pyproject.toml`).
- **`pdftotext` (`poppler-utils`):** для чтения `.pdf`-материалов курса; ставится в `moodle-code/Dockerfile`.

## Быстрый старт (локально)

1. Поднимите Moodle dev: `docker compose up -d --wait moodle` (`http://localhost:8080`; см. `docs/LOCAL_DEV.md`).
2. Включите веб-сервисы и протокол REST, выполните мастер `/local/mcp/setup.php` или CLI `php public/local/mcp/cli/setup_service_user.php` — получите `MOODLE_URL`, `MOODLE_TOKEN`, `MOODLE_SERVICE`.
3. Запустите MCP-сервер: `cd mcp-server && uv sync`; создайте `mcp-server/.env` (шаблон — `mcp-server/.env.example`):

```env
MOODLE_URL=http://localhost:8080
MOODLE_TOKEN=ваш_rest_токен_moodle
MOODLE_SERVICE=mcp
```

4. Подключите сервер к MCP-клиенту — готовые конфигурации для `stdio` и `streamable-http` (Cline, Claude Desktop, Harness) в [docs/MCP_CLIENTS.md](docs/MCP_CLIENTS.md).

## Примеры использования

- *«Составь 5 вопросов по теме "Нормализация баз данных" и импортируй их в курс ID 2 в категорию "БД / Лекция 3"».*
- *«Прочитай материалы курса 5 (сначала структура, затем выбранные модули) и сгенерируй тест по конспектам».*
- *«Создай курс "DB-101" в категории "Корпоративное обучение" по схеме из 2 секций: конспект, книга и тест на 25.5 балла».*

Чтение материалов двухэтапное: `list_course_materials(courseid)` → дерево с `char_count_estimate`, затем `get_course_materials(courseid, cmids=[...])` → очищенный текст выбранных модулей.

## Тестирование

- PHPUnit: `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite` (dev, PostgreSQL 17).
- Python (CI на 3.11 и 3.14): `cd mcp-server && uv lock --check && uv sync --frozen && uv run --frozen ruff check . && uv run --frozen mypy src && uv run --frozen pytest` (без сети, `httpx.MockTransport`).
- Перед релизом обязателен прогон PHPUnit на MySQL 8.4 (staging) — команды в `docs/LOCAL_DEV.md`.

## Лицензия

MIT — см. [LICENSE](LICENSE).

