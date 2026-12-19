# Эксплуатация в production (runbook)

Регламент обновления, smoke-проверки и диагностики для боевых серверов. Развёртывание с нуля — `docs/DEPLOYMENT.md`; локальное окружение — `docs/LOCAL_DEV.md`; контракты API — `docs/API.md`.

## 1. Обновление релизов

1. **Обновить плагин Moodle** (если изменился `local_mcp`): загрузить новый `local_mcp_vX.Y.Z.zip` через веб-интерфейс (*Site administration -> Plugins -> Install plugins*) или распаковать в `<moodle-root>/public/local/mcp`, затем:

   ```bash
   php public/admin/cli/upgrade.php --non-interactive
   php public/admin/cli/purge_caches.php
   ```

2. **Обновить тег образа и перезапустить MCP-сервер** в `/opt/moodle-mcp/docker-compose.yml` (заменить `vX.Y.Z`) и выполнить:

   ```bash
   cd /opt/moodle-mcp
   docker compose pull
   docker compose up -d
   docker compose ps
   ```

## 2. Smoke-проверка после обновления

3. **Smoke HTTP-endpoint:** голый `GET /mcp` у MCPServer/Uvicorn не является валидным MCP-запросом и должен вернуть `400`/`405`/`406` — процесс поднялся и слушает порт:

   ```bash
   curl -sS -o /dev/null -w "%{http_code}\n" http://127.0.0.1:8000/mcp
   ```

   `000`/ошибка соединения — контейнер не слушает порт; `502`/`504` — не работает reverse-proxy.

4. **Функциональная smoke-проверка через MCP-клиент:** подключитесь к `http://127.0.0.1:8000/mcp` (или внешнему URL через reverse-proxy) и вызовите `list_course_materials` для тестового курса. Ожидается JSON `sections[] -> modules[]`, отсутствие `303 See Other`/`ConnectError`, скрытый по умолчанию `qbank`, поля `idnumber`/`is_system` у модулей.
5. **Проверка записи (на тестовом курсе):** `find_courses` -> `list_course_materials` -> `build_or_update_course` с модулем, у которого задан `idnumber` (повторный запуск обновляет тот же `cmid`, перенос в другую секцию сохраняет `cmid`).

## 3. Диагностика типовых проблем

| Симптом | Вероятная причина | Решение |
|---|---|---|
| `303 See Other` на `$CFG->wwwroot`, `ConnectError`, ошибка разбора JSON | `MOODLE_URL` не совпадает с `$CFG->wwwroot` | Привести `MOODLE_URL` в точное соответствие `wwwroot`; проверить заголовок `Host` на прокси |
| `invalidparameter` в ответе Moodle | Булевы параметры или неверный формат запроса | Обновите `mcp-server` (сериализация `PARAM_BOOL` через `normalize_ws_bool()`) |
| Токен отклонён / `accessdenied` | Пользователь не авторизован в сервисе `mcp`, не хватает capability или IP вне списка | Проверить Authorised users, роль `mcp_service`, Allowed IP addresses токена |
| `pdf`-материалы пусты | Не установлен `pdftotext` или файл > 15 МБ | Установить `poppler-utils` на сервере Moodle; проверить размер файла |
| MCP-сервер не стартует с `streamable-http` вне loopback | Не задан `MCP_AUTH_TOKEN` | Задать `MCP_AUTH_TOKEN` в `.env` |
| `resourcerootdenied` при `file_path` | Путь вне `RESOURCE_ROOT` или `RESOURCE_ROOT` пуст | Задать `RESOURCE_ROOT` или передавать файл через `filename` + `file_content_base64` |

## 4. Плановая эксплуатация

- **Выпуск и ротация токена Moodle (безопасно):**
  - CLI: `php public/local/mcp/cli/setup_service_user.php --rotate-token --token-file /root/.moodle_mcp_token` — постоянный токен **не печатается в `stdout`** (маскируется `***`); он записывается в файл с правами `0600` (`--token-file`) либо выводится только при явном флаге `--show-token`. Используйте `--iprestriction <CIDR,...>` для ограничения IP (некорректная запись отклоняется с `invalid_parameter_exception`).
  - UI: мастер `/local/mcp/setup.php` (чекбокс ротации требует подтверждения `data-confirm`).
  - После ротации обновить `MOODLE_TOKEN` в `.env` (или `docker compose` secret) и перезапустить MCP-сервер (`docker compose up -d`); старый токен считается скомпрометированным.
  - **Аудит:** каждый выпуск/ротация сервисного токена фиксируется в журнале событий Moodle событием `\core\event\webservice_token_created` (`objectid` = id токена, `relateduserid` = id сервисного пользователя, `other['auto'] = false`); секрет токена в лог не пишется. Просмотр: *Site administration -> Reports -> Logs* (компонент `webservice`, событие `webservicetokencreated`).
  - Сводка security-инвариантов и закрытых находок аудита — `docs/SECURITY.md`.
- **Логи:** `docker compose logs -f --tail=200 moodle-mcp`; в логах не должно быть `303 See Other`/`ConnectError`.
- **TLS:** следить за продлением сертификатов Moodle и reverse-proxy MCP.
- **Бэкапы:** стандартные бэкапы Moodle (БД + `moodledata`); отдельного хранилища у плагина `local_mcp` нет.
- **Проверка версии:** `version.php` (плагин) и тег образа `ghcr.io/ardincev-aa/moodle-mcp:vX.Y.Z` (MCP-сервер) должны соответствовать релизу в `CHANGELOG.md`.
