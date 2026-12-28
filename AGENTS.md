# AGENTS.md — Moodle MCP (указатель)

Проект **Moodle MCP**: MCP-сервер + PHP-плагин `local_mcp` для **Moodle 5.3+**.

Единый источник общих правил разработки — `.clinerules/db-and-workflow.md`: окружение §0.1, правила кода PHP/Python §1.1, совместимость БД §1, маршрутизация моделей §6–§8, изоляция трекера §12, структурная целостность §13, протокол `TASKS.md`/`NOTES.md` §15–§16.
**Обязательные security-инварианты** — `.clinerules/security.md`; их нужно читать и соблюдать при любой работе с кодом, конфигурацией, данными или аудите безопасности. При конфликте приоритет: security-инварианты → общие правила разработки → правила конкретного workflow → контракт текущей задачи (`TASKS.md`) → предпочтения пользователя, если они не ослабляют безопасность.
Воркфлоу — `.clinerules/workflows/`: `/plan-release`, `/plan-tasks`, `/next-task`, `/fix-bug`, `/review-diff`, `/full-review`, `/infrastructure-review`, `/split-file`, `/release`.
Проверенные факты об API Moodle 5.3 / MCP — `.clinerules/moodle-api-notes.md`.

## Переносимость между агентами
`.clinerules/workflows/` — описания процедур, а не гарантия наличия команд с такими именами. Если среда не поддерживает Cline slash commands, прочитай соответствующий файл workflow и выполни его шаги средствами текущей платформы; не пропускай требования только из-за отсутствия команды. Для отката используй доступный безопасный механизм платформы; Cline Checkpoint — лишь реализация для Cline.
Инструкция агента-оркестратора (HTML-режим `raw_html` / `content_format="html"`, литералы) — `.clinerules/moodle-orchestrator.md`.
Документация проекта — `README.md`, `docs/API.md` (контракты MCP/WS), `docs/ARCHITECTURE.md`, `docs/LOCAL_DEV.md` (локальная разработка), `docs/MCP_CLIENTS.md` (подключение клиентов), `docs/DEPLOYMENT.md` (production), `docs/OPERATIONS.md` (эксплуатация production).
