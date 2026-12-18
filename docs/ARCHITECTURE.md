# Архитектура Moodle MCP

Документ описывает внутреннее устройство системы, поток данных между компонентами и архитектурные решения, принятые для совместимости с **Moodle 5.1+**.

> **Текущий релиз: v0.10.1** (v0.10.0, v0.9.2): патч-релиз по итогам аудита v0.10.0 — `validate_context()` до поиска курса в `create_quiz`/`populate_course`, выборка имён категорий только текущей страницы в `find_courses`, минимальные колонки в оценке структуры `get_course_structure`, потолок страниц резолва `shortname` и усиленная валидация Python-схем. Ключевое из v0.10.0: точечное обновление одного модуля по `cmid` — WS `local_mcp_update_module` (`\local_mcp\external\update_module`) и MCP-инструмент `update_module`: `page`/`book`/`url`/`resource`/`label`, `idnumber`/`visible`, draft-файл для `resource`; ядро обновления — `module_processor::update_module(..., allowshrink=false)`. Закрыты #54 (русская локализация `lang/ru`, ключи `setupstatus*`) и #55 (адаптивная вёрстка `setup.php`).

## 1. Общая схема взаимодействия

```text
+-------------------+    MCP (stdio / http)   +-----------------------+
|   AI Client       | <---------------------> |   Python MCP Server   |
| (Cline / Harness) |   структурированные     |    (mcp >= 2.3)       |
|  = LLM-контент    |   вопросы / XML         |   сборка + валидация  |
+-------------------+                         +-----------+-----------+
                                                          |
                                                          | Moodle REST API
                                                          v
                                            +-----------------------------+
                                            |        Moodle 5.1.10        |
                                            |   local_mcp plugin          |
                                            +-------------+---------------+
                                                          |
                                            +-------------v---------------+
                                            |  mod_qbank / qformat_xml    |
                                            |     (PostgreSQL 17)         |
                                            +-----------------------------+
```

> **Транспорт:** по умолчанию — `stdio` (локальный запуск). Для удалённого доступа или Docker поддерживается `streamable-http` (`MCP_TRANSPORT`/`MCP_HOST`/`MCP_PORT`/`MCP_PATH`/`MCP_MAX_REQUEST_BODY_SIZE`; подробности — README, раздел «Настройка и запуск MCP-сервера»). Контейнеризация: `mcp-server/Dockerfile` (`ghcr.io/astral-sh/uv:python3.14-trixie-slim`, непривилегированный `appuser`, `streamable-http` по умолчанию) и автономный `docker-compose.mcp.yml` (образ `moodle-mcp:0.10.1`, публикация `127.0.0.1:8000:8000`); пошаговая выкладка — в `docs/DEPLOYMENT.md`.

Содержание вопросов формирует агент-клиент (LLM на стороне клиента): MCP-сервер не вызывает внешнюю LLM, а только собирает из присланной структуры корректный XML (`generate_quiz_xml`) и валидирует его.

## 2. Компоненты системы

### 2.1. Python MCP-сервер (`mcp-server/`)
Реализован на базе официального SDK `mcp` (`MCPServer`) с использованием асинхронного HTTP-клиента `httpx` и конфигурации через `pydantic-settings`. Транспорт настраивается через `parse_transport_args()`: `stdio` (по умолчанию), `streamable-http` или `sse`; для streamable-http передаются `host`, `port`, `streamable_http_path` и `max_request_body_size` (по умолчанию 25 МиБ — под удалённую передачу файлов ≤ 15 МБ в base64).

**Экспортируемые MCP-инструменты:**
1. **`generate_quiz_xml`**
   - **Назначение:** детерминированная сборка Moodle XML (`quiz_builder.py`) из структурированных вопросов, присланных агентом (`type`, `questiontext`, `answers`/`truefalse_answer`, `correct_feedback`/`incorrect_feedback`). Внешняя LLM **не вызывается**: зависимость от LM Studio (`LMSTUDIO_URL`/`LMSTUDIO_MODEL`) удалена в рамках Issue #17. Поддерживаемые типы — `multichoice`, `truefalse`, `shortanswer` (v0.7.0): для `shortanswer` используется `ShortAnswerSpec` (`text`, `fraction`, `feedback`) и union-ответы `QuizAnswerSpec | ShortAnswerSpec | str`; рендер `_render_shortanswer_answers()` выставляет `<usecase>` (0/1), требует ≥ 1 ответа с `fraction == 100` и сохраняет wildcard `*` и дефисы дословно.
   - **Инварианты:** `fraction="100"` выставляется только правильному варианту (`correct=true` или `truefalse_answer`), подписи по умолчанию — «Верно.»/«Неверно.», поэтому инверсия feedback структурно невозможна; лимит — 30 вопросов за вызов; текст экранируется через CDATA с безопасным разрывом `]]>`.
   - **Санитайзер (`quiz_builder.sanitize_html()`):** перед вставкой в XML экранируется «голый» `&` (валидные сущности не дублируются), плейсхолдеры вида `<порт>` и теги вне `ALLOWED_HTML_TAGS` (безопасное подмножество HTML: `b`, `strong`, `i`, `em`, `u`, `code`, `pre`, `br`, `p`, `ul`, `ol`, `li`, `sub`, `sup`) — они превращаются в `&lt;...&gt;`; поля `<name>` не трогаются.
   - **Постобработка:** собранный документ прогоняется через тот же валидатор, что и `validate_quiz_xml`; некритичные замечания возвращаются в `warnings`.

2. **`validate_quiz_xml`**
   - Проверяет структуру, семантику и неэкранированные угловые скобки (см. ниже).
   - **Назначение:** быстрая локальная проверка XML перед обращением к Moodle.
   - **Механизм:** парсинг через стандартный `xml.etree.ElementTree`; проверяются: непустой документ, корректность синтаксиса (иначе `ParseError`), корневой тег `<quiz>`, наличие хотя бы одного элемента `<question type="...">` (служебные `<question type="category">` не считаются) и непустой атрибут `type` у каждого вопроса. Дополнительно проверяется семантика: у `truefalse` — ровно пара `fraction="100"`/`fraction="0"` и отсутствие инвертированного feedback (подпись «неверно» у правильного варианта или «верно» у неправильного), у `shortanswer` (`_check_shortanswer()`, v0.7.0) — наличие `<usecase>` со значением `0|1` и хотя бы одного ответа с `fraction="100"` и непустым `<text>` (иначе `QuizXmlError`), а в текстах — отсутствие CJK-иероглифов рядом с кириллицей/латиницей; пустой feedback, кириллица с латиницей внутри слова и неэкранированные угловые скобки `<...>` вне разрешённых HTML-тегов (в `<text>` вне `<name>`) возвращаются как `warnings`. Структура дочерних узлов (`<name>`, `<questiontext>`) здесь не валидируется — её проверяет `qformat_xml` на стороне Moodle.
3. **`import_quiz_xml`**
   - **Назначение:** отправка проверенного XML в Moodle.
   - **Механизм:** `POST`-запрос к `/webservice/rest/server.php` с параметрами `wsfunction=local_mcp_import_xml`, `moodlewsrestformat=json`, `courseid`, `xmlcontent`, `categoryname`.
4. **`create_quiz`** — создание теста (`mod_quiz`) и привязка импортированных вопросов (см. раздел 2.3). `intro` санитизируется до отправки в Moodle функцией `course_schema.sanitize_html_fragment()` (`nh3.clean()` по whitelist тегов/атрибутов): `<script>`, `on*`-атрибуты и теги вне whitelist вырезаются (#8). `import_quiz_xml` при этом не затрагивается (доверенный канал).
5. **`list_course_materials`** (шаг A чтения материалов) — возвращает структуру курса без тел контента: метаданные + дерево `sections[] -> modules[]` с флагами видимости/доступности, поддержкой чтения (`supported`) и оценкой объёма (`char_count_estimate`); у модулей — `idnumber` и `is_system`, у модулей `url` — поле `url` с внешней ссылкой. Системный банк вопросов (`qbank`) по умолчанию отфильтрован; параметр `include_system=true` возвращает его в дерево. Механизм — WS `local_mcp_get_course_structure`.
6. **`get_course_materials`** (шаг B чтения материалов) — пакетно извлекает очищенный текст/Markdown модулей `page`/`book`/`label`/`resource`/`quiz`/`assign`/`url` по списку `cmids` (WS `local_mcp_get_module_content`) и обрезает результат под бюджет контекста LLM (`max_chars`, по умолчанию 60000; при превышении — маркер `[TRUNCATED: ...]` и список пропущенных `omitted_cmids`).
7. **`build_or_update_course`** (v0.3.0, актуализирован в v0.6.0) — идемпотентное создание и наполнение курса по Markdown-схеме `CourseSchema` за один вызов: `find_or_create_category` -> `ensure_course` -> импорт inline-Moodle XML вопросов quiz-модулей -> `populate_course`. Параметр `allow_shrink` (по умолчанию `false`) разрешает в `mode="replace"` уменьшать число вопросов существующего теста; без него срабатывает гейт `quizshrinkblocked`. Детали цикла, правила схемы и контракты WS — в разделе 2.4.
8. **`find_courses`** — поиск курсов по подстроке `shortname`/`fullname` (опционально в пределах категории) с пагинацией `offset`/`limit` (1..200, по умолчанию 50). Механизм — WS `local_mcp_find_courses`: фильтрация на стороне БД через Moodle DML API (`sql_like` + `sql_compare_text`, без полного скана курсов в PHP и без `LIKE`); условие `c.id <> :siteid`, опционально `c.category = :categoryid`, при отсутствии `moodle/course:viewhiddencourses` — `c.visible = 1`, сортировка `ORDER BY c.fullname ASC, c.id ASC`. Общее число найденных курсов считается через `COUNT(*)` и возвращается в поле `total`; флаг `has_more` = `($offset + count($courses)) < $total`. Python-сторона (`FindCoursesResult`) использует его для резолва `shortname` -> `courseid` перед чтением/наполнением. Важно: `total` (SQL `COUNT(*)`) и `has_more` вычисляются до помодульной PHP-фильтрации скрытых курсов (course-level override `moodle/course:viewhiddencourses`), поэтому при таких overrides `total`/`has_more` могут переоценивать фактически возвращённый список `courses`.
9. **`cleanup_empty_sections`** (v0.4.0) — удаляет пустые секции курса (`dry_run=true` — только отчёт без удаления). Механизм — WS `local_mcp_delete_empty_sections`: `execute()` проверяет `moodle/course:update`, кандидаты ищутся через `get_fast_modinfo()` (видимые секции с номером > 0 без модулей), секция 0 и скрытые секции не удаляются, удаление — `course_delete_section()`.
10. **`upload_course_resource`** (v0.4.0) — загружает файл (≤ 15 МБ) в draft-зону пользователя (WS `local_mcp_upload_draft_file`) и создаёт/обновляет модуль `resource` в указанной секции через `populate_course(mode=append)`. Источник — строго один: `file_path` (локальный путь) **или** `file_content_base64` + `filename` (удалённая передача, декодирование в память без временных файлов). `filename` валидируется на Path Traversal (`..`, `/`, `\`, `\x00`), размер — на лимит 15 МБ; обе проверки — до сетевых вызовов. `display` (0..6) передаётся в модуль.

---

### 2.2. Локальный плагин Moodle (`moodle-code/public/local/mcp/`)
Плагин реализует веб-сервисы в сервисе `mcp`: запись — `local_mcp_import_xml`, `local_mcp_create_quiz`, `local_mcp_find_or_create_category`, `local_mcp_ensure_course`, `local_mcp_populate_course`, `local_mcp_delete_empty_sections`, `local_mcp_upload_draft_file`; чтение — `local_mcp_find_courses`, `local_mcp_get_course_structure` и `local_mcp_get_module_content` (тип `read`).

**Разграничение прав (v0.4.2):**
- Сервисные декларации capabilities в `db/services.php` минимальны: их декларируют только `local_mcp_import_xml` (`moodle/question:add`) и `local_mcp_find_or_create_category` (`moodle/category:manage`). У всех остальных write-сервисов декларация пуста (`'capabilities' => ''`), а контроль доступа выполняется внутри `execute()`/`create_module()`.
- Причина: `external_api::validate_context()` требует **все** перечисленные capabilities на валидируемом контексте (логическое И), поэтому мультисервисная декларация заставляла бы проходить каждую проверку в любой ветке вызова.
- `local_mcp_create_quiz`: `execute()` проверяет `moodle/course:manageactivities` на курсе, `create_module()` — `mod/quiz:addinstance` и `moodle/question:useall` для привязки вопросов.
- `local_mcp_populate_course`: `execute()` проверяет `moodle/course:manageactivities` на весь прогон; `create_module()` дополнительно проверяет `mod/<modtype>:addinstance` для каждого создаваемого модуля (`label`/`page`/`book`/`quiz`/`url`/`resource`): `add_moduleinfo()` эту capability не проверяет, поэтому гейт дублируется по принципу defence in depth; `required_capability_exception` пробрасывается наружу, а не превращается в warning «DB error».
- `local_mcp_ensure_course`: `execute()` сам вызывает `require_capability` под конкретную ветку: `moodle/course:create` при создании, `moodle/course:update` при обновлении, `moodle/course:changecategory` при фактическом переносе курса в другую категорию.
- `local_mcp_delete_empty_sections`: `execute()` требует `moodle/course:update` на контексте курса.
- `local_mcp_upload_draft_file`: `validate_context(context_system::instance())` проверяет токен, `execute()` требует `moodle/user:manageownfiles` в контексте пользователя (`context_user::instance($USER->id)`), т.к. capability объявлена на `CONTEXT_USER` (#32).
- Read-сервисы **намеренно не декларируют** capability на уровне функции: `execute()` допускает либо `moodle/course:view`, либо активную запись на курс (`is_enrolled()`); `find_courses` валидирует системный контекст (`context_system::instance()`) и скрывает курсы без `moodle/course:viewhiddencourses`. Гейт в `db/services.php` отклонил бы записанных на курс пользователей без привилегий, поэтому контроль доступа целиком сосредоточен в `execute()`.

**Ключевые особенности реализации под Moodle 5.1:**
1. **Работа с банком вопросов (`mod_qbank` и `CONTEXT_MODULE`):**
   - В Moodle 5.x банки вопросов курса привязаны к экземплярам модуля `mod_qbank` (`CONTEXT_MODULE`), а не напрямую к `CONTEXT_COURSE`.
   - Плагин получает целевой экземпляр банка вопросов через `core_question\local\bank\question_bank_helper::get_default_open_instance_system_type($course, true)` и работает в контексте соответствующего `cm` (`context_module::instance($cm->id)`).
2. **Проверка прав доступа:**
   - Проверяются права пользователя на курс и целевой контекст модуля банка вопросов (`moodle/question:add`) через `require_capability` и `validate_context`.
3. **Изоляция вывода `qformat_xml`:**
   - Стандартный импортер Moodle (`qformat_xml`) во время парсинга и сохранения вопросов печатает HTML-логи прогресса напрямую в `stdout` (через `echo` / `OUTPUT`), что ломает JSON-ответ REST API.
   - Вызов импорта обернут в буферизацию вывода (`ob_start()` / `ob_get_clean()`) и `set_display_progress(false)` (иначе HTML-уведомления qformat ломают JSON-ответ WS), а перехваченные сообщения собираются в структурированный массив предупреждений/логов ответа.
   - Входной XML разбирается через `DOMDocument::loadXML($xmlcontent, LIBXML_NONET)` (запрет сетевых обращений при обработке внешних сущностей) — как при предварительной проверке в `execute()`, так и в `import_questions()`.
4. **Дедупликация и категории:**
   - При передаче `categoryname` плагин гарантирует существование целевой категории вопросов в контексте банка вопросов курса.
   - Перед сохранением выполняется проверка на дубликаты вопросов в целевой категории; при нулевом количестве импортированных вопросов возвращается корректный статус ошибки/предупреждения, а не ложный `success=true`.
5. **Privacy API (GDPR):**
   - Реализован `classes/privacy/provider.php` (`null_provider`), подтверждающий, что плагин не хранит персональные данные пользователей в собственных таблицах.
6. **Модульная структура наполнения курса (v0.7.0, #9):** логика `local_mcp_populate_course` разнесена на `local_mcp\external\populate\module_processor` (`SUPPORTED_MODS`, `create_module()`, `build_module_info()`, `update_module()`, `reorder_section_modules()`), `populate\book_helper` (`add_book_chapters()`, `sync_book_chapters()`) и `populate\quiz_helper` (`create_quiz_module()`, `update_quiz_module()`); в `populate_course` остались тонкие обёртки. Публичный WS-контракт (`execute_parameters()`/`execute()`/`execute_returns()`) и warning-коды (`populatedb`, `populateidnumbertoolong`, `populateidnumberdup`, `quizshrinkblocked`) не изменены. PHPUnit-тесты разделены на 6 файлов (`populate_course_test.php`, `quiz_test.php`, `content_test.php`, `course_query_test.php`, `category_test.php`, `setup_test.php`) с сохранением состава тестов.

**Чтение структуры и материалов курса (`local_mcp_get_course_structure`, `local_mcp_get_module_content`):**
- Двухэтапное чтение: WS `get_course_structure` отдаёт метаданные + дерево `course -> sections[] -> modules[]` без тел контента; WS `get_module_content` пакетно извлекает очищенный текст выбранных модулей по списку `cmids`.
- Каноническая схема курса **симметрична**: структура чтения зеркалит будущую операцию создания курсов (`add_course`, `add_section`, `add_mod`). Поля: у секции — `sectionid/section/name/summary/visible/available`; у модуля — `cmid/modname/name/idnumber/visible/uservisible/is_system/url/supported/char_count_estimate`. Системный модуль `qbank` (`is_system=true`) по умолчанию отфильтрован и возвращается только при `include_system=true`.
- Поддерживаемые модули: `page`, `book`, `label`, `resource`, `quiz`, `assign`, `url` (+ `course_sections.summary`). Форматы файлов `resource`: `.txt/.md/.html/.docx/.pdf`, лимит файла 15 МБ. Для `url` читается только `externalurl` (без `intro`); для `quiz` — вопросы с вариантами и отметкой правильного (требует `mod/quiz:viewreports` либо `moodle/question:viewall`/`:useall`). Для `assign` — Markdown-сводка: макс. балл, срок сдачи, начало приёма, включённые типы сдачи (`assign_plugin_config`) и очищенный `intro` (`read_assign()`).
- Внешний URL `mod_url` нормализуется единым хелпером `content_helper::normalize_external_url()`: пустая строка и плейсхолдеры `http://`/`https://` (которые `url_add_instance()`/`url_update_instance()` пишут для пустой ссылки) трактуются как отсутствие URL — одинаково в `get_course_structure` и `get_module_content` (#42).
- Секции, недоступные текущему пользователю (`section_info::uservisible` = false: скрытые, ограниченные по доступности, осиротевшие), отдаются без утечки данных: `name` и `summary` пустые, список `modules` пуст; сама запись секции сохраняется, чтобы клиент видел её номер и флаг `visible`. Преподаватели и менеджеры (`moodle/course:viewhiddensections`, `moodle/course:ignoreavailabilityrestrictions`) видят содержимое как обычно.
- `get_module_content` применяет те же правила видимости, включая доступность секции (`cm_info::uservisible` не учитывает видимость секции): недоступный модуль возвращается с пустым `content`, пустым `name` (если недоступна вся секция) и warning-кодом `cmhidden`; коды PDF-предупреждений — `pdftotextmissing`, `pdftotextfailed`, `pdfempty`, прочие коды — `cmnotfound`, `urlmissing`, `accessdenied`, `unsupportedmod`.
- Только DML API (`get_fast_modinfo()`): никаких сырых SQL с `LIKE`/конкатенацией; сортировка секций и модулей выполняется в PHP по числовым ID, что совместимо и с PostgreSQL (dev), и с MySQL 8.4 (prod).
- Извлечение текста — `classes/content_helper.php`: файлы читаются через `stored_file::copy_content_to_temp()` во временный файл (без прямых обращений к хранилищу), для HTML-контента (`page`, `label`, главы книги, секции) — `content_helper::html_to_clean_text()` поверх ядрового `html_to_text()`; `.docx` разбирается через `ZipArchive` + `DOMDocument` без внешних зависимостей, `.pdf` — внешним бинарным `pdftotext` (пакет `poppler-utils`, лимит 15 МБ).

## 3. Схема данных веб-сервиса `local_mcp_import_xml`

| Параметр / Поле | Направление | Тип | Описание |
|---|---|---|---|
| `courseid` | Request | `PARAM_INT` | ID целевого курса в Moodle |
| `xmlcontent` | Request | `PARAM_RAW` | Валидный документ Moodle XML |
| `categoryname` | Request | `PARAM_TEXT` | Название категории в банке вопросов (опционально) |
| `success` | Response | `PARAM_BOOL` | Флаг успешного импорта (без фатальных ошибок) |
| `imported` | Response | `PARAM_INT` | Количество успешно добавленных вопросов |
| `skipped` | Response | `PARAM_INT` | Количество пропущенных дубликатов |
| `categoryid` | Response | `PARAM_INT` | ID целевой категории вопросов |
| `questionids` | Response | `PARAM_INT[]` | ID импортированных (или найденных) вопросов |
| `warnings` | Response | `external_warnings` | Список предупреждений |

### Веб-сервисы чтения: `local_mcp_find_courses` / `local_mcp_get_course_structure` / `local_mcp_get_module_content`

Все три сервиса — тип `read`; capability на уровне функции не декларируется, доступ проверяется в `execute()` (`moodle/course:view` либо активная запись на курс; `find_courses` валидирует системный контекст и прячет скрытые курсы без `moodle/course:viewhiddencourses`). Ответ в виде JSON-структур (`TypedDict` на стороне Python: `FindCoursesResult`, `CourseStructureResult`, `ModuleContentResult`).

| Сервис | Запрос | Ответ (ключевые поля) |
|---|---|---|
| `local_mcp_find_courses` | `query: string`, `categoryid: int` (0 = все), `offset: int` (>= 0), `limit: int` (1..200, по умолчанию 50) | `success`, `courses[]`: `{id, shortname (raw), fullname (formatted), categoryid, categoryname, visible}`, `total`, `has_more` + `warnings[]`; `SITEID` исключён |
| `local_mcp_get_course_structure` | `courseid: int`, `include_system: bool` (default `false`) | `fullname/shortname/idnumber` + `sections[]`: `{sectionid, section, name, summary, visible, available, modules[]}`; модуль: `{cmid, modname, name, idnumber, visible, uservisible, is_system, url, supported, char_count_estimate}` + `warnings[]` |
| `local_mcp_get_module_content` | `courseid: int`, `cmids[]: int[]` | `modules[]`: `{cmid, modname, name, content (text/markdown), format, truncated, warnings[]}` + общие `warnings[]`; сервер отдаёт полный очищенный текст выбранных модулей (`truncated=false` на PHP-стороне) — финальная обрезка батча по `max_chars` выполняется MCP-сервером |

**Кросс-БД правила чтения (PostgreSQL dev -> MySQL 8.4 prod):**
- Никаких сырых SQL-запросов; только Moodle DML API (`get_fast_modinfo()`, `$DB->get_records()`).
- Выбор записей по числовым ID и сборка/сортировка дерева секций и модулей в PHP — обходятся диалектные различия `LIKE`, конкатенации строк и сравнения TEXT-полей.
- Перед выкладкой в прод PHPUnit-сьют `local_mcp_testsuite` прогоняется на обеих СУБД: PostgreSQL 17 (dev) и MySQL 8.4 (staging) — MySQL проверяет регистронезависимую коллацию (`utf8mb4_unicode_ci`), `PAD SPACE`, `ONLY_FULL_GROUP_BY` и зарезервированные слова.

---

### 2.3. Автосоздание элемента «Тест» (`local_mcp_create_quiz`)
- **MCP-инструмент `create_quiz`:** принимает `courseid`, `name`, `intro`, `section`, `questionids` (из ответа `import_quiz_xml`) и `maxgrade`.
- **Веб-сервис Moodle (`classes/external/create_quiz.php`):**
  1. Проверяет права `moodle/course:manageactivities` и `mod/quiz:addinstance` на целевом курсе.
  2. Создаёт экземпляр модуля `quiz` через `add_moduleinfo()`.
  3. Привязывает вопросы через `quiz_add_quiz_question()` и пересчитывает сумму баллов актуальным API Moodle 5.1 (`\mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades()`).
  4. Возвращает `quizid`, `cmid`, `addedcount` и прямую ссылку `url` (`/mod/quiz/view.php?id=<cmid>`).
- **Гейт усечения теста (#43):** `create_quiz::update_quiz()` (используется `populate_course` в режиме `replace`) отказывает с `\moodle_exception` `errorcode='quizshrinkblocked'`, если новый список вопросов короче текущего и не передан `allow_shrink=true`; текст ошибки содержит старое/новое число вопросов и подсказку `allow_shrink`. `populate_course::process_module()` перевыбрасывает `quizshrinkblocked` наружу, не маскируя его под `populatedb`.

### 2.4. Идемпотентное создание курса по CourseSchema (v0.3.0)

**MCP-инструмент `build_or_update_course`** (`src/moodle_mcp/server.py`: `build_or_update_course` -> `_build_or_update_course_impl` в `course_tools.py`) выполняет полный цикл за один вызов:

1. Валидация схемы: `CourseSchema.model_validate(schema)` (Pydantic v2, `discriminated union` модулей по полю `type`); `ValidationError` превращается в `ToolFailure` с перечнем `loc: msg`.
2. Предполётная проверка inline-XML: для каждого quiz-модуля с `xmlcontent` вызывается локальный `_validate_quiz_xml()` (разбор `xml.etree.ElementTree`, корневой тег `<quiz>`, наличие хотя бы одного `<question type="...">`) **до** сетевых вызовов; невалидный XML -> `ToolFailure` без обращения к Moodle. Quiz без `question_ids` и без `xmlcontent` ошибкой не считается — возвращается warning `quizwithoutquestions`.
3. `find_or_create_category(category_name)` -> `categoryid` (`created=false`, если категория уже есть).
4. `ensure_course(shortname, fullname, categoryid, summary_html, visible=visible_on_create)` -> `courseid`, `created`. Курс ищется по `shortname`; `visible` применяется только при создании, при обновлении флаг видимости не перетирается.
5. Для каждого quiz-модуля с inline `xmlcontent`: `import_quiz_xml(courseid, xmlcontent, categoryname=f"{fullname[:80]}/Quiz {n}")`; полученные `questionids` подставляются в позиционно соответствующий payload-модуль (`section_to_payload()` сохраняет порядок модулей, поэтому подстановка не зависит от количества quiz-модулей).
6. Для каждого модуля `resource` с `file_path`: `upload_draft_file(filename, content)` -> `draftitemid`, который подставляется в соответствующий payload-модуль (`display` 0..6). Файл > 15 МБ отклоняется до сетевых вызовов.
7. `populate_course(courseid, sections[], mode, allow_shrink)` -> `sectionsprocessed`, `modulescreated`, `modulesupdated`, `modulesdeleted`, `modules[]` (по каждому модулю: `modname`, `name`, `action` = `created`/`updated`, `cmid`). Поддерживаются модули `label`/`page`/`book`/`resource`/`url`/`quiz`/`assign`; видимость секции и каждого модуля задаётся независимо (`visible` 0/1, дефолт 1). `allow_shrink` (bool, по умолчанию `false`) передаётся в WS как `1`/`0` (сериализация `PARAM_BOOL` через `normalize_ws_bool()`) и разрешает сокращение числа вопросов quiz при `replace`; без него плагин бросает `quizshrinkblocked`.
8. При `schema.remove_empty_sections=true`: `delete_empty_sections(courseid, dry_run=false)` -> `sectionsdeleted` — пустые секции курса удаляются после наполнения (секция 0 не трогается).

**Идемпотентность:** повторный вызов с теми же `shortname`/`category_name` не создаёт дублей — категория и курс находятся существующими, а модули целевых секций при `mode="replace"` обновляются на месте с сохранением `cmid` (удаляются только модули, отсутствующие в схеме), при `mode="append"` — только добавляются. `sectionsprocessed` считает количество **секций из запроса**, реально обработанных на стороне Moodle, а не общее число секций курса (исправлено в v0.3.0).

**Схема `CourseSchema` (Markdown -> HTML):**
- Модели: `CourseSchema` (`shortname`, `fullname`, `summary`, `sections[]`, `remove_empty_sections`), `CourseSectionSchema` (`sectionnum`, `name`, `summary`, `visible` 0/1, `modules[]`), модули `LabelModule` / `PageModule` / `BookModule` / `ResourceModule` (`file_path`, `display` 0..6) / `UrlModule` (`externalurl` http/https, `display` 0..6) / `QuizModule` / `AssignModule` (`duedate`, `allowsubmissionsfromdate`, `grade` > 0, `submissiontypes` `onlinetext`/`file`/`onlinetext,file`) (`course_schema.py`). Каждая секция и каждый модуль несут собственный `visible` (0/1, дефолт 1) — видимость модуля не наследуется от секции.
- Все человекочитаемые тексты (`summary`, `intro`, `content`, главы) задаются в Markdown и конвертируются в HTML функцией `markdown_to_html()`: `markdown` с расширениями `extra`/`sane_lists`, затем `nh3.clean()` по whitelist тегов (`p`, `br`, `strong`, `em`, `b`, `i`, `ul/ol/li`, `h1`–`h6`, `a`, `code`, `pre`, `blockquote`, `table`, `thead`, `tbody`, `tr`, `th`, `td`, `hr`) и атрибутов (`a[href,title]`). Moodle получает уже очищенный HTML и хранит его как `PARAM_RAW`.
- `section_to_payload()` — единственная точка сериализации схемы в payload WS `local_mcp_populate_course`; название `label` выводится из текста без тегов (`_label_name()`).
- **`idnumber` модуля (v0.7.0):** все 7 моделей модулей принимают опциональный `idnumber` (строка, ≤ 100 символов); он уходит в payload `populate_course`. Плагин применяет `apply_idnumber()` при создании и обновлении (пустое значение не затирает, превышение лимита → warning `populateidnumbertoolong`), матчит модули двухступенчато — по `course_modules.idnumber`, затем по ключу `modname|name`, — переносит совпавший модуль в нужную секцию через `\core_courseformat\local\cmactions::move_end_section()` (fallback `moveto_module()` для Moodle 5.1) с сохранением `cmid` и возвращает `populateidnumberdup` при дубликатах `idnumber` в курсе.
- `QuizModule` принимает **ровно один** источник вопросов: `question_ids` (id из банка курса) или `xmlcontent` (inline Moodle XML); одновременная передача обоих -> `ValueError` на этапе валидации. `maxgrade` (`float > 0`, по умолчанию 10.0) уходит в payload как `maxgrade` и применяется плагином при создании `mod_quiz` (в v0.3.0 исправлена сериализация: ранее значение терялось в `moodle_client.payload()`).
- `sectionnum = -1` — секция резолвится по точному совпадению `name` и создаётся в конце курса, если не найдена.
- **Обработка ошибок WS (`moodle_client.py`):** при `moodle_exception` ответ содержит `exception` (имя PHP-класса), `errorcode` и `message` (человекочитаемый текст lang-строки); клиент предпочитает `message`, `exception` используется только как fallback (#44). Булевы параметры в payload конвертируются в `1`/`0` (`normalize_ws_bool()`), т.к. Moodle `external_api::validate_parameters()` для `PARAM_BOOL` не принимает `'true'`/`'false'`.

**Веб-сервисы записи (v0.3.0–v0.6.0):**

| Сервис | Capabilities (`db/services.php`) | Запрос | Ответ |
|---|---|---|---|
| `local_mcp_find_or_create_category` | `moodle/category:manage` | `name`, `parentname` (опц.; родитель ищется сравнением имён в PHP — кросс-БД, верхний уровень при пустом значении) | `success`, `categoryid`, `created`, `warnings[]` |
| `local_mcp_ensure_course` | сервисная декларация пуста (`'capabilities' => ''`): `moodle/course:create` при создании, `moodle/course:update` при обновлении, `moodle/course:changecategory` при переносе — проверяются в `execute()` | `shortname`, `fullname`, `categoryid`, `summary` (HTML), `visible` (только при создании) | `success`, `courseid`, `created`, `visible` (фактический флаг), `warnings[]` |
| `local_mcp_populate_course` | сервисная декларация пуста (`'capabilities' => ''`): `execute()` проверяет `moodle/course:manageactivities`, `create_module()` — `mod/<modtype>:addinstance` по каждому модулю, `moodle/question:useall` для вопросов quiz | `courseid`, `mode` (`replace` / `append`), `sections[]` -> `modules[]`: `modname` (`label`/`page`/`book`/`resource`/`url`/`quiz`/`assign`), `name`, `intro`, `content`, `visible`, `chapters[]` (book), `draftitemid` + `display` 0..6 (resource), `externalurl` + `display` 0..6 (url), `questionids[]` + `maxgrade` (quiz), `duedate` + `allowsubmissionsfromdate` + `grade` + `submissiontypes` (assign), `allow_shrink` (bool, default `false`, верхний уровень) | `success`, `courseid`, `sectionsprocessed`, `modulescreated`, `modulesupdated`, `modulesdeleted`, `modules[]`, `warnings[]` |
| `local_mcp_delete_empty_sections` | сервисная декларация пуста (`'capabilities' => ''`): `moodle/course:update` проверяется в `execute()` | `courseid`, `dryrun` | `success`, `courseid`, `deletedcount`, `sections[]` (`{section, name}`), `warnings[]` |
| `local_mcp_upload_draft_file` | сервисная декларация пуста (`'capabilities' => ''`): `validate_context(context_system)` проверяет токен, `execute()` требует `moodle/user:manageownfiles` в `context_user::instance($USER->id)` (#32) | `filename`, `contentbase64` (файл ≤ 15 МБ), `draftitemid` (0 — новая зона) | `success`, `draftitemid`, `filename`, `filesize`, `warnings[]` |
