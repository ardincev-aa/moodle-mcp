# AGENTS.md — Moodle MCP Quiz Generator

## Архитектура и окружение
- **Среда:** WSL 2 (Ubuntu), Docker Desktop, локальный сервер Moodle 5.1+ (`MOODLE_501_STABLE`).
- **Корневая директория веб-сервера Moodle:** `./moodle-code/public` (внутри контейнера `moodle` смонтировано в `/var/www/moodle`, веб-корень `/var/www/html` -> `/var/www/moodle/public`).
- **Локальный PHP-плагин:** `./moodle-code/public/local/mcp`.
- **Python MCP-сервер:** `./mcp-server` (стек: Python 3.11+, `uv`, `mcp[cli]` ≥ 2.3 (`MCPServer`; в mcp 2.x `FastMCP` переименован), `httpx`, `pydantic-settings`, `ruff`, `pytest`).
- **LLM:** сервер **не вызывает** внешнюю LLM — содержание вопросов присылает агент-клиент, а сервер собирает XML (`quiz_builder.py`) и валидирует его. Читай файлы точечно, не загружай весь код ядра Moodle в контекст.

## Правила разработки PHP-плагина (Moodle 5.1+)
- Все PHP-файлы плагина должны начинаться с `<?php` и содержать `defined('MOODLE_INTERNAL') || die();` (кроме `version.php`).
- Используй стандартный Moodle Coding Style (frankenstyle `local_mcp`).
- Веб-сервисы описывай в `db/services.php`, реализацию классов External API размещай в `classes/external/` на базе `core_external\external_api`.
- **Банк вопросов Moodle 5.1+:** контекст категорий должен быть `CONTEXT_MODULE` (через `question_bank_helper::get_default_open_instance_system_type($course, true)`), не `CONTEXT_COURSE`.
- **Импорт XML:** используй `qformat_xml` (`question/format/xml/format.php`) с отключённым прогрессом (`set_display_progress(false)`) и буферизацией вывода (`ob_start()`/`ob_end_clean()`), чтобы HTML-уведомления не ломали JSON-ответ WS. Никакого прямого SQL в таблицы `mdl_question*`.
- Проверка синтаксиса PHP:
  `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name "*.php" -exec php -l {} +`
- После изменения `db/services.php` или `version.php` повышай `$plugin->version` и запускай обновление БД:
  `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive`
- Сброс кэшей Moodle:
  `docker compose exec -T -w /var/www/moodle moodle php admin/cli/purge_caches.php`

## Правила разработки Python MCP-сервера (`./mcp-server`)
- Управление зависимостями и запуск: строго через `uv`.
- Строгая типизация Python 3.11+ (`list[str]`, `X | None`), никаких `Any`, не подавлять ошибки через голый `try/except`. Для структурированных результатов инструментов использовать `TypedDict` (`ToolFailure`, `QuizXmlResult`, `ImportResult`) и `dict[str, object]`.
- Используй `MCPServer` из официального SDK `mcp` (в mcp 2.x класс `FastMCP` переименован в `MCPServer`, импорт: `from mcp.server.mcpserver import MCPServer`).
- Конфигурацию (`MOODLE_URL`, `MOODLE_TOKEN`, `MOODLE_SERVICE`) бери через `pydantic-settings` из переменных окружения / `.env`, не хардкодь секреты.
- Валидируй входной XML через `xml.etree.ElementTree` (проверка синтаксиса, корневого тега `<quiz>` и наличия вопросов) до отправки в Moodle.
- В тестах `pytest` используй `httpx.MockTransport`, передавая `transport` в конструктор `httpx.Client(transport=...)`, без реальных сетевых запросов.
- Проверка кода и тесты:
  `cd mcp-server && uv run ruff check . && uv run pytest`

## Чтение материалов курса (MCP-инструменты steps 8–9)
- Двухэтапный протокол: `list_course_materials(courseid)` — дерево секций/модулей с `supported` и `char_count_estimate`; затем `get_course_materials(courseid, cmids=[...])` — пакетное извлечение очищенного текста.
- Бюджет контекста локальной модели (`qwen4-35b-a3b@iq2_s`) — 65536 токенов; суммарный лимит выдачи материалов — `DEFAULT_MAX_CHARS = 60000` символов. Обрезка выполняется только на стороне MCP-сервера (PHP отдаёт полный текст): при превышении текст обрывается маркером `[TRUNCATED: ...]`, а пропущенные модули возвращаются в `omitted_cmids`.
- Структуры ответов (`CourseStructureResult`, `ModuleContent`) типизированы через `TypedDict`/`NotRequired` в `moodle_client.py`.

## Управление задачами (Workflows)
- В проекте подключены воркфлоу в `.clinerules/workflows/` (`plan-tasks.md`, `next-task.md`, `review-diff.md`, `full-review.md`, `fix-bug.md`).
- Задачи проекта отслеживаются в `TASKS.md` в корне репозитория.
