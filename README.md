# Moodle MCP

Импортер и валидатор курсов, тестовых вопросов для **Moodle 5.1+** на базе **Model Context Protocol (MCP)**.

Проект связывает AI-агентов (DeepSeek Harness и др.) с Moodle 5.1+: собирает Moodle XML из структурированных описаний вопросов, которые формирует сам агент (внешняя LLM сервером не вызывается), валидирует структуру и семантику, импортирует вопросы в выбранный курс через собственный REST-веб-сервис, а также читает материалы курса (конспекты) для подготовки вопросов на их основе.

> **Текущий релиз: v0.10.1** (`version.php` = `2026121802`) — патч-релиз по итогам аудита v0.10.0: проверка токена (`validate_context`) до поиска курса в `create_quiz`/`populate_course`, экономичная выборка имён категорий в `find_courses` (только текущая страница выдачи), оценка размера тела модуля в `get_course_structure` по минимальным колонкам, потолок страниц резолва `shortname` в MCP-клиенте и усиленная валидация Python-схем. Ключевая функциональность v0.10.0 сохранена: точечное обновление одного модуля по `cmid` — WS `local_mcp_update_module` и MCP-инструмент `update_module` (`page`/`book`/`url`/`resource`/`label`, `idnumber`, `visible`, draft-файл для `resource`), а также UI/l10n-задачи #54 и #55.

## Возможности
- **Сборка Moodle XML (`generate_quiz_xml`):** детерминированная сборка документа `<quiz>` из структурированных вопросов, присланных агентом (`type`, `questiontext`, `answers`/`truefalse_answer`, `feedback`); `fraction` и подписи вариантов выставляет сервер, поэтому инверсия «верно/неверно» невозможна. Поддерживаются типы `multichoice`, `truefalse` и `shortanswer` (`ShortAnswerSpec` + union-ответы `QuizAnswerSpec | ShortAnswerSpec | str`, `<usecase>` 0/1, обязателен ответ с `fraction == 100`). Встроенный санитайзер экранирует «голый» `&`, плейсхолдеры вида `<порт>` и любые теги вне безопасного подмножества HTML (оставляются только разрешённые теги вроде `<b>`, `<i>`, `<p>`, `<br>`).
- **Валидация XML (`validate_quiz_xml`):** проверка синтаксиса и структуры `<quiz>/<question>`, связки `fraction` ↔ `feedback` у `truefalse`, требования, что тексты ответов `truefalse` — строго `true`/`false` (иначе Moodle угадывает правильный ответ по порядку, а не по `fraction`), обязательного `<usecase>` (0|1) и ответа с `fraction="100"` у `shortanswer`, отсутствия CJK-иероглифов в кириллических/латинских текстах до отправки в LMS, а также предупреждение о неэкранированных угловых скобках `<...>` вне разрешённых HTML-тегов (Moodle вырежет их при импорте).
- **Прямой импорт в Moodle 5.1 (`import_quiz_xml`):** загрузка вопросов в банк вопросов курса (`mod_qbank` / `CONTEXT_MODULE`) с дедупликацией и автоматическим созданием категорий.
- **Автосоздание теста (`create_quiz`):** создание элемента «Тест» (`mod_quiz`) на странице курса с привязкой переданных ID вопросов и пересчётом баллов. `intro` санитизируется на стороне MCP-сервера (`sanitize_html_fragment()` через `nh3`, whitelist тегов/атрибутов) перед отправкой в Moodle (#8).
- **Создание и наполнение курса (`build_or_update_course`):** один вызов превращает Markdown-схему `CourseSchema` в категорию + курс + секции + модули `label`/`page`/`book`/`resource`/`url`/`quiz`/`assign`; повторный запуск идемпотентно обновляет тот же курс (поиск по `shortname`), тексты конвертируются Markdown -> очищенный HTML. У каждого модуля можно задать `idnumber`: повторный запуск находит модуль по нему (даже при переименовании), переносит между секциями с сохранением `cmid` и предупреждает о дубликатах `idnumber`. В режиме `replace` уменьшение числа вопросов существующего теста блокируется (`quizshrinkblocked`), если явно не передан `allow_shrink=true` (#43).
- **Чтение структуры курса (`list_course_materials`):** дерево `sections[] -> modules[]` без контента — для выбора модулей по `char_count_estimate`; каждая секция и модуль несут `visible` (0/1; `0` — скрыто от студентов), модули — `idnumber` и `is_system`, модули `url` — поле `url` с внешней ссылкой. Системный банк вопросов (`qbank`) по умолчанию отфильтрован; вернуть его можно параметром `include_system=true`.
- **Чтение материалов курса (`get_course_materials`):** пакетное извлечение очищенного текста/Markdown модулей `page`, `book`, `label`, `resource` (файлы `.txt/.md/.html/.docx/.pdf`), `quiz` (вопросы с вариантами и отметкой правильного), `assign` (макс. балл, сроки, типы сдачи и очищенный `intro`) и `url` (только внешняя ссылка; плейсхолдер `http://`/`https://` трактуется как отсутствие ссылки) с обрезкой под бюджет контекста LLM.
- **Поиск курсов (`find_courses`):** поиск курсов по подстроке `shortname`/`fullname` с фильтром по категории и пагинацией (`offset`/`limit`, 1..200, по умолчанию 50). Фильтрация выполняется на стороне БД через Moodle DML API (`sql_like` + `sql_compare_text`, без полного скана курсов в PHP); ответ дополнён полями `total` (общее число найденных курсов) и `has_more` (есть ли ещё курсы за пределами текущей страницы). Скрытые курсы отдаются только при наличии `moodle/course:viewhiddencourses`. Позволяет адресовать инструменты чтения и наполнения не только числовым `courseid`, но и `shortname`.
- **Очистка пустых секций (`cleanup_empty_sections`, v0.4.0):** удаляет видимые секции курса без модулей и без текстового summary (`dry_run=true` — только отчёт); секция 0 («Общее») и скрытые секции не трогаются. В `build_or_update_course` включается флагом схемы `remove_empty_sections=true` (число удалённых секций — в `sectionsdeleted`).
- **Загрузка ресурса-файла (`upload_course_resource`, v0.4.0):** загружает файл (≤ 15 МБ) в draft-зону пользователя (`local_mcp_upload_draft_file`) и создаёт/обновляет модуль `resource` в указанной секции (`display` 0..6 задаёт режим отображения). Источник — строго один: локальный путь `file_path` **или** удалённая передача `file_content_base64` + `filename` (декодирование в память, без временных файлов на сервере MCP); `filename` проверяется на Path Traversal, размер — на лимит 15 МБ до сетевых вызовов.
- **Точечное обновление модуля (`update_module`, v0.10.0):** обновляет ОДИН существующий модуль по `cmid` (`page`/`book`/`url`/`resource`/`label`) без пересборки секций: `name`/`intro`/`content` (Markdown → HTML), главы книги (`chapters`), `externalurl`/`display` для `url`, `file_path` или `filename` + `file_content_base64` для `resource` (файл уходит в draft-зону → `draftitemid`), а также `idnumber` (≤100) и `visible` (0|1).
- **Автонастройка сервисного аккаунта (v0.9.0, `local_mcp_setup`):** UI-мастер *Site administration -> Plugins -> Local plugins -> MCP service account setup* (`/local/mcp/setup.php`) и CLI `php public/local/mcp/cli/setup_service_user.php` (`--check`, `--rotate-token`, `--iprestriction`, `--validuntil`) включают веб-сервисы и REST, создают/синхронизируют роль `mcp_service` (34 capability), создают сервисного пользователя, авторизуют его в сервисе `mcp` и выпускают постоянный токен (показывается один раз, в конфиг не сохраняется). Страница мастера показывает 5 диагностических проверок (веб-сервисы, REST, сервис `mcp`, capability роли, пользователь и токен).

## Архитектура
Проект состоит из двух компонентов:
1. **`moodle-code/public/local/mcp/`** — локальный PHP-плагин для Moodle 5.1.10 (`MOODLE_501_STABLE`), регистрирующий веб-сервисы `local_mcp_import_xml`, `local_mcp_create_quiz`, `local_mcp_get_course_structure`, `local_mcp_get_module_content`, `local_mcp_find_courses`, `local_mcp_find_or_create_category`, `local_mcp_ensure_course`, `local_mcp_populate_course`, `local_mcp_delete_empty_sections`, `local_mcp_upload_draft_file` и `local_mcp_update_module`.
2. **`mcp-server/`** — Python 3.11+ MCP-сервер (`mcp >= 2.3`, `httpx`, `pydantic-settings`, `markdown`, `nh3`). Поставляется с `mcp-server/Dockerfile` (база `ghcr.io/astral-sh/uv:python3.14-trixie-slim`, непривилегированный `appuser`, `streamable-http` по умолчанию) и автономным `docker-compose.mcp.yml` (образ `moodle-mcp:0.10.1`, публикация `127.0.0.1:8000:8000`).

## Документация
- [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) — внутреннее устройство системы, поток данных между компонентами и контракты веб-сервисов.
- [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) — руководство по развёртыванию в Production и Staging: архитектура размещения, критическое правило совпадения `MOODLE_URL` с `$CFG->wwwroot`, настройка плагина и сервисного пользователя, Docker/`systemd`, обновление релизов и smoke-проверка.

## Требования
- **Moodle:** 5.1+ (протестировано на `5.1.10`: dev — PostgreSQL 17, staging/prod — MySQL 8.4, Docker)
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

В Docker пробросьте порт (`-p 8000:8000`) и задайте `MCP_HOST=0.0.0.0`; клиент подключается к `http://<host>:<port>/mcp` вместо запуска stdio-команды. Готовый образ собирается из `mcp-server/Dockerfile` (Python 3.14, `uv`), запуск — через `docker compose -f docker-compose.mcp.yml up -d`; подробности развёртывания — в [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).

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

## Создание и наполнение курса (`build_or_update_course`, v0.8.0)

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
        {"type": "assign", "name": "Домашняя работа", "intro": "Сдать конспект",
         "duedate": 1893456000, "grade": 75, "submissiontypes": "onlinetext,file"},
        {"type": "quiz", "name": "Тест по нормализации", "xmlcontent": "<quiz>...</quiz>", "maxgrade": 25.5}
      ]
    }
  ]
}
```

Правила схемы:
- **Markdown -> HTML:** все тексты (`summary`, `intro`, `content`, главы книги) задаются в Markdown и конвертируются в очищенный HTML (`markdown` с расширениями `extra`/`sane_lists` + `nh3.clean()` по whitelist тегов `p`, `br`, `strong`, `em`, `b`, `i`, `ul/ol/li`, `h1`–`h6`, `a`, `code`, `pre`, `blockquote`, `table`, `thead`, `tbody`, `tr`, `th`, `td`, `hr` и атрибутов `a[href,title]`) до отправки в Moodle.
- **Типы модулей:** `label` (`content`), `page` (`name`, `intro`, `content`), `book` (`name`, `intro`, `chapters[]`), `resource` (`name`, `file_path` — локальный файл ≤ 15 МБ грузится в draft-зону, `display` 0..6 — режим отображения), `url` (`name`, `externalurl` — http/https, `display` 0..6), `quiz` (`name`, `intro`, `maxgrade`), `assign` (`name`, `intro`, `duedate`, `allowsubmissionsfromdate`, `grade`, `submissiontypes` — `onlinetext`/`file`/`onlinetext,file`). Каждая секция и модуль несут `visible` (0/1, дефолт 1), любой модуль — опциональный `idnumber` (≤ 100 символов; используется для идемпотентного матчинга и переноса модуля между секциями с сохранением `cmid`).
- **Источник вопросов quiz:** ровно один из `question_ids` (id из банка вопросов курса) **или** `xmlcontent` (inline Moodle XML, проверяется локально до сетевых вызовов); при одновременной передаче обоих — ошибка валидации, при отсутствии обоих — предупреждение `quizwithoutquestions`. Inline-XML импортируется в подкатегорию `"<fullname>/Quiz N"`.
- **Секции:** `sectionnum = -1` — секция ищется по точному имени `name` и добавляется в конец курса, если не найдена.
- **Очистка пустых секций:** флаг схемы `remove_empty_sections=true` удаляет после наполнения видимые секции без модулей (секция 0 и скрытые не трогаются); число удалённых возвращается в `sectionsdeleted`.
- **Идемпотентность:** курс ищется по `shortname` и обновляется, а не дублируется; категория ищется по имени. `mode="replace"` (по умолчанию) обновляет модули целевых секций на месте с сохранением `cmid` и удаляет только отсутствующие в схеме, `mode="append"` только добавляет новые. `visible_on_create` (0/1) задаёт видимость только при создании курса.
- **Защита от усечения теста (#43):** в `mode="replace"` обновление quiz-модуля меньшим числом вопросов, чем сейчас в тесте, отклоняется ошибкой `quizshrinkblocked` (в тексте — старое/новое число вопросов и подсказка `allow_shrink`); передайте `allow_shrink=true`, чтобы разрешить осознанное сокращение. В `mode="append"` существующий тест не усекается.
- **Ответ:** `courseid`, `categoryid`, `created`, `sectionsprocessed`, `modulescreated`, `modulesupdated`, `modulesdeleted`, `modules[]` (по каждому модулю: `modname`, `name`, `action`, `cmid`), `warnings[]`.

## Тестирование

Плагин покрыт PHPUnit-сьютом `local_mcp_testsuite`, Python MCP-сервер — `pytest` (без реальной сети: `httpx.MockTransport`). Перед продом обязателен прогон PHPUnit на **MySQL 8.4** (staging), т.к. dev работает на PostgreSQL 17 (`mysql`-специфика: регистронезависимая коллация, `ONLY_FULL_GROUP_BY`, `PAD SPACE`).

```bash
# Python: линтер и тесты
cd mcp-server && uv run ruff check . && uv run pytest

# PHPUnit на PostgreSQL 17 (dev)
docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite

# PHPUnit на MySQL 8.4 (staging; требует phpunit_* в staging/config.php)
docker compose -f docker-compose.staging.yml up -d --wait db-staging moodle-staging
docker compose -f docker-compose.staging.yml exec -T -w /var/www/moodle moodle-staging \
  php public/admin/tool/phpunit/cli/init.php
docker compose -f docker-compose.staging.yml exec -T -w /var/www/moodle moodle-staging \
  vendor/bin/phpunit --testsuite local_mcp_testsuite
```

## Лицензия
MIT
