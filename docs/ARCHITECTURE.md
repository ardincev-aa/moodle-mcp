# Архитектура Moodle MCP Quiz Generator

Документ описывает внутреннее устройство системы, поток данных между компонентами и архитектурные решения, принятые для совместимости с **Moodle 5.1+**.

## 1. Общая схема взаимодействия

```text
+-------------------+       MCP (stdio)       +-----------------------+

|   AI Client       | <---------------------> |   Python MCP Server   |
| (Cline / Harness) |                         |    (mcp >= 2.3)       |
+-------------------+                         +-----------+-----------+
                                                          |
                          +-------------------------------+-------------------------------+

                          | OpenAI Chat Completions API                                   | Moodle REST API
                          v                                                               v
            +---------------------------+                                   +---------------------------+

            |        LM Studio          |                                   |       Moodle 5.1.10       |
            |  (qwen4-35b-a3b@iq2_s)    |                                   |   local_mcp plugin        |
            +---------------------------+                                   +-------------+-------------+
                                                                                          |
                                                                            +-------------v-------------+

                                                                            |  mod_qbank / qformat_xml  |
                                                                            |     (PostgreSQL 17)       |
                                                                            +---------------------------+
```

## 2. Компоненты системы

### 2.1. Python MCP-сервер (`mcp-server/`)
Реализован на базе официального SDK `mcp` (`MCPServer`) с использованием асинхронного HTTP-клиента `httpx` и конфигурации через `pydantic-settings`.

**Экспортируемые MCP-инструменты:**
1. **`generate_quiz_xml`**
   - **Назначение:** формирует системный промпт со строгими правилами разметки Moodle XML (экранирование CDATA, структура `<question type="...">`, корректные веса ответов `fraction`) и отправляет запрос в OpenAI-совместимый endpoint LM Studio (`LMSTUDIO_URL`, модель — `LMSTUDIO_MODEL`).
   - **Постобработка:** очищает ответ модели от markdown-оберток (`` ```xml ``) и возвращает чистый XML.
2. **`validate_quiz_xml`**
   - **Назначение:** быстрая локальная проверка XML перед обращением к Moodle.
   - **Механизм:** парсинг через стандартный `xml.etree.ElementTree`; проверяются: непустой документ, корректность синтаксиса (иначе `ParseError`), корневой тег `<quiz>`, наличие хотя бы одного элемента `<question type="...">` (служебные `<question type="category">` не считаются) и непустой атрибут `type` у каждого вопроса. Структура дочерних узлов (`<name>`, `<questiontext>`) здесь не валидируется — её проверяет `qformat_xml` на стороне Moodle.
3. **`import_quiz_xml`**
   - **Назначение:** отправка проверенного XML в Moodle.
   - **Механизм:** `POST`-запрос к `/webservice/rest/server.php` с параметрами `wsfunction=local_mcp_import_xml`, `moodlewsrestformat=json`, `courseid`, `xmlcontent`, `categoryname`.
4. **`create_quiz`** — создание теста (`mod_quiz`) и привязка импортированных вопросов (см. раздел 2.3).
5. **`list_course_materials`** (шаг A чтения материалов) — возвращает структуру курса без тел контента: метаданные + дерево `sections[] -> modules[]` с флагами видимости/доступности, поддержкой чтения (`supported`) и оценкой объёма (`char_count_estimate`). Механизм — WS `local_mcp_get_course_structure`.
6. **`get_course_materials`** (шаг B чтения материалов) — пакетно извлекает очищенный текст/Markdown модулей по списку `cmids` (WS `local_mcp_get_module_content`) и обрезает результат под бюджет контекста LLM (`max_chars`, по умолчанию 60000; при превышении — маркер `[TRUNCATED: ...]` и список пропущенных `omitted_cmids`).

---

### 2.2. Локальный плагин Moodle (`moodle-code/public/local/mcp/`)
Плагин реализует веб-сервисы в сервисе `mcp`: запись — `local_mcp_import_xml`, `local_mcp_create_quiz`; чтение — `local_mcp_get_course_structure` и `local_mcp_get_module_content` (тип `read`, capabilities => `moodle/course:view`).

**Ключевые особенности реализации под Moodle 5.1:**
1. **Работа с банком вопросов (`mod_qbank` и `CONTEXT_MODULE`):**
   - В Moodle 5.x банки вопросов курса привязаны к экземплярам модуля `mod_qbank` (`CONTEXT_MODULE`), а не напрямую к `CONTEXT_COURSE`.
   - Плагин получает целевой экземпляр банка вопросов через `core_question\local\bank\question_bank_helper::get_default_open_instance_system_type($course, true)` и работает в контексте соответствующего `cm` (`context_module::instance($cm->id)`).
2. **Проверка прав доступа:**
   - Проверяются права пользователя на курс и целевой контекст модуля банка вопросов (`moodle/question:add`) через `require_capability` и `validate_context`.
3. **Изоляция вывода `qformat_xml`:**
   - Стандартный импортер Moodle (`qformat_xml`) во время парсинга и сохранения вопросов печатает HTML-логи прогресса напрямую в `stdout` (через `echo` / `OUTPUT`), что ломает JSON-ответ REST API.
   - Вызов импорта обернут в буферизацию вывода (`ob_start()` / `ob_get_clean()`), а перехваченные сообщения собираются в структурированный массив предупреждений/логов ответа.
4. **Дедупликация и категории:**
   - При передаче `categoryname` плагин гарантирует существование целевой категории вопросов в контексте банка вопросов курса.
   - Перед сохранением выполняется проверка на дубликаты вопросов в целевой категории; при нулевом количестве импортированных вопросов возвращается корректный статус ошибки/предупреждения, а не ложный `success=true`.
5. **Privacy API (GDPR):**
   - Реализован `classes/privacy/provider.php` (`null_provider`), подтверждающий, что плагин не хранит персональные данные пользователей в собственных таблицах.

**Чтение структуры и материалов курса (`local_mcp_get_course_structure`, `local_mcp_get_module_content`):**
- Двухэтапное чтение: WS `get_course_structure` отдаёт метаданные + дерево `course -> sections[] -> modules[]` без тел контента; WS `get_module_content` пакетно извлекает очищенный текст выбранных модулей по списку `cmids`.
- Каноническая схема курса **симметрична**: структура чтения зеркалит будущую операцию создания курсов (`add_course`, `add_section`, `add_mod`). Поля: у секции — `sectionid/section/name/summary/visible/available`; у модуля — `cmid/modname/name/visible/uservisible/supported/char_count_estimate`.
- Поддерживаемые модули (MVP): `page`, `book`, `label`, `resource` (+ `course_sections.summary`). Форматы файлов `resource`: `.txt/.md/.html/.docx/.pdf`, лимит файла 15 МБ.
- Секции, недоступные текущему пользователю (`section_info::uservisible` = false: скрытые, ограниченные по доступности, осиротевшие), отдаются без утечки данных: `name` и `summary` пустые, список `modules` пуст; сама запись секции сохраняется, чтобы клиент видел её номер и флаг `visible`. Преподаватели и менеджеры (`moodle/course:viewhiddensections`, `moodle/course:ignoreavailabilityrestrictions`) видят содержимое как обычно.
- `get_module_content` применяет те же правила видимости, включая доступность секции (`cm_info::uservisible` не учитывает видимость секции): недоступный модуль возвращается с пустым `content`, пустым `name` (если недоступна вся секция) и warning-кодом `cmhidden`; коды PDF-предупреждений — `pdftotextmissing`, `pdftotextfailed`, `pdfempty`.
- Только DML API (`get_fast_modinfo()`): никаких сырых SQL с `LIKE`/конкатенацией; сортировка секций и модулей выполняется в PHP по числовым ID, что совместимо и с PostgreSQL (dev), и с MySQL/MariaDB (prod).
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

### Веб-сервисы чтения: `local_mcp_get_course_structure` / `local_mcp_get_module_content`

Оба сервиса — тип `read`, capability `moodle/course:view`, ответ в виде JSON-структур (`TypedDict` на стороне Python: `CourseStructureResult`, `ModuleContentResult`).

| Сервис | Запрос | Ответ (ключевые поля) |
|---|---|---|
| `local_mcp_get_course_structure` | `courseid: int` | `fullname/shortname/idnumber` + `sections[]`: `{sectionid, section, name, summary, visible, available, modules[]}`; модуль: `{cmid, modname, name, visible, uservisible, supported, char_count_estimate}` + `warnings[]` |
| `local_mcp_get_module_content` | `courseid: int`, `cmids[]: int[]` | `modules[]`: `{cmid, modname, name, content (text/markdown), format, truncated}` + `warnings[]`; сервер отдаёт полный очищенный текст выбранных модулей (`truncated=false` на PHP-стороне) — финальная обрезка батча по `max_chars` выполняется MCP-сервером |

**Кросс-БД правила чтения (PostgreSQL dev -> MySQL/MariaDB prod):**
- Никаких сырых SQL-запросов; только Moodle DML API (`get_fast_modinfo()`, `$DB->get_records()`).
- Выбор записей по числовым ID и сборка/сортировка дерева секций и модулей в PHP — обходятся диалектные различия `LIKE`, конкатенации строк и сравнения TEXT-полей.

---

### 2.3. Автосоздание элемента «Тест» (`local_mcp_create_quiz`)
- **MCP-инструмент `create_quiz`:** принимает `courseid`, `name`, `intro`, `section`, `questionids` (из ответа `import_quiz_xml`) и `maxgrade`.
- **Веб-сервис Moodle (`classes/external/create_quiz.php`):**
  1. Проверяет права `moodle/course:manageactivities` и `mod/quiz:addinstance` на целевом курсе.
  2. Создаёт экземпляр модуля `quiz` через `add_moduleinfo()`.
  3. Привязывает вопросы через `quiz_add_quiz_question()` и пересчитывает сумму баллов актуальным API Moodle 5.1 (`\mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades()`).
  4. Возвращает `quizid`, `cmid`, `addedcount` и прямую ссылку `url` (`/mod/quiz/view.php?id=<cmid>`).
