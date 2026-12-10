# Moodle MCP Quiz Generator

Генератор и импортер тестовых вопросов для **Moodle 5.1+** на базе **Model Context Protocol (MCP)** и локальных LLM (LM Studio).

Проект связывает AI-агентов (VS Code Cline, DeepSeek Harness и др.) с Moodle 5.1: генерирует вопросы в формате Moodle XML через локальную модель, валидирует структуру и импортирует их в выбранный курс через собственный REST-веб-сервис, а также читает материалы курса (конспекты) для генерации вопросов на их основе.

## Возможности
- **Генерация Moodle XML (`generate_quiz_xml`):** создание вопросов по заданной теме, сложности и количеству через OpenAI-совместимый API (LM Studio).
- **Валидация XML (`validate_quiz_xml`):** проверка синтаксиса и структуры `<quiz>/<question>` до отправки в LMS.
- **Прямой импорт в Moodle 5.1 (`import_quiz_xml`):** загрузка вопросов в банк вопросов курса (`mod_qbank` / `CONTEXT_MODULE`) с дедупликацией и автоматическим созданием категорий.
- **Автосоздание теста (`create_quiz`):** создание элемента «Тест» (`mod_quiz`) на странице курса с привязкой переданных ID вопросов и пересчётом баллов.
- **Чтение структуры курса (`list_course_materials`):** дерево `sections[] -> modules[]` без контента — для выбора модулей по `char_count_estimate`.
- **Чтение материалов курса (`get_course_materials`):** пакетное извлечение очищенного текста/Markdown модулей `page`, `book`, `label`, `resource` (файлы `.txt/.md/.html/.docx/.pdf`) с обрезкой под бюджет контекста LLM.

## Архитектура
Проект состоит из двух компонентов:
1. **`moodle-code/public/local/mcp/`** — локальный PHP-плагин для Moodle 5.1.10 (`MOODLE_501_STABLE`), регистрирующий веб-сервисы `local_mcp_import_xml`, `local_mcp_create_quiz`, `local_mcp_get_course_structure` и `local_mcp_get_module_content`.
2. **`mcp-server/`** — Python 3.11+ MCP-сервер (`mcp >= 2.3`, `httpx`, `pydantic-settings`).

Подробное описание внутренних механизмов и схемы взаимодействия см. в [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Требования
- **Moodle:** 5.1+ (протестировано на `5.1.10`, PostgreSQL 17, Docker)
- **Python:** 3.11+ и менеджер пакетов [uv](https://astral.sh)
- **LLM Backend:** LM Studio (или любой OpenAI-совместимый endpoint, например `http://localhost:1234/v1`)
- **pdftotext (`poppler-utils`):** для чтения `.pdf`-материалов курса. Устанавливается автоматически через кастомный `Dockerfile` в `moodle-code/` (сервис `moodle` собирается из него, а не берётся готовый образ).

## Быстрый старт

### 1. Установка плагина в Moodle
1. Скопируйте (или смонтируйте) папку `local/mcp` в каталог `public/local/mcp` вашей инсталляции Moodle.
2. Завершите установку через интерфейс администратора (**Администрирование -> Уведомления**) или CLI:
   ```bash
   php admin/cli/upgrade.php --non-interactive
   ```
3. Включите веб-сервисы и протокол REST (**Администрирование -> Сервер -> Веб-сервисы -> Обзор**).
4. Проверьте наличие сервиса **`mcp`** (`local_mcp_import_xml`, `local_mcp_create_quiz`, `local_mcp_get_course_structure`, `local_mcp_get_module_content`), назначьте пользователя и сгенерируйте для него REST-токен.

### 2. Настройка и запуск MCP-сервера
```bash
cd mcp-server
uv sync
```

Создайте файл `.env` в директории `mcp-server/` (или передавайте переменные через конфиг MCP-клиента):
```env
# Базовый URL Moodle (без завершающего слэша)
MOODLE_URL=http://localhost:8080

# Перманентный токен веб-сервиса, выданного для сервиса 'mcp'
MOODLE_TOKEN=ваш_rest_токен_moodle

# Имя зарегистрированного WS-сервиса плагина local_mcp (обычно mcp)
MOODLE_SERVICE=mcp

# OpenAI-compatible endpoint локальной модели (LM Studio) и её идентификатор
LMSTUDIO_URL=http://localhost:1234/v1
LMSTUDIO_MODEL=qwen4-35b-a3b@iq2_s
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
        "LMSTUDIO_URL": "http://localhost:1234/v1",
        "LMSTUDIO_MODEL": "qwen4-35b-a3b@iq2_s"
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
- *«Прочитай материалы курса 5 (сначала структура, затем выбранные модули) и сгенерируй тест по конспектам».*

Чтение материалов двухэтапное: `list_course_materials(courseid)` возвращает дерево секций/модулей с оценкой объёма (`char_count_estimate`), после чего `get_course_materials(courseid, cmids=[...])` отдаёт очищенный текст выбранных модулей. По умолчанию суммарный лимит — 60000 символов (`max_chars`); при превышении текст обрезается с маркером `[TRUNCATED: ...]`, а пропущенные `cm_ids` возвращаются в `omitted_cmids`.

## Лицензия
MIT
