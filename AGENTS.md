# AGENTS.md — Moodle MCP (указатель)

Проект **Moodle MCP**: MCP-сервер + PHP-плагин `local_mcp` для **Moodle 5.3+**.

Единый источник правил — `.clinerules/db-and-workflow.md`: окружение §0.1, правила кода PHP/Python §1.1, совместимость БД §1, маршрутизация моделей §6–§8, изоляция трекера §12, структурная целостность §13, протокол `TASKS.md`/`NOTES.md` §15–§16.
Воркфлоу — `.clinerules/workflows/`: `/plan-tasks`, `/next-task`, `/fix-bug`, `/review-diff`, `/full-review`, `/split-file`, `/release`.
Проверенные факты об API Moodle 5.3 / MCP — `.clinerules/moodle-api-notes.md`.
Инструкция агента-оркестратора (HTML-режим `raw_html` / `content_format="html"`, литералы) — `.clinerules/moodle-orchestrator.md`.
Документация проекта — `README.md`, `docs/API.md` (контракты MCP/WS), `docs/ARCHITECTURE.md`, `docs/LOCAL_DEV.md` (локальная разработка), `docs/MCP_CLIENTS.md` (подключение клиентов), `docs/DEPLOYMENT.md` (production), `docs/OPERATIONS.md` (эксплуатация production).
