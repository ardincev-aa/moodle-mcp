# Moodle MCP Quiz Generator

Импортер и валидатор тестовых вопросов для **Moodle 5.1+** на базе **Model Context Protocol (MCP)**.

Проект связывает AI-агентов (VS Code Cline, DeepSeek Harness и др.) с Moodle 5.1: собирает Moodle XML из структурированных описаний вопросов, которые формирует сам агент (внешняя LLM сервером не вызывается), валидирует структуру и семантику, импортирует вопросы в выбранный курс через собственный REST-веб-сервис, а также читает материалы курса (конспекты) для подготовки вопросов на их основе.

> **Текущий релиз: v0.5.0** — минорный релиз: поддержка модуля `url` (`mod_url`) в `populate_course`, структуре курса и чтении материалов (#42), per-module `visible` (0|1) для секций и модулей, транспорт `streamable-http`, удалённая передача файла ресурса (`file_content_base64`), декомпозиция `server.py` (`course_tools.py` + `_shared.py`) и канонизация пробелов в именах категорий (#41).

## Возможности
- **Сборка Moodle XML (`generate_quiz_xml`):** детерминированная сборка документа `<quiz>` из структурированных вопросов, присланных агентом (`type`, `questiontext`, `answers`/`truefalse_answer`, `feedback`); `fraction` и подписи вариантов выставляет сервер, поэтому инверсия «верно/неверно» невозможна.
- **Валидация XML (`validate_quiz_xml`):** проверка синтаксиса и структуры `<quiz>/<question>`, связки `fraction` ↔ `feedback` у `truefalse`, требования, что тексты ответов `truefalse` — строго `true`/`false` (иначе Moodle угадывает правильный ответ по порядку, а не по `fraction`), и отсутствия CJK-иероглифов в кириллических/латинских текстах до отправки в LMS.
- **Прямой импорт в Moodle 5.1 (`import_quiz_xml`):** загрузка вопросов в банк вопросов курса (`mod_qbank` / `CONTEXT_MODULE`) с дедупликацией и автоматическим созданием категорий.
- **Автосоздание теста (`create_quiz`):** создание элемента «Тест» (`mod_quiz`) на странице курса с привязкой переданных ID вопросов и пересчётом баллов.
- **Создание и наполнение курса (`build_or_update_course`, v0.3.0):** один вызов превращает Markdown-схему `CourseSchema` в категорию + курс + секции + модули `label`/`page`/`book`/`quiz`; повторный запуск идемпотентно обновляет тот же курс (поиск по `shortname`), тексты конвертируются Markdown -> очищенный HTML.
- **Чтение структуры курса (`list_course_materials`):** дерево `sections[] -> modules[]` без контента — для выбора модулей по `char_count_estimate`; каждая секция и модуль несут `visible` (0/1; `0` — скрыто от студентов), модули `url` — поле `url` с внешней ссылкой.
- **Чтение материалов курса (`get_course_materials`):** пакетное извлечение очищенного текста/Markdown модулей `page`, `book`, `label`, `resource` (файлы `.txt/.md/.html/.docx/.pdf`) с обрезкой под бюджет контекста LLM.
- **Поиск курсов (`find_courses`):** поиск курсов по подстроке `shortname`/`fullname` с фильтром по категории и лимитом выдачи (1..100); скрытые курсы отдаются только при наличии `moodle/course:viewhiddencourses`. Позволяет адресовать инструменты чтения и наполнения не только числовым `courseid`, но и `shortname`.
- **Очистка пустых секций (`cleanup_empty_sections`, v0.4.0):** удаляет видимые секции курса без модулей (`dry_run=true` — только отчёт); секция 0 («Общее») и скрытые секции не трогаются. В `build_or_update_course` включается флагом схемы `remove_empty_sections=true` (число удалённых секций — в `sectionsdeleted`).
- **Загрузка ресурса-файла (`upload_course_resource`, v0.4.0):** загружает файл (≤ 15 МБ) в draft-зону пользователя (`local_mcp_upload_draft_file`) и создаёт/обновляет модуль `resource` в указанной секции (`display` 0..6 задаёт режим отображения). Источник — строго один: локальный путь `file_path` **или** удалённая передача `file_content_base64` + `filename` (декодирование в память, без временных файлов на сервере MCP); `filename` проверяется на Path Traversal, размер — на лимит 15 МБ до сетевых вызовов.

## Архитектура
Проект состоит из двух компонентов:
1. **`moodle-code/public/local/mcp/`** — локальный PHP-плагин для Moodle 5.1.10 (`MOODLE_501_STABLE`), регистрирующий веб-сервисы `local_mcp_import_xml`, `local_mcp_create_quiz`, `local_mcp_get_course_structure`, `local_mcp_get_module_content`, `local_mcp_find_courses`, `local_mcp_find_or_create_category`, `local_mcp_ensure_course`, `local_mcp_populate_course`, `local_mcp_delete_empty_sections` и `local_mcp_upload_draft_file`.
2. **`mcp-server/`** — Python 3.11+ MCP-сервер (`mcp >= 2.3`, `httpx`, `pydantic-settings`, `markdown`, `nh3`).

Подробное описание внутренних механизмов и схемы взаимодействия см. в [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Требования
- **Moodle:** 5.1+ (протестировано на `5.1.10`, PostgreSQL 17, Docker)
- **Python:** 3.11+ и менеджер пакетов [uv](https://astral.sh)
- **Зависимости Python MCP-сервера:** `mcp >= 2.3`, `httpx`, `pydantic-settings`, `markdown`, `nh3` (см. `mcp-server/pyproject.toml`).
- **pdftotext (`poppler-utils`):** для чтения `.pdf`-материалов курса. Устанавливается автоматически через кастомный `Dockerfile` в `moodle-code/` (сервис `moodle` собирается из него, а не берётся готовый образ).

## Быстрый старт

### 1. Установка плагина в Moodle
1. Скопируйте (или смонтируйте) папку `local/mcp` в каталог `public/local/mcp` вашей инсталляции Moodle.
2. Завершите установку через интерфейс администратора (**Администрирование -> Уведомления**) или CLI:
   ```bash
   php admin/cli/upgrade.php --non-interactive
   ```
3. Включите веб-сервисы и протокол REST (**Администрирование -> Сервер -> Веб-сервисы -> Обзор**).
4. Проверьте наличие сервиса **`mcp`** (`local_mcp_import_xml`, `local_mcp_create_quiz`, `local_mcp_get_course_structure`, `local_mcp_get_module_content`, `local_mcp_find_courses`, `local_mcp_find_or_create_category`, `local_mcp_ensure_course`, `local_mcp_populate_course`, `local_mcp_delete_empty_sections`, `local_mcp_upload_draft_file`), назначьте пользователя и сгенерируйте для него REST-токен.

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
```

#### Транспорт MCP-сервера

По умолчанию сервер работает через **stdio** (локальный запуск для MCP-клиентов). Для удалённого доступа или контейнеризации доступен транспорт **streamable-http** (настройка через переменные окружения или CLI-флаги):

| Переменная | CLI-флаг | По умолчанию | Описание |
|---|---|---|---|
| `MCP_TRANSPORT` | `--transport` | `stdio` | `stdio`, `streamable-http` или `sse` |
| `MCP_HOST` | `--host` | `127.0.0.1` | Хост (streamable-http) |
| `MCP_PORT` | `--port` | `8000` | Порт (streamable-http) |
| `MCP_PATH` | `--path` | `/mcp` | Путь endpoint (streamable-http) |
| `MCP_MAX_REQUEST_BODY_SIZE` | `--max-request-body-size` | `26214400` | Лимит тела запроса, байт (25 МиБ — под файлы ≤ 15 МБ в base64) |

```bash
# через переменные окружения
MCP_TRANSPORT=streamable-http MCP_HOST=0.0.0.0 MCP_PORT=8000 uv run moodle-mcp
# через CLI-флаги
uv run moodle-mcp --transport streamable-http --host 0.0.0.0 --port 8000
```

В Docker пробросьте порт (`-p 8000:8000`) и задайте `MCP_HOST=0.0.0.0`; клиент подключается к `http://<host>:<port>/mcp` вместо запуска stdio-команды.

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
        "MOODLE_SERVICE": "mcp"
      }
    }
  }
}
```
*(Для запуска из Windows с сервером в WSL2 используйте `"command": "wsl.exe"` и передайте вызов `uv` через аргументы).*

## Примеры использования
После подключения MCP-сервера можно давать агенту естественные команды:
- *«Составь 5 вопросов средней сложности по теме "Нормализация баз данных" и импортируй их в курс ID 2 в категорию "БД / Лекция 3"».*
- *«Проверь этот Moodle XML на ошибки и загрузи его в курс 2».*
- *«Прочитай материалы курса 5 (сначала структура, затем выбранные модули) и сгенерируй тест по конспектам».*
- *«Создай курс "DB-101" в категории "Корпоративное обучение" по схеме из 2 секций: конспект, книга и тест на 25.5 балла».* — один вызов `build_or_update_course` создаст категорию, курс, секции и модули; повторный вызов обновит тот же курс.

Чтение материалов двухэтапное: `list_course_materials(courseid)` возвращает дерево секций/модулей с оценкой объёма (`char_count_estimate`), после чего `get_course_materials(courseid, cmids=[...])` отдаёт очищенный текст выбранных модулей. По умолчанию суммарный лимит — 60000 символов (`max_chars`); при превышении текст обрезается с маркером `[TRUNCATED: ...]`, а пропущенные `cm_ids` возвращаются в `omitted_cmids`.

## Создание и наполнение курса (`build_or_update_course`, v0.4.1)

Инструмент `build_or_update_course` за один вызов проходит цепочку
`find_or_create_category` -> `ensure_course` -> (импорт inline-XML вопросов quiz-модулей) -> `populate_course`,
принимая структуру курса как Markdown-схему `CourseSchema`:

```json
{
  "shortname": "DB-101",
  "fullname": "Базы данных, часть 1",
  "summary": "## Цели курса\nОсновы проектирования реляционных БД.",
  "sections": [
    {
      "sectionnum": 0,
      "name": "Общее",
      "visible": 1,
      "modules": [{"type": "label", "content": "Добро пожаловать на курс **DB-101**!"}]
    },
    {
      "sectionnum": 1,
      "name": "Нормализация",
      "summary": "1НФ -> 3НФ",
      "visible": 1,
      "modules": [
        {"type": "page", "name": "Конспект: 1НФ-3НФ", "intro": "Кратко о теме", "content": "## 1НФ\n..."},
        {"type": "book", "name": "Практикум",
         "chapters": [{"title": "Глава 1", "content": "...", "subchapter": 0}]},
        {"type": "url", "name": "Вики", "externalurl": "https://wiki.example.com", "display": 0},
        {"type": "quiz", "name": "Тест по нормализации", "xmlcontent": "<quiz>...</quiz>", "maxgrade": 25.5}
      ]
    }
  ]
}
```

Правила схемы:
- **Markdown -> HTML:** все тексты (`summary`, `intro`, `content`, главы книги) задаются в Markdown и конвертируются в очищенный HTML (`markdown` с расширениями `extra`/`sane_lists` + `nh3.clean()` по whitelist тегов и атрибутов) до отправки в Moodle.
- **Типы модулей:** `label` (`content`), `page` (`name`, `intro`, `content`), `book` (`name`, `intro`, `chapters[]`), `resource` (`name`, `file_path` — локальный файл ≤ 15 МБ грузится в draft-зону, `display` 0..6 — режим отображения), `url` (`name`, `externalurl` — http/https, `display` 0..6), `quiz` (`name`, `intro`, `maxgrade`). Каждая секция и модуль несут `visible` (0/1, дефолт 1).
- **Источник вопросов quiz:** ровно один из `question_ids` (id из банка вопросов курса) **или** `xmlcontent` (inline Moodle XML, проверяется локально до сетевых вызовов); при одновременной передаче обоих — ошибка валидации, при отсутствии обоих — предупреждение `quizwithoutquestions`. Inline-XML импортируется в подкатегорию `"<fullname>/Quiz N"`.
- **Секции:** `sectionnum = -1` — секция ищется по точному имени `name` и добавляется в конец курса, если не найдена.
- **Очистка пустых секций:** флаг схемы `remove_empty_sections=true` удаляет после наполнения видимые секции без модулей (секция 0 и скрытые не трогаются); число удалённых возвращается в `sectionsdeleted`.
- **Идемпотентность:** курс ищется по `shortname` и обновляется, а не дублируется; категория ищется по имени. `mode="replace"` (по умолчанию) обновляет модули целевых секций на месте с сохранением `cmid` и удаляет только отсутствующие в схеме, `mode="append"` только добавляет новые. `visible_on_create` (0/1) задаёт видимость только при создании курса.
- **Ответ:** `courseid`, `categoryid`, `created`, `sectionsprocessed`, `modulescreated`, `modulesupdated`, `modulesdeleted`, `modules[]` (по каждому модулю: `modname`, `name`, `action`, `cmid`), `warnings[]`.

## Лицензия
MIT
