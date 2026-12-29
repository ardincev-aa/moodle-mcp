# Справочник API Moodle MCP

Документ описывает два уровня контрактов:
1. **MCP-инструменты** (`mcp-server/src/moodle_mcp/server.py`, `course_tools.py`) — их вызывает AI-клиент (MCP-клиент).
2. **Веб-сервисы Moodle** (`local_mcp_*` в сервисе `mcp`, PHP-плагин `local_mcp`) — вызываются по REST (`/webservice/rest/server.php`), в том числе напрямую.

Общие соглашения:
- Ошибка MCP-инструмента — `ToolFailure`: `{"success": false, "error": "<сообщение>", "errorcode": "<опционально>"}`.
- `courseid` / `course_id` у инструментов чтения, очистки и загрузки принимает числовой id или `shortname` (резолв через `local_mcp_find_courses`: точное регистронезависимое совпадение; не найдено/неоднозначно → ошибка).
- Булевы параметры payload WS клиент сериализует как `1`/`0` (`normalize_ws_bool()`), т.к. `PARAM_BOOL` не принимает `true`/`false`.
- `warningcode` в ответах WS — `PARAM_ALPHANUM` (без `_`).
- Версия MCP SDK зафиксирована: `mcp[cli]>=2.3,<2.5` (`pyproject.toml`); на `mcp 2.4.0` меняется `title` в схеме инструмента.
- Архитектурный контекст и правила доступа — `docs/ARCHITECTURE.md`. Подключение клиентов — `docs/MCP_CLIENTS.md`.

## 1. MCP-инструменты (11)

### 1.1. `generate_quiz_xml(questions)`

Детерминированная сборка Moodle XML из структурированных вопросов; внешняя LLM не вызывается. `fraction` и подписи выставляются по признаку `correct`/`truefalse_answer` (инверсия feedback структурно невозможна). Лимит — 30 вопросов за вызов.

**`QuizQuestionSpec`** (`extra="forbid"`):
| Поле | Тип / дефолт | Назначение |
|---|---|---|
| `type` | `"multichoice" \| "truefalse" \| "shortanswer"`, default `multichoice` | Тип вопроса |
| `usecase` | `bool`, default `false` | Для `shortanswer`: `false` — регистронезависимый ответ, `true` — регистрозависимый |
| `name` | `str`, default `""` | Заголовок; пусто — первые 80 символов текста без тегов |
| `questiontext` | `str` (≥ 1) | Текст вопроса/утверждения |
| `answers` | `list[QuizAnswerSpec \| ShortAnswerSpec \| str]` | `multichoice`: ≥ 2 варианта, ровно один `correct=true`; `shortanswer`: ≥ 1 ответ с `fraction=100`; для `truefalse` не используется |
| `truefalse_answer` | `bool \| None` | Для `truefalse`: `true` — утверждение верно |
| `correct_feedback` / `incorrect_feedback` | `str`, default `""` | Для `truefalse` (пусто — «Верно.»/«Неверно.») |

**`QuizAnswerSpec`** (`multichoice`): `text` (≥ 1), `correct` (`bool`, default `false`), `feedback` (`str`, default `""`).
**`ShortAnswerSpec`** (`shortanswer`): `text` (≥ 1), `fraction` (`int|float`, default `100`), `feedback` (`str`, default `""`).

Санитайзер (`sanitize_html()`): экранирует «голый» `&` (валидные сущности сохраняются), теги вне `ALLOWED_HTML_TAGS` (`b`, `strong`, `i`, `em`, `u`, `code`, `pre`, `br`, `p`, `ul`, `ol`, `li`, `sub`, `sup`) и любые теги с атрибутами; поля `<name>` не трогаются.

**Ответ:** `{"success": true, "xmlcontent": str, "question_count": int, "types": {type: count}, "warnings"?: [str]}` либо `ToolFailure`.

### 1.2. `validate_quiz_xml(xmlcontent)`

Локальная проверка Moodle XML до сетевого импорта. **Структурный контракт** (общий с WS `local_mcp_import_xml` и импортёром ядра `qformat_xml::readquestions()` → `$xml['quiz']['#']['question']`, разбор через `\core\xml_parser::parse()` с `XML_OPTION_CASE_FOLDING = 0`):

- Документ — well-formed XML; корневой элемент с **локальным именем** ровно `quiz` (регистр значим; `Quiz` / `<html>` — отказ).
- У корня и у прямых дочерних `question` **нет** `namespaceURI` и **нет** префикса в имени тега (`{uri}quiz`, `xmlns` по умолчанию, `prefix:quiz` — отказ).
- Элементы `<question>` (включая `type="category"`) — **только прямые дети** `<quiz>`; вложенный `<question>` — отказ.
- Минимум один прямой ребёнок `<question>` с `type`, отличным от `category` (только категории — отказ).

Отказ по структуре или синтаксису: `QuizXmlError` → MCP `{"valid": false, "error": str}`; при импорте тот же вердикт accept/reject даёт `errorcode='quizvalidationfailed'` (до вызова WS).

**Семантика** (после прохождения структуры): `truefalse` (пара `fraction=100/0`, отсутствие инверсии feedback, тексты ответов строго `true`/`false` — иначе warning), `shortanswer` (`<usecase>` 0|1, ответ с `fraction="100"`), CJK рядом с кириллицей/латиницей; warnings: пустой feedback (в т.ч. у каждого варианта ответа `shortanswer`), смешение алфавитов в слове, неэкранированные `<...>` вне whitelist.

**Общие фикстуры структуры** (accept/reject PHP и Python на шагах 3 и 5): `moodle-code/public/local/mcp/tests/fixtures/quiz_xml/` (каталог исключён из `local_mcp_testsuite`).

**Ответ:** `{"valid": true, "question_count": int, "types": {...}, "warnings"?: [str]}` либо `{"valid": false, "error": str}`.

### 1.3. `import_quiz_xml(courseid, xmlcontent, categoryname="")`

Импорт вопросов в банк вопросов курса через WS `local_mcp_import_xml`. `courseid` — только числовой id. Перед отправкой XML валидируется локально (`errorcode='quizvalidationfailed'`).

**Ответ:** `{"success": true, "imported"?: int, "skipped"?: int, "categoryid"?: int, "questionids"?: [int], "warnings"?: [...]}` либо `ToolFailure`.

### 1.4. `create_quiz(courseid, name, intro="", section=1, questionids=None, maxgrade=10.0)`

Создание `mod_quiz` и привязка вопросов банка. `intro` санитизируется `sanitize_html_fragment()` (`nh3.clean()` по whitelist) до отправки. `section` — номер секции курса.

**Ответ:** `{"success": true, "quizid": int, "cmid": int, "url": str, "addedcount": int, "warnings"?: [...]}` либо `ToolFailure`.

### 1.5. `list_course_materials(courseid, include_system=false)`

Структура курса без контента (WS `local_mcp_get_course_structure`). `include_system=true` возвращает системные модули (`qbank`), по умолчанию они скрыты.

**Ответ:** `{"success": true, "courseid": int, "fullname": str, "shortname": str, "idnumber": str, "sections": [{sectionid, section, name, summary, visible (int 0|1), available, modules: [{cmid, modname, name, visible, url, uservisible, supported, char_count_estimate, idnumber, is_system}]}], "warnings"?: [...]}` либо `ToolFailure`.

### 1.6. `get_course_materials(courseid, cmids, max_chars=60000, raw_html=False)`

Пакетное чтение очищенного текста/Markdown модулей (WS `local_mcp_get_module_content`). Поддерживаются `page`, `book`, `label`, `resource`, `quiz`, `assign`, `url`. При превышении `max_chars` текст обрезается маркером `[TRUNCATED: ...]`, пропущенные `cmid` — в `omitted_cmids`. Первый (или единственный) модуль тоже обрезается по остатку `max_chars`: его `content` в `modules[]` возвращается усечённым (`truncated=true`), в `omitted_cmids` попадают только полностью пропущенные модули.

`raw_html=True` (WS `raw_html`, default `false`) возвращает HTML-разметку HTML-тела модулей: `page.content`, `label.intro`, главы `book` — с `format="html"` (`<h2>`/`<h3>` для глав); `resource`/`url`/`quiz`/`assign` не меняются. Разметка проходит `content_helper::html_to_safe_fragment()` (вырезаны `<style>`/`<script>`/комментарии/base64 `data:`-URI). `@@PLUGINFILE@@` сохраняется. При `format="html"` частичная обрезка по `max_chars` **отключается** — не влезающие модули целиком уходят в `omitted_cmids`.

**Ответ:** `{"success": true, "courseid": int, "materials": str, "total_chars": int, "returned_chars": int, "truncated": bool, "omitted_cmids": [int], "modules": [{cmid, modname, name, content, format, truncated, warnings?}], "warnings"?: [...]}` либо `ToolFailure`.

### 1.7. `find_courses(query="", category_id=0, offset=0, limit=50)`

Поиск курсов по подстроке `shortname`/`fullname` (без учёта регистра) на стороне БД; `category_id=0` — все категории; `limit` 1..200; `SITEID` исключён; скрытые курсы — только при `moodle/course:viewhiddencourses`.

**Ответ:** `{"success": true, "courses": [{id, shortname, fullname, categoryid, categoryname, visible}], "total": int, "has_more": bool, "warnings"?: [...]}` либо `ToolFailure`.

### 1.8. `cleanup_empty_sections(course_id, dry_run=false)`

Удаляет видимые пустые секции (без модулей и без текстового summary), кроме секции 0 (`local_mcp_delete_empty_sections`). `dry_run=true` — только отчёт.

**Ответ:** `{"success": true, "courseid": int, "deletedcount": int, "sections": [{section, name}], "warnings"?: [...]}` либо `ToolFailure`.

### 1.9. `upload_course_resource(course_id, section, name, file_path="", intro="", display=0, filename="", file_content_base64="")`

Два WS: `local_mcp_upload_draft_file` (файл → draft-зона) и `local_mcp_populate_course(mode=append)` (`resource`). Источник — строго один: `file_path` **или** `filename` + `file_content_base64` (≤ 15 МБ, base64 декодируется в память). `section=-1` — новая секция в конце. `display`: 0=auto, 1=embed, 2=frame, 3=new, 4=download, 5=open, 6=popup. `intro` — Markdown → HTML.

**Ответ:** `PopulateCourseResult` (поля — ответ WS `local_mcp_populate_course`, §2.1) либо `ToolFailure`.


### 1.10. `update_module(schema: UpdateModuleSchema)`

Точечное обновление **одного** существующего модуля по `cmid` (`page`/`book`/`url`/`resource`/`label`) через WS `local_mcp_update_module`; тип определяется на стороне Moodle, не относящиеся к типу поля игнорируются. Для одного модуля предпочтительнее `build_or_update_course`.

**`UpdateModuleSchema`:**
| Поле | Тип / дефолт | Назначение |
|---|---|---|
| `cmid` | `int` (обязателен) | ID модуля курса |
| `name` | `str \| None`, `min_length=1` | Название (`None` — не менять; пустая строка отклоняется валидатором) |
| `intro`, `content` | `str \| None`, default `None` | Описание/контент (Markdown → HTML); `None` — не менять, `""` — очистить |
| `content_format` | `"markdown" \| "html"`, default `"markdown"` | Формат `content`/глав: `"html"` — санитайзер `nh3.clean()` без Markdown-конвертации (`intro` всегда Markdown→HTML) |
| `chapters` | `list[{title, content="", subchapter=0, content_format="markdown"}]` | Главы книги (отправляются только при явном задании); `content_format` — формат главы; обновление глав in-place (id глав и их файлы `mod_book/chapter/<id>` сохраняются) |
| `externalurl` | `str \| None`, default `None` | URL для `mod_url` (`None`/`""` — не менять) |
| `file_path` / `filename` + `file_content_base64` | `str` | Источник файла `resource` (XOR; `file_path` резолвится от `RESOURCE_ROOT`) |
| `display` | `int \| None`, 0..6 | Режим отображения `resource`/`url` (`None` — не менять) |
| `idnumber` | `str \| None` (≤ 100) | Идентификатор модуля (пустое значение не затирает) |
| `visible` | `int \| None`, 0\|1 | Видимость модуля (`None` — не менять) |

Все поля кроме `cmid` опциональны. В WS уходят только явно переданные поля (`model_fields_set`): `None`/отсутствие — оставить значение из БД, явная пустая строка `""` для `intro`/`content` — очистить поле; `visible=None` не меняет видимость модуля.

**Ответ:** `{"success": bool, "cmid": int, "action": "updated", "warnings"?: [...]}` либо `ToolFailure`. Коды ошибок/предупреждений: `updatemodnotfound`, `updatemodunsupported`, `updatemodidnumbertoolong`, `resourcerootdenied`.

### 1.11. `build_or_update_course(shortname, fullname, category_name, schema, mode="replace", allow_shrink=False, visible_on_create=0)`

Идемпотентный цикл: `find_or_create_category` → `ensure_course` → импорт inline-XML quiz → `populate_course` (+ `delete_empty_sections` при `remove_empty_sections=true`). Детали схемы — §1.11.1.

- `mode="replace"` — обновляет перечисленные модули на месте (сохранение `cmid`/`instance`); **не удаляет** модули и секции, не упомянутые в `sections[]` (v0.13.0 / #77). Пустой `sections=[]` отклоняется до сетевых вызовов (`errorcode=emptyreplace` в MCP, `populateerror_emptyreplace` в WS). `mode="append"` — только добавляет.
- `allow_shrink=true` — разрешить `replace` quiz меньшим числом вопросов (иначе `quizshrinkblocked`).
- `visible_on_create` — видимость курса только при создании (0 скрыт / 1 виден).
- Повтор непустого `idnumber` внутри схемы (`modules` всех секций) → `ValidationError` → `ToolFailure` до сетевых вызовов (#58).

**Ответ:** `{"courseid", "categoryid", "created", "sectionsprocessed", "modulescreated", "modulesupdated", "modulesdeleted", "modules": [{modname, name, action ("created"|"updated"), cmid}], "warnings"?: [...]}` либо `ToolFailure`.

#### 1.11.1. Модели `CourseSchema` (`course_schema.py`)

| Модель | Поля |
|---|---|
| `CourseSchema` | `shortname` (≥1), `fullname` (≥1), `summary`, `sections[]`, `remove_empty_sections=false` |
| `CourseSectionSchema` | `sectionnum` (`-1`..`200`, default `-1`), `name`, `summary`, `visible` 0\|1, `modules[]` |
| `LabelModule` | `type="label"`, `content`, `content_format` (`"markdown"`/`"html"`, default `"markdown"`), `visible`, `idnumber` — канонический текст в `content` (дублируется в `intro` для legacy-клиентов) |
| `PageModule` | `type="page"`, `name`, `intro`, `content`, `content_format` (`"markdown"`/`"html"`, default `"markdown"`), `visible`, `idnumber` |
| `BookModule` | `type="book"`, `name`, `intro`, `chapters[]` (`title`, `content`, `subchapter` 0\|1, `content_format` `"markdown"`/`"html"`, default `"markdown"`), `visible`, `idnumber` |
| `ResourceModule` | `type="resource"`, `name`, `intro`, `file_path`, `display` 0..6, `visible`, `idnumber` |
| `UrlModule` | `type="url"`, `name`, `intro`, `externalurl` (http/https, валидируется), `display` 0..6, `visible`, `idnumber` |
| `QuizModule` | `type="quiz"`, `name`, `intro`, `question_ids[]` **XOR** `xmlcontent`, `maxgrade` (> 0, default 10.0), `visible`, `idnumber`. Пропуск `intro`/`visible`/`maxgrade` не отправляет эти ключи в `populate_course` (обновление сохраняет текущие значения; создание применяет PHP-дефолты). Явные `""`, `visible=0` и `visible=1` передаются. |
| `AssignModule` | `type="assign"`, `name`, `intro`, `duedate` (≥ 0), `allowsubmissionsfromdate` (≥ 0), `grade` (> 0, default 100.0, округляется до int), `submissiontypes` (`onlinetext`/`file`/`onlinetext,file`), `visible`, `idnumber` |

- `idnumber` во всех 7 моделях модулей — `str | None`, ≤ 100 символов.
- Тексты (`summary`, `intro`, `content`, главы) — Markdown → HTML (`markdown` + `nh3.clean()` по whitelist); при `content_format="html"` `content` и главы не конвертируются (только `nh3.clean()`), сохраняя разметку и `@@PLUGINFILE@@`.
- `visible` — у каждой секции и каждого модуля независимо (0/1, дефолт 1).
- `sectionnum=-1` — секция ищется по точному имени `name` и создаётся в конце курса.


## 2. Веб-сервисы Moodle (`local_mcp_*`, сервис `mcp`)

### 2.1. Запись

| Сервис | Capabilities (`db/services.php`) | Запрос | Ответ |
|---|---|---|---|
| `local_mcp_import_xml` | `moodle/question:add` | `courseid`, `xmlcontent`, `categoryname` (опц.) | `success`, `imported`, `skipped`, `categoryid`, `questionids[]`, `warnings[]` |

**Структура `xmlcontent`:** тот же контракт, что в §1.2 (`validate_quiz_xml`): корень `quiz` без namespace/префикса; `<question>` — только прямые дети `<quiz>`; минимум один импортируемый вопрос (`type` ≠ `category`). Разбор: `DOMDocument::loadXML(..., LIBXML_NONET)`; проверка структуры — до поиска курса и `qformat_xml`. Отказы: `success=false`, `warnings[]` с `warningcode` `invalidxml` (битый XML, неверный корень/namespace/вложенность) или `noquestions` (пустой `<quiz>`, только `category`, нет ни одного вопроса для импорта); `warningparam` для структурных ошибок — `xmlcontent`. Тексты warning могут отличаться от Python, вердикт на фикстурах `tests/fixtures/quiz_xml/` совпадает.
| `local_mcp_create_quiz` | пусто (`''`); права в `execute()`/`create_module()` | `courseid`, `name`, `intro`, `section`, `questionids[]`, `maxgrade`, `visible` (0\|1, default 1) | `quizid`, `cmid`, `addedcount`, `url` (`/mod/quiz/view.php?id=<cmid>`) |
| `local_mcp_find_or_create_category` | `moodle/category:manage` | `name`, `parentname` (опц.; родитель ищется сравнением имён в PHP — кросс-БД) | `success`, `categoryid`, `created`, `warnings[]` |
| `local_mcp_ensure_course` | пусто (`''`); `moodle/course:create`/`:update`/`:changecategory` в `execute()` | `shortname`, `fullname`, `categoryid`, `summary` (HTML), `visible` (только при создании) | `success`, `courseid`, `created`, `visible`, `warnings[]` |
| `local_mcp_populate_course` | пусто (`''`); `moodle/course:manageactivities`, `mod/<modtype>:addinstance`, `moodle/question:useall` | `courseid`, `mode` (`replace`/`append`), `sections[]` -> `modules[]`: `modname` (`label`/`page`/`book`/`resource`/`url`/`quiz`/`assign`), `name`, `intro`, `content`, `visible`, `idnumber`, `chapters[]` (book), `draftitemid`+`display` (resource), `externalurl`+`display` (url), `questionids[]`+`maxgrade` (quiz), `duedate`+`allowsubmissionsfromdate`+`grade`+`submissiontypes` (assign); верхний уровень `allow_shrink` (bool, default `false`) | `success`, `courseid`, `sectionsprocessed`, `modulescreated`, `modulesupdated`, `modulesdeleted`, `modules[]`, `warnings[]` |
| `local_mcp_delete_empty_sections` | пусто (`''`); `moodle/course:update` в `execute()` | `courseid`, `dryrun` | `success`, `courseid`, `deletedcount`, `sections[]` (`{section, name}`), `warnings[]` |
| `local_mcp_upload_draft_file` | пусто (`''`); `moodle/user:manageownfiles` в `context_user` | `filename`, `contentbase64` (≤ 15 МБ), `draftitemid` (0 — новая зона) | `success`, `draftitemid`, `filename`, `filesize`, `warnings[]` |
| `local_mcp_update_module` | пусто (`''`); `moodle/course:manageactivities` в `module_updater` | `cmid`, `name`, `intro`, `content`, `chapters[]`, `externalurl`, `draftitemid`, `display`, `idnumber`, `visible` | `success`, `cmid`, `action` (`updated`), `warnings[]`; ошибки: `updatemodnotfound`, `updatemodunsupported`, `updatemodidnumbertoolong` |

Особенности `local_mcp_update_module`: параметры `name`/`intro`/`content`/`externalurl`/`display`/`visible` принимают `null` (`VALUE_DEFAULT`): отсутствующее значение → поле остаётся из БД, явная пустая строка `intro`/`content` → очистка поля; `visible` применяется, только если передан и отличается от текущего (`set_coursemodule_visible()`). Файлы модулей не затрагиваются: `introeditor['itemid'] = IGNORE_FILE_MERGE` (filearea `mod_<name>/intro` сохраняется), главы `book` обновляются in-place.

Особенности `local_mcp_populate_course`: повтор непустого `idnumber` **внутри входящего payload** — первый модуль остаётся, последующие дубли пропускаются с warning `populateidnumberdup` (#58); изменение `summary` секции сохраняется, пустой `summary` очищает поле (#63). `mode=replace` с `sections=[]` → `success=false`, `populateerror_emptyreplace`. Label: `content`/`intro` с `null` по умолчанию (пропуск сохраняет текст); пустые WS-дефолты не очищают хранимый текст. Quiz: пропуск `intro`/`visible`/`maxgrade` (`null`) сохраняет текущие значения при обновлении; при создании действуют дефолты `intro=""`, `visible=1`, `maxgrade=10`. Две версии одной записи банка в новом quiz отклоняются (`quizstructureblocked`). Один вызов `populate_course` выполняется в делегированной транзакции Moodle; при сбое возможен частичный отказ (`populatepartial`). Цикл `build_or_update_course` — отдельные WS без общей транзакции: при ошибке после `ensure_course` эффекты предыдущих шагов сохраняются (поле `completed_stages` в `ToolFailure`). Quiz `visible` при создании/обновлении через populate; смена видимости требует `moodle/course:activityvisibility`.

### 2.2. Чтение

Capability на уровне функции не декларируется: `execute()` допускает `moodle/course:view` либо активную запись (`is_enrolled()`); `find_courses` валидирует системный контекст и скрывает курсы без `moodle/course:viewhiddencourses`. Ответы — JSON-структуры (`TypedDict` на стороне Python: `FindCoursesResult`, `CourseStructureResult`, `ModuleContentResult`).

| Сервис | Запрос | Ответ (ключевые поля) |
|---|---|---|
| `local_mcp_find_courses` | `query: string`, `categoryid: int` (0 = все), `offset: int` (>= 0), `limit: int` (1..200, по умолчанию 50) | `success`, `courses[]`: `{id, shortname (raw), fullname (formatted), categoryid, categoryname, visible}`, `total`, `has_more`, `warnings[]`; `SITEID` исключён |
| `local_mcp_get_course_structure` | `courseid: int`, `include_system: bool` (default `false`) | `fullname/shortname/idnumber`, `sections[]`: `{sectionid, section, name, summary, visible, available, modules[]}`; модуль: `{cmid, modname, name, idnumber, visible, uservisible, is_system, url, supported, char_count_estimate}` + `warnings[]` |
| `local_mcp_get_module_content` | `courseid: int`, `cmids[]: int[]`, `raw_html: bool` (default `false`) | `modules[]`: `{cmid, modname, name, content, format (text\|markdown\|html), truncated, warnings[]}` + `warnings[]`; PHP отдаёт полный текст (`truncated=false`), обрезка батча по `max_chars` — на MCP-сервере; `raw_html=true` → `page`/`label`/главы `book` как HTML (`format="html"`, главы `<h2>`/`<h3>`) |

Особенности `find_courses`: SQL-фильтрация через DML API (`sql_like` + `sql_compare_text`, `count_records_sql`), `ORDER BY c.fullname ASC, c.id ASC`, без `moodle/course:viewhiddencourses` — `c.visible = 1`. `total`/`has_more` считаются до помодульной фильтрации course-level overrides, поэтому при них могут переоценивать фактический список.

### 2.3. Ошибки `moodle_exception` в ответе WS

Ответ содержит `exception` (имя PHP-класса, напр. `core\exception\moodle_exception`), `errorcode` и `message` (человекочитаемый текст lang-строки). Клиент предпочитает `message`; `exception` — только fallback при его отсутствии.

