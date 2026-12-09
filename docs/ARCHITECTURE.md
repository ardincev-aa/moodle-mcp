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
            |  (qwen4-35b-a3b@iq2_s)    |                                   |   local_mcpquiz plugin    |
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
   - **Назначение:** формирует системный промпт со строгими правилами разметки Moodle XML (экранирование CDATA, структура `<question type="...">`, корректные веса ответов `fraction`) и отправляет запрос в `LLM_BASE_URL`.
   - **Постобработка:** очищает ответ модели от markdown-оберток (`` ```xml ``) и возвращает чистый XML.
2. **`validate_quiz_xml`**
   - **Назначение:** быстрая локальная проверка XML перед обращением к Moodle.
   - **Механизм:** парсинг через стандартный `xml.etree.ElementTree`, проверка наличия корневого тега `<quiz>`, непустого списка `<question>` и базовых дочерних узлов (`<name>`, `<questiontext>`).
3. **`import_quiz_xml`**
   - **Назначение:** отправка проверенного XML в Moodle.
   - **Механизм:** `POST`-запрос к `/webservice/rest/server.php` с параметрами `wsfunction=local_mcpquiz_import_xml`, `moodlewsrestformat=json`, `courseid`, `xmlcontent`, `categoryname`.

---

### 2.2. Локальный плагин Moodle (`moodle-code/public/local/mcpquiz/`)
Плагин реализует внешний веб-сервис `local_mcpquiz_import_xml` (объединенный в сервис `mcpquiz`).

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

## 3. Схема данных веб-сервиса `local_mcpquiz_import_xml`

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

### 2.3. Автосоздание элемента «Тест» (`local_mcpquiz_create_quiz`)
- **MCP-инструмент `create_quiz`:** принимает `courseid`, `name`, `intro`, `section`, `questionids` (из ответа `import_quiz_xml`) и `maxgrade`.
- **Веб-сервис Moodle (`classes/external/create_quiz.php`):**
  1. Проверяет права `moodle/course:manageactivities` и `mod/quiz:addinstance` на целевом курсе.
  2. Создаёт экземпляр модуля `quiz` через `add_moduleinfo()`.
  3. Привязывает вопросы через `quiz_add_quiz_question()` и пересчитывает сумму баллов актуальным API Moodle 5.1 (`\mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades()`).
  4. Возвращает `quizid`, `cmid`, `addedcount` и прямую ссылку `url` (`/mod/quiz/view.php?id=<cmid>`).
