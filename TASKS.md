# Текущий план: Этап 1 релиза v0.5.0 — ЗАВЕРШЁН

> Все шаги (#31, #32, W2, W3, W5, W6) выполнены, проверены и заархивированы в `docs/tasks-archive.md`
> (запись от 2026-12-14). Гейты: dev (PostgreSQL 17) и staging (MySQL 8.4) — `OK (71 tests, 541 assertions)`.
> Подтверждённые факты об API перенесены в `.clinerules/moodle-api-notes.md` (§15).

## Открытые follow-up (вне Этапа 1)

- [ ] **Docs/Cloud (`/release`):** CHANGELOG v0.5.0 — отметить семантическое изменение WS-ответа
  `local_mcp_get_course_structure`: `char_count_estimate` для ресурсов `docx`/`pdf` теперь возвращает `0`
  (неизвестно), извлечение текста отложено до `local_mcp_get_module_content`.
- [ ] **Docs/Cloud:** ре-якорка `.clinerules/moodle-api-notes.md` — сейчас 137 строк при цели ≤ 120 (§8).
- [ ] **Docs/Cloud:** расширить `TARGET_PATHS` в `.tools/moodle-rag/indexer.py`
  (`public/lib/db/access.php`, `public/mod/book/**`) и пересобрать индекс RAG.
