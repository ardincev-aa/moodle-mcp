# Аудит инфраструктуры и поставки (CI/CD, Docker, deployment)

Проведи независимый аудит инфраструктуры Moodle MCP. Используй вместе с общими правилами из `AGENTS.md`, `.clinerules/db-and-workflow.md` и security-инвариантами `.clinerules/security.md`.

## Область
- `.github/workflows/` и `.github/dependabot.yml`;
- Dockerfile, docker-compose и связанные entrypoint/build scripts;
- release packaging, публикация артефактов и container images;
- deployment/runtime configuration из `docs/DEPLOYMENT.md`, `docs/OPERATIONS.md` и конфигурационных файлов;
- CI triggers, path filters, permissions, concurrency, environments, secrets и branch/tag release gates.

## Чек-лист

1. **GitHub Actions**
   - Минимальные permissions на уровне workflow/job; write permissions только в job, который действительно публикует.
   - Actions закреплены на полные commit SHA; версии обновляются через Dependabot или документированный процесс.
   - Path filters охватывают все build-critical исходники, скрипты, Docker и workflow-файлы; изменения инфраструктуры не обходят CI.
   - Release workflows не конкурируют за один asset/tag; публикация артефактов зависит от успешного CI gate.
   - Проверить concurrency/cancel-in-progress, branch/tag filters, fork/PR trust boundary и отсутствие утечки secrets в логах.
2. **Docker и runtime**
   - Проверить базовые образы, digest/version pinning, non-root user, минимальные пакеты, healthchecks, writable paths, exposed ports и secrets handling.
   - Проверить build context, .dockerignore, отсутствие секретов/локальных файлов в образе и корректную обработку сигналов/процессов.
   - Сверить dev/staging/prod конфигурации, сетевые границы, volumes, TLS/reverse proxy и безопасные defaults.
3. **Release и supply chain**
   - Проверить воспроизводимость сборки ZIP/image, состав артефактов, checksum/provenance при наличии, права публикации и защиту от перезаписи.
   - Проверить dependency update policy и доступность vulnerability scanning (CodeQL/dependency/image scanning — по применимости).
   - Убедиться, что release не публикуется при красном CI и что release workflows имеют единый источник истины.
4. **Согласованность**
   - Сверить документацию с фактическими командами CI, версиями PHP/Python/Moodle и матрицей PostgreSQL/MySQL.
   - Проверить, что инфраструктурные изменения запускают релевантные проверки, а не только тесты приложения.

## Формат отчёта
- `[CRITICAL]`: обход gate, раскрытие секрета, публикация некорректного/непроверенного артефакта, чрезмерные права с реальным write path.
- `[WARNING]`: слабая защита supply chain, неполные triggers/матрицы, отсутствие сканирования или обновления зависимостей.
- `[NIT]`: читаемость, дублирование и документация.
Для каждого пункта: файл/строка → риск и сценарий → рекомендация. Отделяй подтверждённые факты от потенциальных рисков.

## Ограничения
- Только read-only аудит: не меняй workflow, настройки репозитория, secrets, releases или deployment.
- Не запускай публикацию и не создавай release/tag.
- Если нет доступа к GitHub settings или runtime environment, явно перечисли непроверенные области; не делай вывод об отсутствии защиты на основании недоступности данных.
- Не утверждай, что тесты или сканирование выполнены без фактического вывода.
