# AGENTS.md — Moodle MCP Quiz Generator

## Архитектура и окружение
- **Среда:** WSL 2 (Ubuntu), Docker Desktop, локальный сервер Moodle 5.1+ (`MOODLE_501_STABLE`).
- **Корневая директория веб-сервера Moodle:** `./moodle-code/public` (внутри контейнера `moodle` смонтировано в `/var/www/moodle`, веб-корень `/var/www/html` -> `/var/www/moodle/public`).
- **Локальный PHP-плагин:** `./moodle-code/public/local/mcp`.
- **Python MCP-сервер:** `./mcp-server` (стек: Python 3.11+, `mcp[cli]` ≥ 2.3 — класс `MCPServer` (в mcp 2.x `FastMCP` переименован), `httpx`).
- **Локальный RAG-индекс ядра Moodle:** `./.tools/moodle-rag` (tree-sitter-php + LanceDB + fastembed на CPU) — отдельный MCP-сервер `moodle-rag` с инструментом `search_moodle_core(query, limit=4)`. Индексирует сигнатуры/PHPDoc методов и функций ядра Moodle 5.1.10 (сейчас ~621 чанк). Пересборка индекса: `cd .tools/moodle-rag && uv run python indexer.py` (после расширения `TARGET_PATHS`).
- **LLM:** MCP-сервер — детерминированный адаптер и **не вызывает внешнюю LLM** (контент вопросов формирует агент-клиент). Локальная модель через LM Studio (OpenAI-compatible API) используется **только как IDE-агент разработчика** (Cline). Учитывай ограниченный контекст локальных моделей: читай файлы точечно, не загружай весь код ядра Moodle в контекст.

## Правила разработки PHP-плагина (Moodle 5.1+)
- Все PHP-файлы плагина должны начинаться с `<?php` и содержать `defined('MOODLE_INTERNAL') || die();` (кроме точек входа и `version.php`).
- Используй стандартный Moodle Coding Style (PSR-12 / Moodle frankenstyle `local_mcp`).
- Веб-сервисы описывай в `db/services.php`, реализацию классов External API размещай в `classes/external/`.
- Для импорта вопросов используй встроенный класс `qformat_xml` (`question/format/xml/format.php`), не пиши прямой SQL в таблицы `mdl_question*`.
- После изменения `db/services.php` или `version.php` необходимо повышать `$plugin->version` и запускать обновление БД Moodle:
  `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive`
- Для сброса кэшей Moodle используй:
  `docker compose exec -T -w /var/www/moodle moodle php admin/cli/purge_caches.php`

## Правила разработки Python MCP-сервера
- Используй класс `MCPServer` из официального SDK `mcp` (в mcp 2.x `FastMCP` переименован): точный путь импорта — `from mcp.server.mcpserver import MCPServer`. Серверная часть живёт в `src/moodle_mcp/server.py`.
- Все параметры конфигурации (`MOODLE_URL`, `MOODLE_TOKEN`, `MOODLE_SERVICE`) задаются через класс `Settings` (pydantic `BaseSettings`, `mcp-server/src/moodle_mcp/moodle_client.py`) из `.env`/окружения; не хардкодь токены в коде. Внешняя LLM сервером не вызывается — вопросы присылает агент-клиент. В конфиге MCP-клиента передавай те же имена переменных.
- Валидируй входной XML перед отправкой в Moodle (проверка корневого тега `<quiz>` и корректности синтаксиса через `xml.etree.ElementTree`).

## Чтение материалов курса (шаги 8–10)
- Двухэтапный протокол: сначала `list_course_materials(courseid)` — дерево секций/модулей с `supported` и `char_count_estimate`; затем `get_course_materials(courseid, cmids=[...], max_chars=60000)` — батч очищенного текста выбранных модулей.
- Обрезка выполняется только на стороне MCP-сервера: при превышении `max_chars` текст обрывается маркером `[TRUNCATED: показано X из Y символов...]`, а пропущенные `cm_ids` возвращаются в `omitted_cmids`. PHP отдаёт полный текст без обрезки.

## Управление задачами (Workflows)
- В проекте подключены воркфлоу в `.clinerules/workflows/` (`plan-tasks.md`, `next-task.md`, `review-diff.md`, `full-review.md`, `fix-bug.md`).
- При старте новой фичи разбивай её на атомарные шаги через `/plan-tasks.md` и выполняй последовательно через `/next-task.md`.
- Связь плана с трекером: опциональное поле `**Issue:** #N` в заголовке `TASKS.md`; `/plan-tasks` публикует чек-лист шагов в Issue, `/full-review` — итоговый отчёт аудита (§12).

## Работа с бэклогом и багами (GitHub Issues)

> ⚠️ **Трекер (`github-tracker`):** где разрешён и где запрещён — канонически в `.clinerules/db-and-workflow.md` §12 (кодовые воркфлоу — запрещено; облачные `/plan-tasks`/`/full-review` — только целевой Issue `#N`).

- **Репозиторий:** `ardincev-aa/moodle-mcp` (не переспрашивай `owner` и `repo`).
- **Инструменты MCP (`github-tracker`):** используй `list_issues`, `issue_write` (`method: "create"` или `"update"`) и `add_issue_comment`.
- **Лейблы:** тип (`bug`, `enhancement`), приоритет (`priority:critical`, `priority:high`, `priority:medium`, `priority:low`), статус (`status:in-progress`).

### Порядок работы разработчика
1. **Просмотр бэклога:** при запросе на разбор задач или фикс багов вызови `list_issues` для открытых задач.
2. **Взятие в работу:** перед началом правок обнови задачу через `issue_write` (`method: "update"`, добавив лейбл `status:in-progress`) и оставь краткий план исправления через `add_issue_comment`.
3. **Завершение и закрытие:** после исправления кода и успешного прогона тестов (`uv run pytest`, `ruff check`, PHPUnit при правках PHP) оставь итоговый комментарий через `add_issue_comment` (что изменено и статус тестов) и закрой задачу через `issue_write` (`method: "update"`, `state: "closed"`, убрав `status:in-progress`).
4. **Создание задач при планировании:** перед созданием новой задачи проверь дубликаты через `list_issues`, затем создай через `issue_write` (`method: "create"`) с лейблами типа и приоритета.

> Вызовы трекера из пунктов 2–4 допустимы только в облачных сессиях (`/plan-tasks`, `/full-review`) или в отдельной сессии работы с бэклогом. В `/next-task`, `/fix-bug` и `/review-diff` они запрещены (§12).

## Гибридный стек и маршрутизация моделей
- **Локальные модели (`qwen4-35b-a3b@iq2_s` — основная, `gemma-4-26b-a4b-qat` — резервная):** выполняют атомарные шаги `local` (1–2 файла ≤ 250 строк, фрагмент ≤ 150 строк), `/review-diff` и простые багфиксы. Reasoning оставляется включённым — расход токенов на `<think>` покрывается **Max Output Tokens ≥ 16384**.
- **Облачные модели (`deepseek-reasoner` / `deepseek-chat`):** выполняют планирование (`/plan-tasks`), декомпозицию крупных файлов (`/split-file`), полный аудит (`/full-review`) и шаги `[CLOUD]` (> 400 строк или структурная правка). Лимиты чтения локальных моделей к облаку не применяются (см. `.clinerules/db-and-workflow.md` §7).
- **Окружение:** LM Studio Context = `65536` (Batch `512/512`, Context Checkpoints `0`, KV Cache `Q8_0`, Flash Attention `ON`); Cline Context Window = `60000`, `Max Output Tokens = 16384`, `Checkpoints = ON`; MCP `github-tracker` отключается на время кодовых воркфлоу (включается только в облачных сессиях `/plan-tasks`, `/full-review` и в сессиях работы с бэклогом).
- **Доступ к ядру Moodle:** локальная модель (`qwen4-35b-a3b`) **не читает** `moodle-code/public/**` напрямую (кроме `local/mcp/**`) — сигнатуры ядра берёт только через `search_moodle_core`. Облачные модели при планировании могут читать ядро точечно, но предпочтительно тоже через `search_moodle_core`.
- **Структурная целостность:** список методов до/после правки сверяй скриптом `.clinerules/tools/list_methods.py` (см. `.clinerules/db-and-workflow.md` §13).
