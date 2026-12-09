# Moodle MCP Quiz Generator

Генератор и импортер тестовых вопросов для **Moodle 5.1+** на базе **Model Context Protocol (MCP)** и локальных LLM (LM Studio).

Проект связывает AI-агентов (VS Code Cline, DeepSeek Harness и др.) с банком вопросов Moodle 5.1: генерирует вопросы в формате Moodle XML через локальную модель, валидирует структуру и импортирует их в выбранный курс через собственный REST-веб-сервис.

## Возможности
- **Генерация Moodle XML (`generate_quiz_xml`):** создание вопросов по заданной теме, сложности и количеству через OpenAI-совместимый API (LM Studio).
- **Валидация XML (`validate_quiz_xml`):** проверка синтаксиса и структуры `<quiz>/<question>` до отправки в LMS.
- **Прямой импорт в Moodle 5.1 (`import_quiz_xml`):** загрузка вопросов в банк вопросов курса (`mod_qbank` / `CONTEXT_MODULE`) с дедупликацией и автоматическим созданием категорий.
- **Автосоздание теста (`create_quiz`):** создание элемента «Тест» (`mod_quiz`) на странице курса с автоматической привязкой импортированных вопросов и пересчётом баллов.

## Архитектура
Проект состоит из двух компонентов:
1. **`moodle-code/public/local/mcpquiz/`** — локальный PHP-плагин для Moodle 5.1.10 (`MOODLE_501_STABLE`), регистрирующий веб-сервисы `local_mcpquiz_import_xml` и `local_mcpquiz_create_quiz`.
2. **`mcp-server/`** — Python 3.11+ MCP-сервер (`mcp >= 2.3`, `httpx`, `pydantic-settings`).

Подробное описание внутренних механизмов и схемы взаимодействия см. в [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Требования
- **Moodle:** 5.1+ (протестировано на `5.1.10`, PostgreSQL 17, Docker)
- **Python:** 3.11+ и менеджер пакетов [uv](https://astral.sh)
- **LLM Backend:** LM Studio (или любой OpenAI-совместимый endpoint, например `http://localhost:1234/v1`)

## Быстрый старт

### 1. Установка плагина в Moodle
1. Скопируйте (или смонтируйте) папку `local/mcpquiz` в каталог `public/local/mcpquiz` вашей инсталляции Moodle.
2. Завершите установку через интерфейс администратора (**Администрирование -> Уведомления**) или CLI:
   ```bash
   php admin/cli/upgrade.php --non-interactive
   ```
3. Включите веб-сервисы и протокол REST (**Администрирование -> Сервер -> Веб-сервисы -> Обзор**).
4. Проверьте наличие сервиса **`mcpquiz`** (`local_mcpquiz_import_xml`, `local_mcpquiz_create_quiz`), назначьте пользователя и сгенерируйте для него REST-токен.

### 2. Настройка и запуск MCP-сервера
```bash
cd mcp-server
uv sync
```

Создайте файл `.env` в директории `mcp-server/` (или передавайте переменные через конфиг MCP-клиента):
```env
MOODLE_URL=http://localhost:8080
MOODLE_TOKEN=ваш_rest_токен_moodle
LLM_BASE_URL=http://localhost:1234/v1
LLM_MODEL=qwen4-35b-a3b@iq2_s
```

### 3. Подключение к MCP-клиенту (Cline / Claude Desktop / Harness)
Добавьте конфигурацию сервера в настройки вашего клиента:

```json
{
  "mcpServers": {
    "moodle-quiz": {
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
        "LLM_BASE_URL": "http://localhost:1234/v1",
        "LLM_MODEL": "qwen4-35b-a3b@iq2_s"
      }
    }
  }
}
```
*(Для запуска из Windows с сервером в WSL2 используйте `"command": "wsl.exe"` и передайте вызов `uv` через аргументы).*

## Примеры использования
После подключения MCP-сервера можно давать агенту естественные команды:
- *«Сгенерируй 5 вопросов средней сложности по теме "Нормализация баз данных" и импортируй их в курс ID 2 в категорию "БД / Лекция 3"».*
- *«Проверь этот Moodle XML на ошибки и загрузи его в курс 2».*

## Лицензия
MIT
