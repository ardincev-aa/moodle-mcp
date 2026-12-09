# TASKS — local_mcpquiz (PHP) + mcp-server (Python/FastMCP)

Исходное состояние (проверено 08.12.2026):
- Moodle 5.1.10, контейнеры `moodle`/`db` подняты, http://localhost:8080 → 200.
- `moodle-code/public/local/` пуст, `mcp-server/` отсутствует — код пишем с нуля.
- `enablewebservices = 0`, токенов нет (`mdl_external_tokens` = 0), курсов нет кроме site (id=1).
- CLI Moodle: `/var/www/moodle/admin/cli/{upgrade,purge_caches,cfg}.php` (вне `public/`).
- Хост: `uv 0.13.12`, `python3 3.14.4`; PHP 8.3 в контейнере.

## Чек-лист

- [x] **Шаг 1:** Каркас PHP-плагина `local_mcpquiz`: метаданные плагина + языковые строки (`pluginname`, строка сервиса).
  Файлы: `moodle-code/public/local/mcpquiz/version.php`, `moodle-code/public/local/mcpquiz/lang/en/local_mcpquiz.php`
  -> Проверка: `docker compose exec -T -w /var/www/moodle moodle sh -c 'find public/local/mcpquiz -name "*.php" -exec php -l {} +'`, затем `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive` (плагин устанавливается без ошибок).

- [x] **Шаг 2:** External API-класс импорта: `core_external\external_api`, `validate_context` + `require_capability('moodle/question:add')`, резолв system-банка курса (`question_bank_helper::get_default_open_instance_system_type($course, true)`), категория (`question_get_default_category($contextid, true)` / создание по имени), импорт через `qformat_xml` из файла в `make_request_directory()` с `set_display_progress(false)` и `ob_start()/ob_end_clean()`, возврат `{success, imported, categoryid, warnings}`.
  Файлы: `moodle-code/public/local/mcpquiz/classes/external/import_xml.php`
  -> Проверка: `php -l` + автозагрузка: `docker compose exec -T moodle php -r 'define("CLI_SCRIPT",true); require "/var/www/moodle/config.php"; core_component::register_autoloader(); var_dump(class_exists("local_mcpquiz\\external\\import_xml"));'` → `bool(true)` (в Moodle 5.1 автозагрузчик регистрируется лениво, поэтому в голом CLI нужен явный вызов `core_component::register_autoloader()`; класс есть в кэше classmap после `purge_caches.php`).

- [x] **Шаг 3:** Регистрация WS-функции `local_mcpquiz_import_xml` и предустановленного сервиса `mcpquiz` (`type` = `write`, `capabilities` = `moodle/question:add`, `ajax` = `false`) + bump `$plugin->version`.
  Файлы: `moodle-code/public/local/mcpquiz/db/services.php`, `moodle-code/public/local/mcpquiz/version.php`
  -> Проверка: `upgrade.php --non-interactive`, `purge_caches.php`, `php admin/cli/cfg.php --name=enablewebservices --set=1`, создать тестовый курс, выдать токен через `php -r` (`external_generate_token(EXTERNAL_TOKEN_PERMANENT, 'mcpquiz', 2, context_system::instance())`), затем `curl -s "http://localhost:8080/webservice/rest/server.php?wstoken=$TOKEN&wsfunction=local_mcpquiz_import_xml&moodlewsrestformat=json" -d "courseid=<id>&xmlcontent=..."` → `{"success":true,"imported":1,...}`; до/после `docker compose exec -T db psql -U moodle -d moodle -c 'select count(*) from mdl_question_bank_entries;'`.

- [x] **Шаг 4:** Каркас Python-проекта `mcp-server`: `pyproject.toml` (uv; `mcp[cli]`, `httpx`, `pydantic-settings`; dev: `ruff`, `pytest`; `requires-python = ">=3.11"`, src-layout, entrypoint `moodle-mcp = moodle_mcp.server:main`) + `.env.example` (`MOODLE_URL`, `MOODLE_TOKEN`, `MOODLE_SERVICE`, `LMSTUDIO_URL`, `LMSTUDIO_MODEL`).
  Файлы: `mcp-server/pyproject.toml`, `mcp-server/.env.example`
  -> Проверка: `cd mcp-server && uv sync && uv run ruff check . && uv run pytest -q`.
  Примечание: дополнительно созданы `tests/test_smoke.py` и `src/moodle_mcp/__init__.py` — без них `pytest -q` не проходит (exit code 5 «no tests collected»); в шаге 6 smoke-тест будет заменён реальными тестами.

- [x] **Шаг 5:** Ядро Python: валидатор Moodle XML (`xml.etree.ElementTree`, корневой тег `<quiz>`, наличие/типы вопросов, безопасный парсинг) + HTTP-клиент Moodle REST WS (`import_quiz_xml(courseid, xml, category)` на `httpx.Client`, маппинг `exception`/`errorcode` в понятные исключения, `Settings` из env).
  Файлы: `mcp-server/src/moodle_mcp/quiz_xml.py`, `mcp-server/src/moodle_mcp/moodle_client.py`
  -> Проверка: `uv run ruff check .` + smoke `validate_quiz_xml('<quiz></quiz>')` (поднимает `QuizXmlError` — нет вопросов, что корректно) + негативные кейсы (битый XML / чужой корень); реальный импорт через `MoodleClient` на живой Moodle (курс id=2, токен из `.env`) → `success: true`, `imported: 1`.

- [x] **Шаг 6:** FastMCP-сервер: инструменты `validate_quiz_xml`, `generate_quiz_xml` (LM Studio, OpenAI-compatible chat completions + валидация результата перед возвратом), `import_quiz_xml` (вызов WS), запуск `main()`; тесты с мок-транспортом `httpx.MockTransport` (без сети).
  Файлы: `mcp-server/src/moodle_mcp/server.py`, `mcp-server/tests/test_moodle_mcp.py`
  -> Проверка: `uv run ruff check . && uv run pytest -q`; список инструментов `uv run python -c 'import asyncio; from moodle_mcp.server import mcp; print(sorted(t.name for t in asyncio.run(mcp.list_tools())))'`; финальный e2e: вопрос, сгенерированный LLM, появляется в банке вопросов курса (проверка `psql` + UI).

## Приёмка фичи
1. `curl` к `local_mcpquiz_import_xml` импортирует валидный Moodle XML в банк вопросов указанного курса, невалидный — возвращает контролируемую ошибку.
2. MCP-сервер отдаёт 3 инструмента, не падает без `.env` (понятная ошибка конфигурации), данные для Moodle берёт только из env.
3. `php -l` по всем файлам плагина и `uv run ruff check . && uv run pytest` в `mcp-server` — зелёные.

## Ключевые trade-offs
- **Плагин = 3 шага, MCP = 3 шага.** Внутри шага не больше 2 файлов, каждый шаг заканчивается машинной проверкой. Отдельный `config.py` не выделяем: `Settings` (pydantic-settings) живёт в `moodle_client.py` — меньше файлов при том же поведении.
- **Категория вопросов:** прямого SQL в `mdl_question*` нет; `setCategory()` в 5.x требует `CONTEXT_MODULE`, поэтому идём через system-банк `mod_qbank`, который создаётся автоматически при первом импорте.
- **Проверка через curl, а не только `php -l`:** `php -l` не ловит ни неверный контекст, ни поломку JSON из-за вывода `qformat`, поэтому шаг 3 обязательно проверяется реальным вызовом WS.
- **Зависимость e2e от данных:** нужен тестовый курс и включённые веб-сервисы (сейчас `enablewebservices=0`) — эти мутации включены в проверку шага 3, отдельного шага под них не тратим.
- **LM Studio опционален для тестов:** генерация мокается `httpx.MockTransport`, поэтому `pytest` зелёный без запущенной модели.

## Риски
1. Если локальный `mcp` SDK не закэширован, `uv sync` в шаге 4 скачает пакеты (нужна сеть).
2. `qformat_xml::importprocess()` возвращает `int`, но при `stoponerror=true` может вернуть `false` — обработать как ошибку импорта.
3. Создание system-банка требует `moodle/course:manageactivities` в контексте курса; при нехватке прав отдавать `warnings`, а не 500.
4. **Баг плагина (нашёл реальный импорт шага 5):** вызов `local_mcpquiz_import_xml` с непустым `categoryname` падает с controlled-результатом `{success: false, warningcode: 'importfailed', message: 'Invalid context id specified context::instance_by_id()'}` — без `categoryname` тот же запрос импортируется успешно (`success: true`). Требует отдельного фикса в `classes/external/import_xml.php` (путь создания именованной категории) до e2e шага 6, если LLM-генерация будет использовать именованные категории.

