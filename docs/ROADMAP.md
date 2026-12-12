# Дорожная карта `moodle-mcp` (срез от 12.12.2026)

## Текущий статус (`v0.4.1` + Staging MySQL 8.4)
- **Стек:** Moodle 5.1.10 (`local_mcp`, 10 PHP WS-функций) + детерминированный Python MCP-сервер (10 инструментов, без внешней LLM внутри сервера).
- **Документация и правила:** проведён аудит `README.md`, `AGENTS.md`, `docs/ARCHITECTURE.md` и `.clinerules/*`; зафиксированы требования под прод на **MySQL 8 (8.4+)**.
- **Предпрод-контур (`http://localhost:8081`):** развёрнут `docker-compose.staging.yml` на **MySQL 8.4.13** (`STRICT_TRANS_TABLES`, `ONLY_FULL_GROUP_BY`, `utf8mb4_unicode_ci`), `DEBUG_NONE`, прод-лимиты PHP (`post_max_size=25M`), сервисный пользователь `mcp_service` (роль `Manager`, локаль `ru`).
- **E2E на предпроде:** пройдены 6 сценариев и smoke-тест транспорта; заведены Issues **#18–#23**.

## Этап 1. Патч-релиз `v0.4.2` — стабилизация и MySQL 8.4
- **#18 (critical):** защита системных/неподдерживаемых модулей (`mod_qbank`, `mod_forum`) от удаления при `mode="replace"` в `populate_course.php`; устранение дублирования именованных секций.
- **#19 (high):** переиспользование существующей категории вопросов при повторном `import_quiz_xml`.
- **#20 (high):** регистронезависимый поиск категорий курсов в `find_or_create_category.php` (`utf8mb4_unicode_ci`).
- **#21 (medium):** сохранение вопросов `quiz` и корректное имя `label` при `mode="replace"`.
- **#22 (low):** корректный расчёт/описание `char_count_estimate` для `mod_resource`.
- **#23 (low):** явная диагностика HTTP `301`/`302`/`303` и `403` в `moodle_client.py`.

## Этап 2. Релиз `v0.5.0` — сетевой MCP-сервер и новые модули
- **Сетевой транспорт:** поддержка `streamable-http` для удалённого подключения клиентов к единому экземпляру `moodle-mcp`; сетевая передача файлов в `upload_course_resource` без зависимости от локального `file_path` (с защитой от Path Traversal).
- **Новые модули и видимость:** `mod_url`, `mod_assign`, управление параметром `visible` у модулей и секций.
- **Техдолг:** перенос категории курса в `ensure_course.php`, аудит прав в `upload_draft_file.php` под не-админом, закрытие Issue #6.
