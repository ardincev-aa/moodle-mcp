# Текущий план: Согласовать контракт валидации Moodle XML в PHP и Python
**Issue:** #79

Рамки: патч 0.12.1, только исправление расхождения структуры XML. Семантику `truefalse`/`shortanswer`/CJK на PHP не переносить. Сигнатуры WS `local_mcp_import_xml` и MCP-инструментов не менять. Правила Moodle не расширять.

Зафиксированный контракт структуры (источник — ядро, не текущее поведение плагина):
- `question/format/xml/format.php:qformat_xml::readquestions()` читает `$xml['quiz']['#']['question']`.
- `lib/classes/xml_parser.php:xml_parser::parse(string $data, int $whitespace = 1, string $encoding = 'UTF-8', bool $reporterrors = false): array|false` — `XML_OPTION_CASE_FOLDING = 0`, ключ корня — точное имя тега.
- Допустимый документ: well-formed XML; корневой элемент с локальным именем ровно `quiz` (регистр значим); без namespace URI и без префикса у корня и у прямых дочерних `question`; узлы `<question>` (включая `type="category"`) — только прямые дети `<quiz>`; минимум один прямой ребёнок `<question>` с `type`, отличным от `category` (после этого PHP по-прежнему может вернуть `noquestions`/успех дедупликации по своей текущей логике импорта).
- Пространства имён Moodle XML вопросов не использует (`lib/tests/sample_questions.xml` — корень `<quiz>` без `xmlns`). Текущий Python снимает `{uri}` только у корня и ищет `iter("question")` на любой глубине; PHP проверяет well-formedness, но не корень, и считает только прямых детей `documentElement`.
- Security: PHP — `DOMDocument::loadXML(..., LIBXML_NONET)` без внешних сущностей; Python — `xml.etree.ElementTree` без сети. В ответах не отдавать сырой XML, токены и внутренние пути.
- Коды: PHP `warningcode` только `PARAM_ALPHANUM` без `_` — для отказа структуры использовать существующие `invalidxml` / `noquestions` / `emptyxml`. Python отказ структуры — `QuizXmlError` → MCP `quizvalidationfailed`. Тексты ошибок PHP/Python могут отличаться языком; совпадать должен вердикт accept/reject на общих фикстурах структуры.
- Общие фикстуры структуры: `moodle-code/public/local/mcp/tests/fixtures/quiz_xml/` (каталог уже исключён из `local_mcp_testsuite`). Семантические кейсы Python в общий набор не входят.

- [x] **Шаг 1:** Зафиксировать единый контракт структуры Moodle XML и каталог общих фикстур
  - **Слой:** Docs
  - **Файлы:** `docs/API.md` (177 строк); создать `moodle-code/public/local/mcp/tests/fixtures/quiz_xml/` (новые XML + `README` со списком кейсов)
  - **Точка правки:** `docs/API.md` разделы `1.2 validate_quiz_xml` и `2.1 local_mcp_import_xml` — якорь; строки 39–48 и 149 — подсказка
  - **Строк изменяется:** ~40 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:** в `docs/API.md` явно записать: корень `quiz`; запрет namespace/префикса; вопросы только прямые дети `<quiz>`; PHP `invalidxml`/`noquestions`; Python `quizvalidationfailed`; путь общих фикстур. Фикстуры минимум: `valid_two_questions.xml`, `valid_category_then_question.xml`, `invalid_root_html.xml`, `invalid_root_Quiz.xml`, `invalid_xmlns_default.xml`, `invalid_prefixed_root.xml`, `invalid_nested_question.xml`, `invalid_empty_quiz.xml`, `invalid_category_only.xml`, `invalid_broken.xml`. Валидные фикстуры — без семантики, которую Python отвергает по другим правилам.
  - **Ядро к проверке (`search_moodle_core`):** `qformat_xml::readquestions` (`question/format/xml/format.php`); `xml_parser::parse` (`lib/classes/xml_parser.php`). Пробел индекса: `lib/classes/xml_parser.php` нет в `TARGET_PATHS`. MCP `moodle-rag` в этой сессии планирования был недоступен; сигнатуры выше сняты адресным чтением облачной моделью.
  - **Зависимости:** нет
  - **Проверка:** `wc -l docs/API.md`; наличие всех перечисленных файлов фикстур; сверка текста контракта с якорями ядра выше

- [ ] **Шаг 2:** Проверять структуру XML в WS `local_mcp_import_xml` по контракту шага 1
  - **Слой:** PHP
  - **Файлы:** создать `moodle-code/public/local/mcp/classes/local/quiz_xml_structure.php`; `moodle-code/public/local/mcp/classes/external/import_xml.php` (659 строк)
  - **Точка правки:** новый `\local_mcp\local\quiz_xml_structure::validate(\DOMDocument $dom): ?array`; вызов из `import_xml::execute()` сразу после успешного `loadXML` и до поиска курса — якорь; `import_xml.php` строки 113–122 — подсказка
  - **Строк изменяется:** ~80 в новом файле + ~15 в `execute()` (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** `execute(int $courseid, string $xmlcontent, string $categoryname = ''): array` без смены параметров/returns. После `validate_context(context_system)` и well-formed `LIBXML_NONET`: если локальное имя корня не `quiz`, есть `namespaceURI`/префикс, либо `<question>` не является прямым ребёнком корня — `failure('invalidxml', 'xmlcontent', get_string('importerror_invalidfile', 'local_mcp'))`. Не использовать `strtolower` для имени корня. Существующий `first_question_node()` / `noquestions` сохранить. Не переносить Python-семантику truefalse/shortanswer/CJK. `import_xml.php` > 400 строк — только точечный вызов хелпера, без `/split-file`. Новый `.php` — `phpcs --standard=moodle` с 0 ошибок. Порядок: токен → разбор → структура → курс.
  - **Ядро к проверке (`search_moodle_core`):** не более двух вызовов: `qformat_xml::readquestions`; `xml_parser::parse`. Не читать ядро напрямую на локальной модели. `LIBXML_NONET` — инвариант `.clinerules/security.md` §4.
  - **Зависимости:** шаг 1
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/local/quiz_xml_structure.php`; `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/import_xml.php`; `phpcbf`/`phpcs --standard=moodle` по этим двум файлам; `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +`

- [ ] **Шаг 3:** PHPUnit: общие фикстуры структуры и регресс текущего импорта
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/quiz_test.php` (509 строк); фикстуры шага 1
  - **Точка правки:** `quiz_test::test_import_xml_failures()` и новые методы рядом с `test_import_xml_only_category_fails()` — якорь; строки 130–150 и 456–481 — подсказка
  - **Строк изменяется:** ~80 (тестовый файл, лимит split-file не действует)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** каждый invalid-фикстур структуры → `success=false` и `warningcode` `invalidxml` либо `noquestions` согласно шагу 1; valid-фикстуры по-прежнему импортируются (`success=true`). Не ломать `test_import_and_create_quiz_end_to_end`, дедуп, `emptyxml`, битый `<quiz><broken>`. Фикстуры читать с диска из `tests/fixtures/quiz_xml/`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 2
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 4:** Привести `validate_quiz_xml()` к тому же структурному контракту
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/quiz_xml.py` (359 строк)
  - **Точка правки:** `validate_quiz_xml()` — якорь; строки 87–120 — подсказка; локальное имя без снятия namespace: `_local_tag_name()` строки 280–283
  - **Строк изменяется:** ~40 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** `validate_quiz_xml(xmlcontent: str) -> QuizInfo`; отказ — `QuizXmlError`. Корень: локальное имя ровно `quiz`, без `{uri}` и без префикса; не принимать `{uri}quiz` как валидный корень. Вопросы считать только среди прямых детей корня с локальным именем `question`; namespaced/`prefix:question` — отказ. `root.iter("question")` для подсчёта импортируемых вопросов не использовать. Семантику truefalse/shortanswer/CJK и warnings сохранить. `server.py` не менять: `_validate_quiz_xml_for_import()` уже мапит `QuizXmlError` в `quizvalidationfailed`. Файл 250–400 строк — структурная правка одного метода, исполнять в облаке.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 1
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [ ] **Шаг 5:** pytest на общих фикстурах структуры
  - **Слой:** Python
  - **Файлы:** `mcp-server/tests/test_quiz.py` (627 строк); при необходимости путь к фикстурам в `mcp-server/tests/helpers.py` (265 строк)
  - **Точка правки:** `test_validate_wrong_root_tag()` / `test_validate_broken_syntax()` — якорь; строки 52–67 — подсказка; новые тесты рядом
  - **Строк изменяется:** ~60
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** те же файлы `moodle-code/public/local/mcp/tests/fixtures/quiz_xml/`, что в шаге 3. Valid → `valid is True`; invalid структуры → `valid is False`. Существующие семантические тесты `test_quiz.py` не ослаблять. Сеть не использовать.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 4
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [ ] **Шаг 6:** Согласовать описание архитектуры и подтвердить позитивный live smoke импорта на обеих СУБД
  - **Слой:** Docs
  - **Файлы:** `docs/ARCHITECTURE.md` (120 строк)
  - **Точка правки:** таблица инструментов, строка `validate_quiz_xml` — якорь; строка 40 — подсказка; абзац про `LIBXML_NONET` строки 69 — подсказка
  - **Строк изменяется:** ~10 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:** текст `ARCHITECTURE.md` совпадает с шагом 1: корень `quiz`, без namespace, вопросы — прямые дети, PHP `LIBXML_NONET`. Live smoke: позитивный `import_quiz_xml` валидной фикстуры шага 1 на dev PostgreSQL (`localhost:8080`) и staging MySQL 8.4 (`localhost:8081`); токены в вывод не печатать. PHPUnit `local_mcp_testsuite` на staging — команда из `docs/LOCAL_DEV.md`. Если Docker/стенд недоступен — шаг BLOCKED, не считать smoke пройденным.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 3, шаг 5
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`; staging PHPUnit по `docs/LOCAL_DEV.md`; `cd mcp-server && uv run ruff check . && uv run pytest`; позитивный live smoke импорта на обеих СУБД
