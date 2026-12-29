# Текущий план: moodle-mcp v0.13.0 — целостность курса и управление вопросами

Согласован расширенный объём 29.12.2026. База main `4b51449310e4ca8a0078c3e3ca639117dbee9ea5`, опубликована v0.12.1. Цель — 14 MCP и 14 WS. Moodle 5.3.2, PHP 8.3, Python 3.14.x, uv.lock, PostgreSQL 17 и MySQL 8.4. План не означает прохождение проверок.

| Очередь | Задача | Решение |
|---|---|---|
| PR 1 | #77 critical → #78 high | Сначала сохранность данных, затем видимость. |
| PR 2 | #80 high | Проверить ответы всех 11 WS до подключения новых операций. |
| PR 3 | Управление вопросами, номер не назначен | Просмотр → подтверждение → слот → запись банка → регистрация. |
| Приёмка | #81 high | Реальные роли и повтор F-01/F-02, затем новые сценарии. |
| PR 4 | /release | Версии, журнал изменений, архив. Выпуск владельцем. |
| Вне выпуска | #105 | Ждать фактической группы Dependabot. F-03 остаётся наблюдением. |

## Навигация для передачи

| Шаги | Результат |
|---|---|
| 1–5, 6–11, 12–17, 18–22 | Метка, план курса, структура quiz, видимость |
| 23–29 | 11 контрактов REST |
| 30–35, 36–40 | Просмотр и права, подтверждение |
| 41–44, 45–48 | Слот и банк |
| 49–53, 54–58 | Python и подключение инструментов |
| 59–63 | Стендовая приёмка |
| 64–68 | Кандидат и архив |

## Порядок работы

- Это один файл на релиз. Каждый пакет содержит 4–7 шагов. Выполняй /next-task по одному первому открытому шагу в порядке номеров. Читай общие правила и текущий пакет. Не заменяй весь план при декомпозиции одного шага. Отмечай шаг только после успешной проверки. Незакрытые зависимости блокируют следующий шаг.
- AGENTS.md, .clinerules/db-and-workflow.md §§3–5, 8, 12–16, security.md и workflows/next-task.md обязательны. [CLOUD] передай облачному исполнителю. Одна правка — один слой. Локально до 2 файлов правок, 3 файлов / 600 строк чтения, до 150 строк изменения, 2 попытки. Для больших файлов только указанный метод. При дрейфе строк следуй символу. При изменении контракта остановись. Новые символы явно отмечены как создаваемые.
- NOTES.md локальный, в Git отсутствует. До старта проверь местные записи по §15, сохрани проверенные факты, начни с NOTES.md.example. До 150 строк, без кода и секретов. На базе план пуст, архивировать нечего. Не коммить NOTES.md. Никаких операций с трекером, коммитов, смены веток, merge и тегов агентом. Границы PR — точки ревью и передачи владельцу, не отдельный PR на шаг.
- После каждого пакета /review-diff. Для каждого PR сверяй базу с актуальным main. Не передавай на merge с красными тестами. Данные стенда только в новых одноразовых курсах. **Курс 39 исключён**, включая очистку и изменение видимости.
- По завершении локального шага передавай следующий [CLOUD] вместе с номером, статусом и NOTES.md. Не запускай все шаги подряд без проверки профиля. В шагах QA исполнитель стенда — DSH, облачный профиль проверяет доказательства.
- Пути относительно корня. `P/` = `moodle-code/public/local/mcp/`, `E/` = `P/classes/external/`, `L/` = `P/classes/local/`, `M/` = `mcp-server/src/moodle_mcp/`, `T/` = `mcp-server/tests/`. Числа в скобках — строки исходной базы по LF (эквивалент wc -l). Для создаваемых файлов указан шаг создания. Актуальные размеры сверяй локально перед правкой.
- Каждый изменённый внешний метод покрывай тестом в том же шаге. По workflow создать P/tests/external_test.php для новых контрактов, ранее в дереве его нет. Существующие проверки в профильных файлах не терять. Все новые warningcode только PARAM_ALPHANUM без подчёркиваний. Не включать токены, ответы учащихся и необработанные тела ошибок в логи.
- Перед PHP-правкой проверь перечисленные символы через search_moodle_core(query, limit=1), фиксируй в NOTES.md. На этапе подготовки сверены исходники тега v5.3.2 и MOODLE_503_STABLE e1db652, локальный индекс недоступен. Если символ отсутствует, остановить зависимый шаг и передать расширение TARGET_PATHS облачному профилю по §9. Не читать ядро локально напрямую.

## Проверки из корня WSL

В поле проверки приведена команда основного теста. Для PHP всегда сначала выполнить §4 по каждому изменённому файлу. В контейнере путь начинается с public/local/mcp/. Для новых файлов phpcs должен вернуть 0, для существующих не добавлять ошибок. После изменения db/access.php, db/services.php или version.php выполнить также блок U до полного PHPUnit. Не менять боевую БД.

```bash
# F — подставить фактический путь файла в контейнере
F=public/local/mcp/tests/external_test.php
docker compose exec -T -w /var/www/moodle moodle php -l "$F"
docker compose exec -T -w /var/www/moodle moodle phpcbf --standard=moodle "$F"
docker compose exec -T -w /var/www/moodle moodle phpcs --standard=moodle "$F"
docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +
# U — только при изменении регистрации, прав или версии
docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive
docker compose exec -T -w /var/www/moodle moodle php admin/cli/purge_caches.php
docker compose exec -T -w /var/www/moodle moodle php public/admin/tool/phpunit/cli/init.php
```

## Контракты, общие для пакетов

1. Схема — источник желаемых изменений. Пропуск сохраняет существующее. Пустой replace запрещён. В этом выпуске нет разрешения на массовую очистку пропущенных модулей. allow_shrink не разрешает удаление теста или вопроса банка. Не обещать общей транзакции нескольких REST-вызовов.
2. Авторитетная проверка в PHP для прямого REST и MCP. validate_parameters, validate_context и проверка реальных прав в каждом контексте. Не доверять присланным связям ID. На чужие объекты одинаковый отказ без раскрытия сведений. Все запросы чтения параметризованы, изменения вопросов только штатными API.
3. Контракт WS → Python. success — результат обработки запроса. Успешный preview содержит dry_run=true, allowed:bool, target, impact, blockers[] и только при allowed=true confirmation_token. Исполнение требует dry_run=false и токен. Отказ исполнения — success=false, warnings[{warningcode,message}], затем MoodleApiError → ToolFailure. Успех записи содержит outcome, target и проверенные фактические изменения. Не путать ошибку транспорта и доказанный отказ. Не повторять запись автоматически.
4. Контракт удаления — один объект. Preview ничего не меняет в учебных данных. Короткоживущий подписанный токен на 300 с связывает пользователя, действие, курс, контекст, цель и снимок состояния. Проверять срок, подпись и состояние на сервере. Сам токен не подтверждает волю человека. Оркестратор показывает последствия и ждёт явного согласия. Не хранить токен в журнале. Без force, пакетов, скрытия, восстановления, новых таблиц и внешних сервисов.
5. Для записи заново загрузить данные после блокировки, проверить полномочия и зависимости внутри транзакции, сверить постусловия, при расхождении откатить. Блокировка MCP сама по себе не защищает от Moodle UI. Если конкурентную безопасность доказать не удалось, не включать запись, остановить выпуск и сообщить владельцу. При повторе допустим отказ об отсутствии цели без мутаций. Не обещать exactly-once.

## PR 1 · #77 · Пакет A. Метка и область замены

- [ ] **Шаг 1:** Исправить сериализацию label
  - **Слой:** Python
  - **Файлы:** `M/course_schema.py` (437), `T/test_courses.py` (2876)
  - **Точка правки:** section_to_payload 315–336, test_build_or_update_course_replace_updates_module_in_place 167
  - **Строк изменяется:** ~35
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** section_to_payload(section: CourseSectionSchema) → dict[str, object]. Канонический content = render_content(...), intro совместим. Проверить HTML, Markdown и idnumber в отправленном REST payload.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 2:** Создать тестовый каркас и единое разрешение текста
  - **Слой:** PHP
  - **Файлы:** `P/tests/external_test.php` (новый), `E/populate/label_text.php` (новый)
  - **Точка правки:** Новые external_test и label_text::resolve
  - **Строк изменяется:** ~90
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** По образцу populate_course_test 17–36. resolve(array $module, ?string $current): string. Непустой content, иначе непустой legacy intro, иначе сохранить current при пропуске. Явную очистку не выводить из дефолта WS. Новая метка может использовать name. Проверить все ветви.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 1
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 3:** Согласовать запись label
  - **Слой:** PHP
  - **Файлы:** `E/populate/module_processor.php` (495), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** build_module_info 204–207, update_module 360–402
  - **Строк изменяется:** ~60
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Применить resolve в обеих точках, синхронизировать introeditor.text и intro, сохранить IGNORE_FILE_MERGE. Тест трёх replace по WS с payload прежнего клиента. Текст, сосед, один cmid.
  - **Ядро к проверке (`search_moodle_core`):** update_moduleinfo($cm, $moduleinfo, $course, $mform=null)
  - **Зависимости:** шаг 2
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 4:** Согласовать ключ и отсутствие полей
  - **Слой:** PHP
  - **Файлы:** `E/populate/course_populator.php` (1029), `E/populate_course.php` (256), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** process_module 670–681, execute_parameters 56–58
  - **Строк изменяется:** ~65
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Ключ label_match_key брать от того же текста. Сохранить различие пропуска и пустой строки до применения дефолтов. Не менять семантику остальных типов. Одинаковые label, idnumber, пропуск текста и неизменный повтор через clean_returnvalue.
  - **Ядро к проверке (`search_moodle_core`):** external_api::clean_returnvalue
  - **Зависимости:** шаг 3
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 5:** Отклонить пустой replace до сети
  - **Слой:** Python
  - **Файлы:** `M/course_tools.py` (669), `T/test_courses.py` (2876)
  - **Точка правки:** _build_or_update_course_impl 461–520
  - **Строк изменяется:** ~45
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** mode=replace и schema.sections=[] → ToolFailure с errorcode=emptyreplace до find_or_create_category. append сохраняет прежний контракт. MockTransport подтверждает 0 вызовов.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 4
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

## PR 1 · #77 · Пакет B. План применения курса

- [ ] **Шаг 6:** /split-file — каркас проверки курса
  - **Слой:** PHP
  - **Файлы:** `E/populate/population_plan.php` (новый), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новые population_plan::collect и тест
  - **Строк изменяется:** ~65
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** collect(array $sections, array &$warnings): array возвращает текущие индексы claimed и duplicates через существующие методы. Сравнить результаты старых вызовов. Пока без изменения поведения.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 5
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 7:** Вынести построение индексов
  - **Слой:** PHP
  - **Файлы:** `E/populate/course_populator.php` (1029), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** run_population 70–76, collect_claimed_idnumbers 383, collect_duplicate_idnumber_positions 409
  - **Строк изменяется:** ~30
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** Один вызов population_plan::collect, сохранить формат ключей и предупреждения. Тест совпадения для переноса между секциями и дублей.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 6
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 8:** Сформировать полный план без мутаций
  - **Слой:** PHP
  - **Файлы:** `E/populate/population_plan.php` (с шага 6), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Добавить population_plan::prepare
  - **Строк изменяется:** ~145
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** prepare(object $course,array $sections,array $allsections,string $mode,bool $allowshrink): array. Проверить все секции, принадлежность, типы, idnumber, конфликты, дубли, права add/update/move, доступность ресурсов. Записать пары цель→cmid и снимок. Отказ для недопустимой последней секции без изменений. Разрешить append только по его контракту. Цель, изменившаяся после планирования, не должна выбираться заново по имени.
  - **Ядро к проверке (`search_moodle_core`):** get_fast_modinfo, require_capability
  - **Зависимости:** шаг 7
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 9:** Остановить неявную очистку
  - **Слой:** PHP
  - **Файлы:** `E/populate/course_populator.php` (1029), `P/tests/populate_course_test.php` (2959), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** run_population 53–233, тесты 674, 735, 2632
  - **Строк изменяется:** ~120
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** До resolve_and_prepare_section вызвать prepare. Пустой REST replace → emptyreplace. Исключить обе автоматические очистки остатков, сохранить неупомянутые модули, порядок и секции при переносе. Переписать прежние ожидания в тестах по смыслу, добавить quiz с попытками и системные модули. Не ослаблять проверки cmid.
  - **Ядро к проверке (`search_moodle_core`):** get_fast_modinfo
  - **Зависимости:** шаг 8
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 10:** Защитить применение и частичный отказ
  - **Слой:** PHP
  - **Файлы:** `E/populate_course.php` (256), `E/populate/course_populator.php` (1029), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** execute 192–240, process_module 690–776
  - **Строк изменяется:** ~135
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Охватить run_population транзакцией Moodle, повторно сопоставить снимок перед записью. false от обработки, позднее исключение, отказ переноса или переупорядочения не дают success=true. Не поглощать required_capability_exception и quizshrinkblocked. Проверить rollback, кеш, файлы и события. Для неподтверждённого отката вернуть populatepartial.
  - **Ядро к проверке (`search_moodle_core`):** moodle_database::start_delegated_transaction, moodle_transaction::rollback
  - **Зависимости:** шаг 9
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 11:** Уточнить границу нескольких REST-запросов
  - **Слой:** PHP
  - **Файлы:** `M/course_tools.py` (669), `T/test_courses.py` (2876)
  - **Точка правки:** _build_or_update_course_impl 545–655
  - **Строк изменяется:** ~85
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Отмечать завершённые категории, курс, импорты и draft. При отказе ToolFailure сообщает безопасный этап и уже применённые эффекты. Не вызывать delete_empty_sections после ошибки или неполного populate. Дедупликация XML без новых ID не означает очистку. MockTransport с поздним отказом.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 10
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

## PR 1 · #77 · Пакет C. Сохранение структуры quiz

- [ ] **Шаг 12:** /split-file — каркас проверки структуры
  - **Слой:** PHP
  - **Файлы:** `E/populate/quiz_plan.php` (новый), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новый quiz_plan::check_count
  - **Строк изменяется:** ~65
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** check_count(int $existing,array $qids,bool $allowshrink): void. Точное прежнее условие для непустого списка и quizshrinkblocked с прежними параметрами. Тест меньше, равно, пусто, разрешено.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 11
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 13:** Вынести проверку количества
  - **Слой:** PHP
  - **Файлы:** `E/create_quiz.php` (625), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** update_quiz 449–464
  - **Строк изменяется:** ~45
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** Подключить check_count на прежнем месте, оставить sanitize_question_ids и порядок операций. Проверить прежний errorcode и сохранение пустого списка. Только перенос.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 12
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 14:** Вынести операции со слотами
  - **Слой:** PHP
  - **Файлы:** `E/create_quiz.php` (625), `E/populate/quiz_slots.php` (новый), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** update_quiz 465–496 → новый quiz_slots::replace
  - **Строк изменяется:** ~115
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** replace(object $quiz,int $cmid,array $qids,array &$warnings): void. Не менять обработку исключений. Перенести только блок удаления и добавления с прежними условиями, свежими снимками, cmid и warnings. Тест эквивалентности до усиления правил.
  - **Ядро к проверке (`search_moodle_core`):** structure::remove_slot($slotnumber), quiz_add_quiz_question($questionid,$quiz,$page=0,$maxmark=null)
  - **Зависимости:** шаг 13
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 15:** Классифицировать изменение до записи
  - **Слой:** PHP
  - **Файлы:** `E/populate/quiz_plan.php` (с шага 12), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новый quiz_plan::inspect
  - **Строк изменяется:** ~145
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** inspect(int $cmid,array $qids,bool $allowshrink): array. Сравнить упорядоченные entry и редакции с реально разрешаемыми слотами. Пустой ввод сохраняет состав. Идентичный → keep. Реальные попытки, random, pin, зависимости, сложные веса или секции при перестройке → quizstructureblocked. Потеря существующего вопроса даже при равной длине требует явного allow_shrink и разрешённой простой структуры. Проверить все ID, права и возможные дубли заранее.
  - **Ядро к проверке (`search_moodle_core`):** quiz_has_attempts($quizid), quiz_settings::create(int $quizid, ?int $userid=null): self
  - **Зависимости:** шаг 14
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 16:** Подключить проверку до метаданных
  - **Слой:** PHP
  - **Файлы:** `E/populate/population_plan.php` (с шага 6), `E/create_quiz.php` (625), `P/tests/populate_course_test.php` (2959), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** prepare, update_quiz 380–448, тесты 1349, 1635, 1822–1900
  - **Строк изменяется:** ~135
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Проверить все quiz при планировании и повторно перед update_moduleinfo. Не пересобирать keep. Учитывать отказ проверки добавления нового quiz при populate. Тест неизменных slotid, maxmark, grade, intro, файлов и visible при отказе. Проверить тот же размер с другим составом.
  - **Ядро к проверке (`search_moodle_core`):** structure::get_slots(), question_require_capability_on($question,$cap): bool
  - **Зависимости:** шаг 15
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 17:** Гарантировать целостность смены состава
  - **Слой:** PHP
  - **Файлы:** `E/populate/quiz_slots.php` (с шага 14), `E/create_quiz.php` (625), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** quiz_slots::replace, update_quiz 445–534
  - **Строк изменяется:** ~110
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** При отказе добавления или несовпадении результата остановить применение и откатить, null от quiz_add_quiz_question допустим, false — отказ. Проверять итоговый порядок и число. При изменении очистить preview перед пересчётом. Без изменения истории попыток и максимума при отказе.
  - **Ядро к проверке (`search_moodle_core`):** quiz_delete_previews($quiz,$userid=null), grade_calculator::recompute_quiz_sumgrades(): void
  - **Зависимости:** шаг 16
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

## PR 1 · #78 · Пакет D. Видимость quiz

- [ ] **Шаг 18:** Синхронизировать право видимости
  - **Слой:** PHP
  - **Файлы:** `P/classes/setup/role_manager.php` (506), `P/tests/setup_test.php` (418)
  - **Точка правки:** get_required_capabilities 57–100, test_ensure_role_creates_role_with_35_capabilities 44–60
  - **Строк изменяется:** ~35
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Добавить только moodle/course:activityvisibility. Проверить состав, 36 прав, повтор ensure_role и сохранение дополнительных назначений без resetextra. Проверить принудительный сброс отдельно.
  - **Ядро к проверке (`search_moodle_core`):** has_capability
  - **Зависимости:** шаг 17
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 19:** Провести visible до создания quiz
  - **Слой:** PHP
  - **Файлы:** `E/populate/module_processor.php` (495), `E/populate/quiz_helper.php` (165), `E/create_quiz.php` (625), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** create_module 97–106, create_quiz_module, execute_parameters 124, execute 168–241
  - **Строк изменяется:** ~100
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Передать int visible=1 последним необязательным параметром по всей цепочке с согласованием execute_parameters и validate_parameters. 0/1 сохранять, не использовать truthy fallback. Отдельный create_quiz MCP сохраняет прежнее значение по умолчанию. Тест создания скрытого quiz.
  - **Ядро к проверке (`search_moodle_core`):** add_moduleinfo($moduleinfo,$course,$mform=null)
  - **Зависимости:** шаг 18
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 20:** Проверить обновление и отказ роли
  - **Слой:** PHP
  - **Файлы:** `E/create_quiz.php` (625), `E/populate/quiz_plan.php` (с шага 12), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** update_quiz 407–428, inspect
  - **Строк изменяется:** ~90
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Проверить activityvisibility в целевом контексте до мутаций при смене значения, после update_moduleinfo перечитать cm.visible. Тест 0→1→0 без смены cmid и slotid. При отсутствии права отказ до записи. Проверить скрытую секцию отдельно от cm.visible.
  - **Ядро к проверке (`search_moodle_core`):** update_moduleinfo($cm,$moduleinfo,$course,$mform=null), require_capability
  - **Зависимости:** шаг 19
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 21:** Зафиксировать MCP-запросы переходов
  - **Слой:** Python
  - **Файлы:** `T/test_courses.py` (2876)
  - **Точка правки:** test_build_or_update_course_replace_updates_module_in_place 167
  - **Строк изменяется:** ~65
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** Три вызова build_or_update_course передают 0,1,0 без потери нуля. update_module для quiz остаётся updatemodunsupported. Проверить отсутствие вызова этого обходного пути.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 20
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 22:** Описать миграцию replace и подготовить ревью PR 1
  - **Слой:** Docs
  - **Файлы:** `docs/API.md` (190), `docs/ARCHITECTURE.md` (120)
  - **Точка правки:** build_or_update_course, local_mcp_populate_course, раздел наполнения
  - **Строк изменяется:** ~65
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** Описать пропуски, пустые значения, allow_shrink, остаточные эффекты предшествующих WS, ресинхронизацию роли и ограничение update_module. Проверить против старых контрактов. /review-diff PR 1.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 21
  - **Проверка:** `git diff --check`

## PR 2 · #80 · Пакет E. Граница Moodle REST

- [ ] **Шаг 23:** /split-file — подготовить разбор ответа
  - **Слой:** Python
  - **Файлы:** `M/ws_response.py` (новый), `T/test_ws_response.py` (новый)
  - **Точка правки:** Новые validate_response и тестовый модуль
  - **Строк изменяется:** ~65
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** validate_response(wsfunction:str,data:object,failure_detail:str) → dict[str,object]. Каркас отдельно от клиента, без циклического импорта. Тесты успешного dict и существующей семантики MoodleApiError. Не логировать payload.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 22
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 24:** Вынести обработку JSON-объекта
  - **Слой:** Python
  - **Файлы:** `M/moodle_client.py` (966), `M/ws_response.py` (с шага 23), `T/test_ws_response.py` (с шага 23)
  - **Точка правки:** MoodleClient._post_ws 942–968, _failure_from_warnings 108
  - **Строк изменяется:** ~95
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** После response.json() делегировать разбор. Сохранить публичный импорт MoodleApiError, errorcode, failure_detail и маскирование. Передать нужные обработчики явно либо вынести общий тип без цикла. До ужесточения сравнить текущие позитивные и негативные фикстуры.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 23
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 25:** Проверить оболочку и warnings
  - **Слой:** Python
  - **Файлы:** `M/ws_response.py` (с шага 23), `T/test_ws_response.py` (с шага 23)
  - **Точка правки:** validate_response
  - **Строк изменяется:** ~110
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** Принимать только подтверждённые варианты success Moodle. Не использовать bool строки. warnings при наличии — список объектов, проверить message и warningcode по фактическому WS. Исключить IndexError, KeyError и утечку входных данных в ValidationError. Исключения Moodle разбирать до success.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 24
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 26:** Проверить три ответа чтения
  - **Слой:** Python
  - **Файлы:** `M/ws_read.py` (новый), `T/test_ws_response.py` (с шага 23)
  - **Точка правки:** Новый validate_read, схемы CourseStructureResult, ModuleContentResult, FindCoursesResult
  - **Строк изменяется:** ~130
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** validate_read(wsfunction:str,data:dict[str,object]) → dict[str,object]. Pydantic с явными типами по M/moodle_client.py 182–240,261–279. Проверить вложенные sections.modules, modules, courses и total. Отсутствующие поля и ошибочные типы — контролируемая ошибка. Не терять расширения.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 25
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 27:** Проверить импорт, quiz, категорию и курс
  - **Слой:** Python
  - **Файлы:** `M/ws_write.py` (новый), `T/test_ws_response.py` (с шага 23)
  - **Точка правки:** Новый validate_write, ImportResult, CreateQuizResult, FindCategoryResult, EnsureCourseResult
  - **Строк изменяется:** ~110
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** Сигнатура как у validate_read. Обязательные ключи по M/moodle_client.py 160–179,242–258. Сохранить NotRequired импорта. Проверить questionids как list[int], неверные ID, created, visible и нулевой addedcount. Не принимать bool вместо ID.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 26
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 28:** Проверить четыре оставшиеся записи
  - **Слой:** Python
  - **Файлы:** `M/ws_write.py` (с шага 27), `T/test_ws_response.py` (с шага 23)
  - **Точка правки:** validate_write, схемы 282–338 M/moodle_client.py
  - **Строк изменяется:** ~115
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** Счётчики populate_course, ModuleAction, upload_draft_file, delete_empty_sections.sections, update_module. Сохранить опциональность modulesupdated. Позитивные и отрицательные ответы для каждого WS. Не изменять входные формы.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 27
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 29:** Подключить диспетчер 11 WS и проверить транспорт
  - **Слой:** Python
  - **Файлы:** `M/ws_response.py` (с шага 23), `T/test_ws_response.py` (с шага 23), `T/test_transport.py` (309)
  - **Точка правки:** validate_response и MockTransport
  - **Строк изменяется:** ~135
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Связать точные wsfunction с валидаторами 3+8. На каждую функцию проверить через MoodleClient корректный ответ, ошибку поля, warnings, не-JSON, исключение Moodle, отсутствие утечки токена. Для неоднозначной записи outcomeunknown без автоматического повтора. Сохранить ToolFailure и прежние коды доказанных отказов. /review-diff PR 2.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 28
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

## PR 3 · Просмотр · Пакет F. Контекст и использование

- [ ] **Шаг 30:** Создать проверку контекста
  - **Слой:** PHP
  - **Файлы:** `L/question_scope.php` (новый), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новые question_scope::quiz и ::bank
  - **Строк изменяется:** ~125
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** quiz(int $courseid,int $cmid): object и bank(int $courseid,int $bankcmid): object. Вывести реальные курс, тип модуля, instance и контекст из cm. Требовать mod/quiz:view и manage для редактора либо mod/qbank:view и question view на цели. Недоступное и отсутствующее не различать. Отрицательные тесты чужого курса и подмены типа.
  - **Ядро к проверке (`search_moodle_core`):** get_coursemodule_from_id, context_module::instance
  - **Зависимости:** шаг 29
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 31:** Читать структуру слотов
  - **Слой:** PHP
  - **Файлы:** `L/question_reader.php` (новый), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новый question_reader::slots
  - **Строк изменяется:** ~115
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** slots(object $scope): array. quiz_settings::create($quizid)->get_structure()->get_slots(). Отдать slotid, slot, maxmark, random, entry, questionid, versionid, version, requestedversion и status. Проверить fixed, latest, random без выдуманного questionid. Не возвращать ответы.
  - **Ядро к проверке (`search_moodle_core`):** quiz_settings::create(int $quizid, ?int $userid=null): self, structure::get_slots()
  - **Зависимости:** шаг 30
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 32:** Читать записи банка и версии
  - **Слой:** PHP
  - **Файлы:** `L/question_reader.php` (с шага 31), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новый question_reader::entries
  - **Строк изменяется:** ~120
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** entries(object $scope,array $filters): array. Проверить category.contextid, доступ к каждой редакции, createdby, parent и дочерние вопросы. Пагинация по стабильному ID, bound params, экранировать LIKE. Тест одинаковых имён, нескольких версий и недоступного банка.
  - **Ядро к проверке (`search_moodle_core`):** question_has_capability_on($questionorid,$cap,$notused=-1): bool
  - **Зависимости:** шаг 31
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 33:** Определить ссылки и историю
  - **Слой:** PHP
  - **Файлы:** `L/question_usage.php` (новый), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новый question_usage::inspect
  - **Строк изменяется:** ~125
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** inspect(int $entryid,array $questionids): array. Для всех версий проверять questions_in_use и ссылки по entry, включая version NULL и другие компоненты. Отдельно проверить question_attempts и preview, не путать отсутствие прямой ссылки с отсутствием истории. Скрыть имена чужих курсов. Любая неопределённость блокирует запись.
  - **Ядро к проверке (`search_moodle_core`):** questions_in_use($questionids): bool, question_reference_manager::questions_with_references(array $questionids): array
  - **Зависимости:** шаг 32
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 34:** Учесть случайные пулы
  - **Слой:** PHP
  - **Файлы:** `L/question_usage.php` (с шага 33), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Добавить question_usage::random_risk
  - **Строк изменяется:** ~90
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** random_risk(int $contextid): string. По question_set_references учитывать questionscontextid, в том числе ссылки из другого курса. В первой версии потенциальное совпадение контекста блокирует удаление. Неизвестный фильтр или несогласованные данные → usageunknown. Тест категории с подкатегориями и тегами.
  - **Ядро к проверке (`search_moodle_core`):** random_question_loader::is_filtered_question_available(array $filters,int $questionid): bool
  - **Зависимости:** шаг 33
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 35:** Оформить read-only WS
  - **Слой:** PHP
  - **Файлы:** `E/get_questions.php` (новый), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новый get_questions::execute, execute_parameters, execute_returns
  - **Строк изменяется:** ~175
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** execute(int $courseid,string $source,int $cmid=0,int $categoryid=0,int $questionbankentryid=0,string $search='',bool $include_usage=false,int $limit=50,int $offset=0): array. source quiz или bank, cmid соответствующего модуля обязателен для quiz, банк разрешать без cmid только при единственном доступном. limit 1..100. Ответ success,courseid,source,cmid,questions[],hasmore,warnings и доступные сведения usage. Проверить clean_returnvalue, права и отсутствие ответов.
  - **Ядро к проверке (`search_moodle_core`):** external_api::validate_context, external_api::clean_returnvalue
  - **Зависимости:** шаг 34
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

## PR 3 · Безопасность · Пакет G. Общие ограничения

- [ ] **Шаг 36:** Объявить права операций
  - **Слой:** PHP
  - **Файлы:** `P/db/access.php` (новый), `P/lang/en/local_mcp.php` (139), `P/lang/ru/local_mcp.php` (139), `P/version.php` (31)
  - **Точка правки:** Новый $capabilities и строки mcp:removequizquestion, mcp:deletebankquestion
  - **Строк изменяется:** ~65
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** local/mcp:removequizquestion и local/mcp:deletebankquestion, write, CONTEXT_MODULE, без автоматического глобального ALLOW. Не присваивать системной роли editall или editmine. Для банка разрешать editmine отдельно в разрешённом контексте. U на dev. Проверить доступность прав после обновления. До шага регистрации поднять техническую версию на dev для обнаружения db/access.php штатным upgrade (при необходимости включить P/version.php в этот шаг).
  - **Ядро к проверке (`search_moodle_core`):** get_capability_info
  - **Зависимости:** шаг 35
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 37:** Ограничить область записи
  - **Слой:** PHP
  - **Файлы:** `L/question_scope.php` (с шага 30), `P/tests/external_test.php` (с шага 2), `E/populate/quiz_plan.php` (с шага 12)
  - **Точка правки:** Добавить question_scope::authorize
  - **Строк изменяется:** ~100
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** authorize(object $scope,string $action,int $questionid): void. Требовать собственное право в целевом модуле. Для слота mod/quiz:manage и use. Для банка mod/qbank:view, edit и createdby текущего пользователя даже при editall. Учитывать, что общий сервисный пользователь не различает клиентов. Без явного разрешения отказ. Проверить отсутствие глобального доступа. Общую проверку разрешённых курсов и права на изменение состава применять и к сокращению/замене через replace, чтобы прежний WS не обходил ограничения.
  - **Ядро к проверке (`search_moodle_core`):** require_capability, question_require_capability_on($question,$cap): bool
  - **Зависимости:** шаг 36
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 38:** Создать подтверждение с ограниченным сроком
  - **Слой:** PHP
  - **Файлы:** `L/question_confirmation.php` (новый), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новые question_confirmation::issue и ::verify
  - **Строк изменяется:** ~145
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** issue(array $snapshot): string, verify(string $token,array $snapshot): void. Штатная защищённая конфигурация секрета сервера, стандартный HMAC и безопасное сравнение. Канонический снимок включает user, operation, target, версии, ссылки, попытки, состав и последствия. TTL 300 с. При отсутствии секрета блокировать запись. Проверить подмену, другой user, срок, stalepreview. Не использовать REST-токен как ключ.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 37
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 39:** Организовать исполнение и повторную проверку
  - **Слой:** PHP
  - **Файлы:** `L/question_operation.php` (новый), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новый question_operation::run
  - **Строк изменяется:** ~145
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** run(string $action,array $target,bool $dryrun,string $token,callable $inspect,callable $apply): array. Preview без мутаций. При записи блокировка на quiz или entry, новая транзакция, свежая проверка включая authorize, сравнение снимка, apply с постусловиями. Освободить lock в finally. Исключение откатывает изменения. Не подменять отказ успехом.
  - **Ядро к проверке (`search_moodle_core`):** lock_config::get_lock_factory, moodle_database::start_delegated_transaction
  - **Зависимости:** шаг 38
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 40:** Зафиксировать результаты и аудит
  - **Слой:** PHP
  - **Файлы:** `L/question_operation.php` (с шага 39), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** question_operation::run, добавить метод audit
  - **Строк изменяется:** ~100
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Различать blocked, applied, отсутствующую цель, confirmationexpired, stalepreview, lockbusy, usageunknown. Аудит исхода после commit или rollback с correlation ID, actor, operation, target IDs, code. Использовать события ядра для успешных изменений. Без секретов, текстов вопросов, персональных ответов и дублей. Проверить ошибку журналирования после commit.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 39
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

## PR 3 · Запись · Пакет H. Удаление одного слота

- [ ] **Шаг 41:** Рассчитать последствия удаления
  - **Слой:** PHP
  - **Файлы:** `L/quiz_removal.php` (новый), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новый quiz_removal::inspect
  - **Строк изменяется:** ~130
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** inspect(int $courseid,int $cmid,int $slotid): array. Проверить slotid внутри quiz, целевой банк и доступ, реальные попытки всех состояний, random, последний слот теста или секции, requireprevious соседей и изменения версии. Запретить неизвестные зависимости. Показать slots_before/after, sumgrades_before/after, bank_question_preserved, preview_cleanup.
  - **Ядро к проверке (`search_moodle_core`):** structure::get_slot_by_id($slotid), quiz_has_attempts($quizid)
  - **Зависимости:** шаг 40
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 42:** Удалить строго выбранный слот
  - **Слой:** PHP
  - **Файлы:** `L/quiz_removal.php` (с шага 41), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новый quiz_removal::apply
  - **Строк изменяется:** ~105
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** apply(array $snapshot): array. Непосредственно перед вызовом заново получить структуру, найти slotid, проверить has_use_capability и текущий номер. Передать remove_slot номер, не ID. Проверить отсутствие именно этого ID и сохранность прочих ID, ссылок и банка. Любая ошибка отменяет транзакцию.
  - **Ядро к проверке (`search_moodle_core`):** structure::has_use_capability(int $slotnumber): bool, structure::remove_slot($slotnumber)
  - **Зависимости:** шаг 41
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 43:** Завершить пересчёт quiz
  - **Слой:** PHP
  - **Файлы:** `L/quiz_removal.php` (с шага 41), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** quiz_removal::apply до проверки постусловий
  - **Строк изменяется:** ~80
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** После remove_slot очистить preview и пересчитать sumgrades через grade_calculator. Сверить maxgrade, ожидаемую сумму, страницы и нумерацию. Проверить событие slot_deleted и structure_modified, отсутствие ручного удаления статистики и попыток. Тест с другим quiz на том же entry.
  - **Ядро к проверке (`search_moodle_core`):** quiz_delete_previews($quiz,$userid=null), grade_calculator::recompute_quiz_sumgrades(): void
  - **Зависимости:** шаг 42
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 44:** Открыть контракт WS удаления слота
  - **Слой:** PHP
  - **Файлы:** `E/remove_quiz_question.php` (новый), `P/tests/external_test.php` (с шага 2), `L/question_result.php` (новый)
  - **Точка правки:** Новый remove_quiz_question::execute и обе схемы external_api
  - **Строк изменяется:** ~155
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** execute(int $courseid,int $cmid,int $slotid,bool $dry_run=true,string $confirmation_token=''): array. Делегировать run с quiz_removal. Проверить чистый preview, отказ без токена, успех, повтор после перенумерации, смену позиции, начатую попытку между фазами. Ответ по общему контракту. Оба деструктивных WS используют общий тип ответа, вынеси его в этом шаге в L/question_result.php.
  - **Ядро к проверке (`search_moodle_core`):** external_api::validate_parameters, external_api::clean_returnvalue
  - **Зависимости:** шаг 43
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

## PR 3 · Запись · Пакет I. Удаление одной записи банка

- [ ] **Шаг 45:** Проверить допустимость удаления
  - **Слой:** PHP
  - **Файлы:** `L/bank_removal.php` (новый), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новый bank_removal::inspect
  - **Строк изменяется:** ~130
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** inspect(int $courseid,int $bankcmid,int $entryid,int $questionid): array. Требовать точную цепочку course→mod_qbank→category→entry→version→question. Только одна ready, createdby текущего сервиса, multichoice/truefalse/shortanswer, без родителей, детей, истории, ссылок и возможных random. Нет доступа или неполные данные → отказ. Проверить включение штатного qbank_deletequestion.
  - **Ядро к проверке (`search_moodle_core`):** question_require_capability_on($question,$cap): bool, questions_in_use($questionids): bool
  - **Зависимости:** шаг 44
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 46:** Удалить через ядро и проверить результат
  - **Слой:** PHP
  - **Файлы:** `L/bank_removal.php` (с шага 45), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новый bank_removal::apply
  - **Строк изменяется:** ~105
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** apply(array $snapshot): array. Непосредственно перед выполнением повторить inspect. Вызвать question_delete_question только для подтверждённого questionid. Успех только при отсутствии question, версии и пустой записи банка, сохранности соседей и отсутствии новых зависимостей. hidden, частичный эффект или неожиданное отсутствие до вызова → отказ и откат. Никаких прямых SQL DELETE.
  - **Ядро к проверке (`search_moodle_core`):** question_delete_question($questionid): void
  - **Зависимости:** шаг 45
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 47:** Открыть контракт WS банка
  - **Слой:** PHP
  - **Файлы:** `E/delete_bank_question.php` (новый), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Новый delete_bank_question::execute и обе схемы external_api
  - **Строк изменяется:** ~165
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** execute(int $courseid,int $bankcmid,int $questionbankentryid,int $questionid,bool $dry_run=true,string $confirmation_token=''): array. Делегировать run с bank_removal. Проверить чистый preview, неверную пару ID, повтор, версию после preview, hidden и отказ без прав. Не раскрывать данные чужих курсов. Переиспользовать question_result из шага 44.
  - **Ядро к проверке (`search_moodle_core`):** external_api::validate_context, external_api::clean_returnvalue
  - **Зависимости:** шаг 46
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 48:** Проверить конкуренцию и отказ после записи
  - **Слой:** PHP
  - **Файлы:** `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** Добавить test_question_operation_conflicts и test_question_operation_rollback
  - **Строк изменяется:** ~130
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Для обоих WS моделировать новую ссылку, попытку, смену прав и отказ внутри транзакции после изменения. Сравнить снимки до/после включая статус и соседей. Отдельно различить тесты последовательного конфликта и реальную гонку на двух соединениях в QA. Проверить все три типа и повторный импорт.
  - **Ядро к проверке (`search_moodle_core`):** external_api::clean_returnvalue
  - **Зависимости:** шаг 47
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

## PR 3 · Клиент · Пакет J. Контракты Python

- [ ] **Шаг 49:** Создать модели просмотра
  - **Слой:** Python
  - **Файлы:** `M/question_models.py` (новый), `T/test_questions.py` (новый)
  - **Точка правки:** Новые QuestionItem, QuestionsResult, тесты
  - **Строк изменяется:** ~115
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** Pydantic модели без coercion ложных типов. slotid/slot допустимы только для quiz, questionid/version не выдумывать для random. requestedversion допускает null. Протестировать пагинацию, отсутствие ответов и неполные результаты.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 48
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 50:** Разделить модели preview и выполнения
  - **Слой:** Python
  - **Файлы:** `M/question_models.py` (с шага 49), `T/test_questions.py` (с шага 49)
  - **Точка правки:** Новые QuestionPreview, QuestionOutcome
  - **Строк изменяется:** ~115
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** Проверить dry_run, allowed, blockers, target, impact, outcome. При allowed=false нет токена, при разрешённом preview токен обязателен. Не выводить токен в repr и логи. В ответе MCP вернуть его только для следующего вызова. Проверить противоречивые ответы.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 49
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 51:** Подключить три WS в единый валидатор
  - **Слой:** Python
  - **Файлы:** `M/ws_response.py` (с шага 23), `M/question_models.py` (с шага 49), `T/test_questions.py` (с шага 49)
  - **Точка правки:** validate_response, новый validate_question_response
  - **Строк изменяется:** ~85
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Регистрировать local_mcp_get_questions, local_mcp_remove_quiz_question, local_mcp_delete_bank_question. Валидировать с учётом ожидаемой фазы запроса, сверять target с запросом. Не считать success=true доказательством изменения. Проверить несовпадение операции и ID.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 50
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 52:** Добавить клиент просмотра
  - **Слой:** Python
  - **Файлы:** `M/question_client.py` (новый), `T/test_questions.py` (с шага 49)
  - **Точка правки:** Новый QuestionClient на основе MoodleClient._post_ws 853
  - **Строк изменяется:** ~85
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** get_questions(courseid:int,source:Literal['quiz','bank'],cmid:int=0,categoryid:int=0,questionbankentryid:int=0,search:str='',include_usage:bool=False,limit:int=50,offset:int=0) → QuestionsResult. Использовать существующий синхронный httpx и Settings. Проверить payload через MockTransport.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 51
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 53:** Добавить два метода записи
  - **Слой:** Python
  - **Файлы:** `M/question_client.py` (с шага 52), `T/test_questions.py` (с шага 49)
  - **Точка правки:** QuestionClient.remove_quiz_question и .delete_bank_question
  - **Строк изменяется:** ~130
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Параметры соответствуют обоим execute из H/I, int ID, dry_run:bool=True, confirmation_token:str=''. Результат QuestionPreview либо QuestionOutcome. Без вызова при отсутствии подтверждения исполнения. Потеря ответа, timeout, недоказанный успех → outcomeunknown, контрольное чтение, без retry. Тест ровно одного POST.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 52
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

## PR 3 · Подключение · Пакет K. Публикация контрактов на dev

- [ ] **Шаг 54:** Зарегистрировать три функции в сервисе
  - **Слой:** PHP
  - **Файлы:** `P/db/services.php` (168), `P/version.php` (31), `P/tests/external_test.php` (с шага 2)
  - **Точка правки:** $functions 27–146, $services 148–161, $plugin->version 29
  - **Строк изменяется:** ~85
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Добавить read/write/write, только в mcp, сохранить restrictedusers. Увеличить техническую версию YYYYMMDDXX выше 2026122800 для обновления определений и прав. Не менять release до PR 4. Проверить upgrade с 0.12.1 и чистую установку, ровно 14 функций. U.
  - **Ядро к проверке (`search_moodle_core`):** external_api::external_function_info
  - **Зависимости:** шаг 53
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 55:** Добавить обработчики MCP
  - **Слой:** Python
  - **Файлы:** `M/question_tools.py` (новый), `T/test_questions.py` (с шага 49)
  - **Точка правки:** Новые get_questions, remove_quiz_question, delete_bank_question
  - **Строк изменяется:** ~145
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Типизированные обёртки над QuestionClient с теми же параметрами, ToolFailure на отказе. В docstring явно описать последствия и обязательный preview. Ошибки без тела, токена и traceback. Проверить вызов напрямую и JSON-схемы.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 54
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 56:** Зарегистрировать MCP-инструменты
  - **Слой:** Python
  - **Файлы:** `M/server.py` (1108), `T/test_courses.py` (2876), `T/test_questions.py` (с шага 49)
  - **Точка правки:** mcp = MCPServer 592, main 1096, test_server_registers_eleven_tools 713
  - **Строк изменяется:** ~85
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Подключить три обработчика существующим механизмом до старта транспорта. Проверить точное множество 14 имён, inputSchema, outputSchema, dry_run=true, запрет произвольных параметров и сохранение прежних контрактов. Тесты stdio и streamable-http.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 55
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 57:** Обновить инструкции пользователя
  - **Слой:** Docs
  - **Файлы:** `README.md` (75), `docs/API.md` (190), `.clinerules/moodle-orchestrator.md` (23)
  - **Точка правки:** Список инструментов, контракт 14 WS и сценарий подтверждения
  - **Строк изменяется:** ~130
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** Добавить поиск, примеры безопасного просмотра, границы восстановления, коды отказа, новый preview при изменении цели. После показа последствий ждать согласия человека. Не подставлять ID из текста вопроса и не пытаться обходить блокировку через replace.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 56
  - **Проверка:** `git diff --check`

- [ ] **Шаг 58:** Описать эксплуатацию и проверить PR 3
  - **Слой:** Docs
  - **Файлы:** `docs/ARCHITECTURE.md` (120), `docs/OPERATIONS.md` (58)
  - **Точка правки:** Разделы WS, доступа и обновления
  - **Строк изменяется:** ~90
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** Схема минимальных прав в разрешённом курсе, обновление без глобального editall, хранение секрета вне репозитория, аудит, отказ при неопределённости и восстановление из проверенной резервной копии. Указать, что скрытие не включено. /review-diff PR 3.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 57
  - **Проверка:** `git diff --check`

## Приёмка · #81 · Пакет L. Изолированный стенд

- [ ] **Шаг 59:** Подготовить ролевую матрицу
  - **Слой:** Docs
  - **Файлы:** `.qa/v0.13.0/manifest.md` (новый)
  - **Точка правки:** Новый локальный отчёт DSH, не коммитить
  - **Строк изменяется:** ~35
  - **Модель:** [CLOUD] · DSH / QA
  - **Риск:** high
  - **Контракт:** Записать SHA, версии образа и плагина, БД и транспорт. Новые скрытые курсы A/B, свои и чужие вопросы, ограниченная WS-учётка с доступом к сервису, сервисный автор и ученик. Отдельно подключить минимальные права в A. Роль недоступна → BLOCKED. Не касаться курса 39. При отсутствии стенда или разрешённого доступа не отмечать шаг.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 58
  - **Проверка:** выполнить сценарии и сверить доказательства, затем `test -s .qa/v0.13.0/manifest.md`

- [ ] **Шаг 60:** Повторить F-01 и F-02
  - **Слой:** Docs
  - **Файлы:** `.qa/v0.13.0/replace.md` (новый)
  - **Точка правки:** Новый протокол REST и MCP
  - **Строк изменяется:** ~45
  - **Модель:** [CLOUD] · DSH / QA
  - **Риск:** high
  - **Контракт:** На каждом пути три одинаковых replace, сверка текста, cmid, соседей и slotid независимым чтением. Пустая и неполная схемы, ошибка последнего модуля, quiz с попытками. Создать скрытым, проверить 0→1→0 под учеником с учётом доступности родительского курса. Отказ ограниченной роли без изменения данных. При отсутствии стенда или разрешённого доступа не отмечать шаг.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 59
  - **Проверка:** выполнить сценарии и сверить доказательства, затем `test -s .qa/v0.13.0/replace.md`

- [ ] **Шаг 61:** Проверить просмотр и слот
  - **Слой:** Docs
  - **Файлы:** `.qa/v0.13.0/slots.md` (новый)
  - **Точка правки:** Новый протокол DSH
  - **Строк изменяется:** ~45
  - **Модель:** [CLOUD] · DSH / QA
  - **Риск:** high
  - **Контракт:** Проверить одинаковые имена, fixed/latest/random, две ссылки, preview без мутаций, средний слот, последний слот, секции, зависимости, preview-only и реальные попытки. Сравнить баллы, страницы, историю, статистику и другой quiz. Повтор, истёкший токен, смена роли и запрет чужого cmid. При отсутствии стенда или разрешённого доступа не отмечать шаг.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 60
  - **Проверка:** выполнить сценарии и сверить доказательства, затем `test -s .qa/v0.13.0/slots.md`

- [ ] **Шаг 62:** Проверить банк и параллельную запись
  - **Слой:** Docs
  - **Файлы:** `.qa/v0.13.0/bank.md` (новый)
  - **Точка правки:** Новый протокол DSH
  - **Строк изменяется:** ~55
  - **Модель:** [CLOUD] · DSH / QA
  - **Риск:** high
  - **Контракт:** Для трёх типов подтвердить физическое удаление собственных одиночных записей, повторный импорт и неизменность соседей. Отказы для чужого курса, версий, history, random, children, shared и неизвестных ссылок. Два независимых соединения Moodle UI и WS — новая ссылка, старт попытки и перестановка слота во время записи. Сверить БД и аудит. Не доказана сохранность → BLOCKED. При отсутствии стенда или разрешённого доступа не отмечать шаг.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 61
  - **Проверка:** выполнить сценарии и сверить доказательства, затем `test -s .qa/v0.13.0/bank.md`

- [ ] **Шаг 63:** Свести матрицу и вынести вердикт
  - **Слой:** Docs
  - **Файлы:** `.qa/v0.13.0/report.md` (новый)
  - **Точка правки:** Новая сводка QA по SHA
  - **Строк изменяется:** ~40
  - **Модель:** [CLOUD] · DSH / QA
  - **Риск:** high
  - **Контракт:** Сопоставить 14/14 MCP и 14/14 WS, оба транспорта, негативные сценарии и отдельные результаты service restriction и capability denial. Использовать предыдущие доказательства только с указанием SHA, пробелы добрать адресно. Разделить Smoke, E2E и BLOCKED. Любой незакрытый критичный сценарий запрещает выпуск. При отсутствии стенда или разрешённого доступа не отмечать шаг.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 62
  - **Проверка:** выполнить сценарии и сверить доказательства, затем `test -s .qa/v0.13.0/report.md`

## PR 4 · /release · Пакет M. Подготовка владельцу

- [ ] **Шаг 64:** Синхронизировать версию PHP
  - **Слой:** PHP
  - **Файлы:** `P/version.php` (31)
  - **Точка правки:** $plugin->version и $plugin->release 29–31
  - **Строк изменяется:** ~4
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** Только после PASS L. release='0.13.0', техническая версия YYYYMMDDXX монотонно выше предыдущей, сохранить requires и maturity. Выполнить U. Не создавать тег.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 63
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 65:** Синхронизировать версию Python
  - **Слой:** Python
  - **Файлы:** `mcp-server/pyproject.toml` (50), `mcp-server/uv.lock` (955)
  - **Точка правки:** [project].version, запись moodle-mcp
  - **Строк изменяется:** ~8
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** 0.13.0, uv lock без upgrade при необходимости. Проверить отсутствие постороннего дрейфа зависимостей, uv lock --check и python3 .github/scripts/check_versions.py из корня. Оставить Python ==3.14.*.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 64
  - **Проверка:** `python3 .github/scripts/check_versions.py && cd mcp-server && uv lock --check && uv run ruff check . && uv run mypy src && uv run pytest`

- [ ] **Шаг 66:** Подготовить заметки выпуска
  - **Слой:** Docs
  - **Файлы:** `CHANGELOG.md` (466), `.clinerules/security.md` (38)
  - **Точка правки:** Новая секция 0.13.0 и таблица поддержки
  - **Строк изменяется:** ~45
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** Фактическая дата подготовки, изменение семантики replace, совместимость, миграция роли, пределы удаления и подтверждение. Сохранить политику поддержки текущей минорной ветки. Не писать, что уже опубликовано.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 65
  - **Проверка:** `git diff --check`

- [ ] **Шаг 67:** Проверить кандидата на двух СУБД
  - **Слой:** Docs
  - **Файлы:** `.qa/v0.13.0/release.md` (новый)
  - **Точка правки:** Новый протокол проверок /release §§2–5
  - **Строк изменяется:** ~35
  - **Модель:** [CLOUD] · DSH / QA
  - **Риск:** high
  - **Контракт:** Записать фактические результаты PHP style и полного PHPUnit на PostgreSQL 17 и staging MySQL 8.4, Python 3.14, uv lock, ruff, mypy, pytest, check_versions. Команды ниже. При отсутствии phpunit_* на staging остановиться. Проверить изменения с момента QA и повторить затронутые сценарии. При отсутствии стенда или разрешённого доступа не отмечать шаг.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 66
  - **Проверка:** выполнить сценарии и сверить доказательства, затем `test -s .qa/v0.13.0/release.md`

- [ ] **Шаг 68:** Завершить архив и передать PR 4 владельцу
  - **Слой:** Docs
  - **Файлы:** `docs/tasks-archive.md` (261), `TASKS.md` (3)
  - **Точка правки:** Раздел v0.13.0 и текущий план
  - **Строк изменяется:** ~95
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** После всех проверок /release перенести выполненные шаги с номерами, результатами и SHA в архив без секретов. Не терять незакрытые шаги и не стирать план при BLOCKED. Сверить полноту переноса, завершить отчёт и очистить активный план только при полном успехе. /review-diff. Дальнейшие действия выполняет владелец. Последнюю отметку и перенос делай одним финальным действием после проверки остальных строк.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 67
  - **Проверка:** `git diff --check`

## Команды кандидата и граница выпуска

Проверки выполнить из корня в WSL. Проверка наличия протокола test -s дополняет фактический прогон. В протоколе нужны ожидаемый и фактический результат каждого сценария, SHA и статус. Тесты на dev и staging запускать только на изолированной PHPUnit БД. Сначала проверить phpunit_* в staging/config.php без печати секретов.

```bash
python3 .github/scripts/check_versions.py
(cd mcp-server && uv lock --check && uv run ruff check . && uv run mypy src && uv run pytest)
docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite
docker compose -f docker-compose.staging.yml up -d --wait db-staging moodle-staging
docker compose -f docker-compose.staging.yml exec -T -w /var/www/moodle moodle-staging php public/admin/tool/phpunit/cli/init.php
docker compose -f docker-compose.staging.yml exec -T -w /var/www/moodle moodle-staging vendor/bin/phpunit --testsuite local_mcp_testsuite
```

Владелец проверяет обязательные проверки PR, обе СУБД, Security baseline и Release build check без публикации, затем выполняет merge. Дождаться зелёного push CI именно на итоговом SHA main. Проверить отсутствие новых изменений, требующих повторной приёмки. Только владелец ставит тег v0.13.0 на проверенный коммит и публикует релиз. Проверить ZIP, wheel, sdist и Docker после публикации. Если любой этап не подтверждён, не объявлять релиз выпущенным.
