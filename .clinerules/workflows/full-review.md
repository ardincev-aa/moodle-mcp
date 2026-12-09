# Полный аудит проекта (Рекомендуемая модель: DeepSeek v4 Pro в НОВОЙ сессии Cline)

Проведи глубокий независимый аудит кодовой базы проекта **Moodle MCP Quiz Generator**.

## Ограничение области (Защита контекста)
- **СТРОГО ЗАПРЕЩЕНО** читать файлы ядра Moodle в `moodle-code/` за пределами `moodle-code/public/local/mcpquiz/`.
- Анализируй только:
  1. `moodle-code/public/local/mcpquiz/` (весь код плагина и `tests/`)
  2. `mcp-server/` (исключая `.venv`, `__pycache__`, `.pytest_cache`)
  3. `AGENTS.md`, `.clinerules/`, `README.md`, `docs/`

## Чек-лист проверки
1. **Moodle 5.1 & Безопасность (PHP):**
   - Корректность работы с банком вопросов (`mod_qbank`, `CONTEXT_MODULE`, `question_bank_helper`) и модулями курса (`mod_quiz`, `add_moduleinfo`).
   - Проверка прав доступа (`require_capability`), валидация параметров (`validate_parameters`), защита от SQL-инъекций и XSS.
   - Наличие `privacy/provider.php` (GDPR) и корректность `version.php` / `db/services.php`.
2. **MCP-сервер & Типизация (Python 3.12):**
   - Соответствие спецификации `mcp >= 2.3` (`MCPServer`), строгая типизация (отсутствие сырого `Any`).
   - Обработка таймаутов, сетевых ошибок `httpx` (LM Studio и Moodle REST API) и некорректного XML.
   - Актуальность зависимостей в `pyproject.toml`.
3. **Покрытие тестами (Обязательный прогон):**
   - Запусти `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcpquiz/tests/external_test.php` и `cd mcp-server && uv run pytest`.
   - Проверь, что все публичные веб-сервисы и MCP-инструменты покрыты тестами (успешные сценарии, права доступа, ошибки валидации).
4. **Согласованность и документация:**
   - Совпадение имен параметров и типов между Python-клиентом и PHP `external_function_parameters`.
   - Актуальность `AGENTS.md`, `.clinerules/moodle-api-notes.md`, `README.md` и `docs/ARCHITECTURE.md`.

## Формат отчета
Раздели найденные проблемы по уровням критичности:
- **[CRITICAL]** — баги, уязвимости, поломки совместимости с Moodle 5.1 (требуют исправления до релиза).
- **[WARNING]** — проблемы надежности, обработки ошибок, типизации, пробелы в тестах.
- **[NIT]** — улучшения читаемости и стиля.

Для каждой проблемы укажи: `Файл:строка` -> `Суть проблемы` -> `Как исправить`.
