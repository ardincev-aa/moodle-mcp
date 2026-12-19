# Безопасность (security-инварианты и аудит)

Сводка обязательных security-инвариантов проекта и закрытых находок аудита.
Эксплуатационные процедуры (ротация токена, аудит событий) — `docs/OPERATIONS.md` §4;
развёртывание и TLS — `docs/DEPLOYMENT.md`.

## 1. Валидация и экранирование в UI (`setup.php` и админ-страницы)

- Запрещено использовать `PARAM_RAW` / `PARAM_RAW_TRIMMED` для пользовательского ввода
  в веб-формах без строгой валидации формата. Для списков IP/CIDR (`iprestriction`)
  каждый элемент проверяется в `local_mcp\setup\role_manager::validate_iprestriction()`
  (`cleanremoteaddr()`, single/prefix/range, маска CIDR 0..32 / 0..128);
  некорректный элемент → `\invalid_parameter_exception`.
- Любой вывод пользовательских или сохранённых строковых данных в HTML-таблицы и
  шаблоны Moodle проходит через `s()` или `format_string()`.
- Все POST/write-действия в веб-интерфейсе (`syncrole`, `enablews`, `provision`)
  проверяются `confirm_sesskey()` / `require_sesskey()` и `require_capability()`.

## 2. Временные файлы в PHP

- Запрещено формировать предсказуемые имена файлов в `/tmp` и использовать `tempnam()`
  напрямую.
- Для временных файлов и конвертации (`pdftotext`, `.docx`) используется только
  `make_request_directory()` (изолированная директория запроса Moodle) или
  `stored_file::copy_content_to_temp()` с гарантированным `@unlink()` в `finally`.
  `content_helper::extract_pdf_text()` пишет `pdftotext-<uniqid>.txt` в
  `make_request_directory()` и удаляет его в `finally`.

## 3. Секреты, токены и аудит

- Запрещено выводить REST-токены, пароли и секреты в `moodle_exception`, `warnings`
  или логи ошибок.
- CLI-скрипты (`cli/*.php`) не печатают секретный токен в `stdout` по умолчанию при
  неинтерактивном запуске: `cli/setup_service_user.php` маскирует `MOODLE_TOKEN`
  (`***`), поддерживает `--token-file` (запись файла с правами `0600`) и явный флаг
  `--show-token`.
- Выпуск и ротация сервисных токенов фиксируются в журнале событий Moodle событием
  `\core\event\webservice_token_created` (`objectid` = id токена, `relateduserid` =
  id сервисного пользователя, `other['auto'] = false`); `add_record_snapshot()`
  для `external_tokens` не используется, чтобы секрет токена не попадал в лог.
- `mcp-server`: `streamable-http` вне loopback (`127.0.0.1`/`localhost`/`::1`)
  требует `MCP_AUTH_TOKEN` (`resolve_auth_token()`); проверка
  `Authorization: Bearer <token>` — тайм-безопасное сравнение
  (`hmac.compare_digest()` в `_bearer_token_ok()`, `BearerAuthMiddleware`, отказ `401`).

## 4. XML, SQL и внешние команды

- Парсинг XML в PHP — строго с `LIBXML_NONET`, без разрешения внешних сущностей
  (в т.ч. `word/document.xml` в `content_helper::extract_docx_text()`).
- Внешние утилиты (`pdftotext`) — только с `escapeshellarg()` и проверкой пути через
  `realpath()`.
- SQL — только через Moodle DML API (`$DB->get_records()`, `$DB->sql_like()`,
  `$DB->sql_compare_text()` и т.п.); прямые запросы в `mdl_question*` запрещены
  (импорт вопросов — только `qformat_xml`).

## 5. Закрытые находки внешнего аудита (v0.10.3)

| # | Находка | Статус | Где закрыто |
|---|---|---|---|
| #1 | Валидация `iprestriction` + экранирование в `setup.php` | закрыто в v0.10.3 | `role_manager::validate_iprestriction()`, `setup.php` (`PARAM_RAW` + try/catch + `s()`) |
| #2 | Извлечение PDF через `make_request_directory()` + очистка | закрыто в v0.10.3 | `content_helper::extract_pdf_text()` (`try/finally`) |
| #3 | Событие аудита выпуска/ротации токена + подтверждение ротации в UI | закрыто в v0.10.3 | `role_manager::ensure_service_user()`, `setup.php` (`data-confirm`), `webservice_token_created` |
| #4 | Маскировка токена в CLI (`--token-file`/`--show-token`) | реализовано в v0.10.2, верифицировано | `cli/setup_service_user.php` |
| #5 | `MCP_AUTH_TOKEN` + тайм-безопасная проверка Bearer | реализовано в v0.10.2, верифицировано | `mcp-server/src/moodle_mcp/server.py` (`resolve_auth_token`, `_bearer_token_ok`, `BearerAuthMiddleware`) |
| #6 | Тесты (#1–#3) и документация | закрыто в v0.10.3 | `tests/setup_test.php`, `tests/content_test.php`, `docs/SECURITY.md`, `docs/OPERATIONS.md` §4 |
