# AGENTS.md — Moodle MCP Quiz Generator

## Архитектура и окружение
- **Среда:** WSL 2 (Ubuntu), Docker Desktop, локальный сервер Moodle 5.1+ (`MOODLE_501_STABLE`).
- **Корневая директория веб-сервера Moodle:** `./moodle-code/public` (внутри контейнера `moodle` смонтировано в `/var/www/moodle`, веб-корень `/var/www/html` -> `/var/www/moodle/public`).
- **Локальный PHP-плагин:** `./moodle-code/public/local/mcpquiz`.
- **Python MCP-сервер:** `./mcp-server` (стек: Python 3.11+, `mcp[cli]` ≥ 2.3 — класс `MCPServer` (в mcp 2.x `FastMCP` переименован), `httpx`).
- **LLM:** Локальная модель через LM Studio (OpenAI-compatible API). Учитывай ограниченный контекст локальных моделей: читай файлы точечно, не загружай весь код ядра Moodle в контекст.

## Правила разработки PHP-плагина (Moodle 5.1+)
- Все PHP-файлы плагина должны начинаться с `<?php` и содержать `defined('MOODLE_INTERNAL') || die();` (кроме точек входа и `version.php`).
- Используй стандартный Moodle Coding Style (PSR-12 / Moodle frankenstyle `local_mcpquiz`).
- Веб-сервисы описывай в `db/services.php`, реализацию классов External API размещай в `classes/external/`.
- Для импорта вопросов используй встроенный класс `qformat_xml` (`question/format/xml/format.php`), не пиши прямой SQL в таблицы `mdl_question*`.
- После изменения `db/services.php` или `version.php` необходимо повышать `$plugin->version` и запускать обновление БД Moodle:
  `docker compose exec -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive`
- Для сброса кэшей Moodle используй:
  `docker compose exec -w /var/www/moodle moodle php admin/cli/purge_caches.php`

## Правила разработки Python MCP-сервера
- Используй `MCPServer` из официального SDK `mcp` (в mcp 2.x класс `FastMCP` переименован в `MCPServer`: `from mcp.server.mcpserver import MCPServer`).
- Все параметры конфигурации (`MOODLE_URL`, `MOODLE_TOKEN`) бери из переменных окружения или `.env`, не хардкодь токены в коде.
- Валидируй входной XML перед отправкой в Moodle (проверка корневого тега `<quiz>` и корректности синтаксиса через `xml.etree.ElementTree`).

## Управление задачами (Workflows)
- В проекте подключены воркфлоу в `.clinerules/workflows/` (`plan-tasks.md`, `next-task.md`, `review-diff.md`, `full-review.md`, `fix-bug.md`).
- При старте новой фичи разбивай её на атомарные шаги через `/plan-tasks.md` и выполняй последовательно через `/next-task.md`.
