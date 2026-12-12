# Changelog

Все значимые изменения проекта документируются в этом файле.

## [v0.4.1] — 2026-12-12

Хотфикс-релиз, закрывающий #12–#17.

### Исправлено
- **Детерминированный конструктор тестов без LM Studio (#17):** `generate_quiz_xml` собирает Moodle XML детерминированно (`build_quiz_xml`), а `validate_quiz_xml` выполняет структурную и семантическую валидацию (связка `fraction` ↔ `feedback` у `truefalse`, отсутствие инвертированного feedback, CJK-иероглифы рядом с кириллицей/латиницей) — зависимость от LM Studio (`LMSTUDIO_URL`/`LMSTUDIO_MODEL`) удалена.
- **Сериализация `bool`-параметров WS (#14):** параметры `dryrun` (`cleanup_empty_sections`) и `remove_empty_sections` сериализуются в `1`/`0` для REST-вызова Moodle.
- **Автосоздание недостающих секций (#13):** при явном `sectionnum >= 1` в схеме `build_or_update_course` недостающие секции создаются автоматически (весь диапазон `range(1, max(1, sectionnum))`, т.к. `course_create_sections_if_missing()` вставляет секцию в конец и только затем перемещает).
- **`mode="replace"` и дублирование импорта (#12):** quiz-модуль больше не удаляется при `mode="replace"`; локале-зависимый `gradepass` снимается перед `update_moduleinfo()`; при дублировании импорта вопросы повторно привязываются к тесту; `warnings` из WS пробрасываются в ответы MCP-инструментов.
- **Чтение контента теста (#15):** сохраняются пробелы в названиях вопросов; варианты `truefalse` выводятся с маркером `[✓]` у правильного ответа.
- **Отсутствующие `cm_ids` (#16):** `get_course_materials` обрабатывает `cm_ids`, которых нет в курсе, через `warnings` без падения с `success=false`.

### Изменено
- PHP-плагин `local_mcp`: `$plugin->version = 2026121200`, `$plugin->release = '0.4.1'`.
- Python MCP-сервер: версия `0.4.1` (`pyproject.toml`, `moodle_mcp.__version__`).

## [v0.4.0] — 2026-12-11

### Добавлено
- Загрузка ресурса-файла (`upload_course_resource`): локальный файл (≤ 15 МБ) загружается в draft-зону пользователя (WS `local_mcp_upload_draft_file`) и создаёт/обновляет модуль `resource` (`display` 0..6).
- Поиск курсов (`find_courses`): поиск по подстроке `shortname`/`fullname` с фильтром по категории и лимитом 1..100.
- Очистка пустых секций (`cleanup_empty_sections`): удаление видимых секций без модулей (`dry_run=true` — только отчёт); флаг схемы `remove_empty_sections` в `build_or_update_course`.

### Изменено
- PHP-плагин `local_mcp`: `$plugin->version = 2026121106`, `$plugin->release = '0.4.0'`.