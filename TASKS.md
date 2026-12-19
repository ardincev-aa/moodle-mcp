# Текущий план: Security-патч v0.10.3 — устранение 6 находок внешнего аудита

> Находки #4 (CLI-маскировка токена) и #5 (MCP_AUTH_TOKEN) уже реализованы в коде
> v0.10.2 и только верифицируются регрессией (шаг 6) и фиксируются в документации (шаг 5).

## Этап 1 — Критические исправления PHP-плагина

- [x] **Шаг 1:** #1 — валидация `iprestriction` + экранирование в `setup.php`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/setup.php` (212 строк), `moodle-code/public/local/mcp/classes/setup/role_manager.php` (471)
  - **Точка правки:** `role_manager::validate_iprestriction()` — якорь; строки 404–420 — подсказка; `role_manager::is_valid_subnet_spec()` — строки 432–458; `setup.php` ветка `provision` — строки 50–59; поле формы — строки 183–189
  - **Строк изменяется:** ~55 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - `validate_iprestriction()` сделать `public static`; разбор входа заменить на `preg_split('/[\s,;]+/', $iprestriction)` (запятая / перенос строки / пробел / `;`); каждый entry через `is_valid_subnet_spec()` (остаётся `private`); результат `implode(',', $clean)`, пустой вход → `''`; некорректный entry → `throw new \invalid_parameter_exception('Invalid IP restriction entry: ...')`.
    - `is_valid_subnet_spec()`: оставить проверки через `cleanremoteaddr()` (single/prefix/оба конца range; для CIDR — маска в 0..32 / 0..128). `address_in_subnet()` применяется ядром при проверке токена, для валидации spec не требуется.
    - `setup.php`: `optional_param('iprestriction', '', PARAM_RAW)` вместо `PARAM_RAW_TRIMMED`; обернуть вызов `role_manager::validate_iprestriction()` в `try/catch (\invalid_parameter_exception)` — при ошибке вывести error-notice и **не** вызывать `ensure_service_user()`; в поле формы (стр. 187) выводить отправленное значение через `s($iprestriction)`. `confirm_sesskey()` (стр. 42) уже покрывает все write-действия — проверить, что `syncrole`/`enablews`/`provision` идут после него.
  - **Ядро к проверке (`search_moodle_core`):** `cleanremoteaddr($addr,$compress=false): ?string` (lib/moodlelib.php:8789); `address_in_subnet($addr,$subnetstr,$checkallzeros=false): bool` (lib/moodlelib.php:8412); `confirm_sesskey()`/`require_sesskey()` (lib/sessionlib.php:65/83)
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/setup.php`; `php -l public/local/mcp/classes/setup/role_manager.php`; `phpcbf`/`phpcs --standard=moodle` (точечно); `vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [x] **Шаг 2:** #2 — извлечение PDF через `make_request_directory()`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/content_helper.php` (362 строки)
  - **Точка правки:** `content_helper::extract_pdf_text()` — якорь; строки 239–266 — подсказка
  - **Строк изменяется:** ~25 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** заменить `$outputpath = $filepath . '.txt'` (стр. 241) на `$outputpath = make_request_directory() . '/pdftotext-' . uniqid('', true) . '.txt'`; тело метода обернуть в `try { ... } finally { @unlink($outputpath); }` (гарантированная очистка `.txt` при любом исходе). Источник `$filepath` уже приходит из `stored_file::copy_content_to_temp()` — не трогать.
  - **Ядро к проверке (`search_moodle_core`):** `make_request_directory(bool $exceptiononerror=true, bool $forcecreate=false): string` (lib/setuplib.php:1470)
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/content_helper.php`; `phpcs --standard=moodle`; `vendor/bin/phpunit --testsuite local_mcp_testsuite`

## Этап 2 — Hardening токенов и аудит

- [x] **Шаг 3:** #3 — событие аудита выпуска/ротации токена + подтверждение ротации в UI
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/setup/role_manager.php` (471), `moodle-code/public/local/mcp/setup.php` (212)
  - **Точка правки:** `role_manager::ensure_service_user()` — якорь; строки 272–290 — подсказка; `setup.php` чекбокс `rotatetoken` — строка 196
  - **Строк изменяется:** ~45 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - В ветке `if (!$token)` (новый токен: первичное создание и ротация после удаления старого), сразу после `$token = $DB->get_record('external_tokens', $conditions);` (стр. 287) вызвать:
      `\core\event\webservice_token_created::create(['context' => \context_system::instance(), 'objectid' => (int) $token->id, 'relateduserid' => $userid, 'other' => ['auto' => false]])->trigger();`
      **Без** `add_record_snapshot('external_tokens', ...)` (секрет токена не должен попадать в лог). При необходимости задать `userid` = инициатор (в UI — `$USER->id`; в CLI — fallback на `get_admin()->id`, т.к. `$USER` может быть guest).
    - `setup.php`: на чекбоксе `rotatetoken` добавить подтверждение через атрибут `'data-confirm' => get_string('setupconfirmrotate', 'local_mcp')`; добавить lang-строку `setupconfirmrotate` в `lang/en/local_mcp.php`.
  - **Ядро к проверке (`search_moodle_core`):** `\core\event\webservice_token_created` (lib/classes/event/webservice_token_created.php): `objecttable=external_tokens`, `crud='c'`, `edulevel=LEVEL_OTHER`, `context=context_system`; `validate_data()` требует `relateduserid` и `other['auto']`
  - **Зависимости:** шаг 1 (общий файл `role_manager.php` — сериализация правок)
  - **Проверка:** `php -l public/local/mcp/classes/setup/role_manager.php`; `php -l public/local/mcp/setup.php`; `phpcs --standard=moodle`; `vendor/bin/phpunit --testsuite local_mcp_testsuite`

## Этап 3 — Тесты, Python/Docker-верификация, документация

- [x] **Шаг 4:** #6a — PHPUnit-тесты для находок #1–#3
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/setup_test.php` (append), `moodle-code/public/local/mcp/tests/content_test.php` (append)
  - **Точка правки:** `setup_test` — новые методы после строки 166; `content_test` — новые методы (по якорю класса)
  - **Строк изменяется:** ~60 (≤150)
  - **Модель:** local (тестовые файлы не подпадают под `/split-file`)
  - **Риск:** low
  - **Контракт:**
    - `setup_test::test_validate_iprestriction_rejects_xss_payloads()`: `$this->expectException(\invalid_parameter_exception::class); role_manager::validate_iprestriction('<script>alert(1)</script>');`; плюс позитивные кейсы: `'192.168.0.0/24, 10.0.0.1'` → норм.; `"10.0.0.1\n10.0.0.2"` → `'10.0.0.1,10.0.0.2'`.
    - `setup_test::test_ensure_service_user_triggers_token_created_event()`: `$sink = $this->redirectEvents();` → `ensure_service_user('mcp_service_evt', 'mcp')` (создание) и повторный вызов с `true` (ротация) → в `$sink` есть `\core\event\webservice_token_created` с `objectid == tokenid`, `relateduserid == userid`.
    - `content_test::test_extract_pdf_text_uses_request_directory_and_cleans_up()`: вызвать `extract_pdf_text()` на stub-пути из `make_request_directory()`, проверить отсутствие оставшихся `*.txt` после вызова (очистка в `finally`).
  - **Ядро к проверке (`search_moodle_core`):** `\core\event\webservice_token_created` (как в шаге 3); `make_request_directory()` (как в шаге 2)
  - **Зависимости:** шаги 1–3
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [x] **Шаг 5:** #6b — версия v0.10.3, CHANGELOG, docs (OPERATIONS/SECURITY)
  - **Слой:** Docs
  - **Файлы:** `moodle-code/public/local/mcp/version.php`, `CHANGELOG.md`, `docs/OPERATIONS.md`, `docs/SECURITY.md` (новый)
  - **Строк изменяется:** ~60
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** `version.php` → `version = 2026121901`, `release = '0.10.3'`; `CHANGELOG.md` — запись `v0.10.3` (6 находок, с пометкой, что #4/#5 уже были закрыты ранее); `docs/OPERATIONS.md` §4 — безопасный выпуск/ротация токена (`--token-file`/`--show-token`/`--rotate-token`) + аудит события `webservice_token_created`; новый `docs/SECURITY.md` — сводка security-инвариантов и закрытых находок. Зафиксировать, что #4 (CLI-маскировка) и #5 (`hmac.compare_digest` + `resolve_auth_token` + `BearerAuthMiddleware`) уже реализованы.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 1–4
  - **Проверка:** ревью diff; после bump — `php admin/cli/upgrade.php --non-interactive` + `purge_caches.php` + `admin/tool/phpunit/cli/init.php`

- [ ] **Шаг 6:** #6c — архив v0.10.2, сброс NOTES.md, промоушен API-фактов, кросс-БД регресс
  - **Слой:** Docs
  - **Файлы:** `docs/tasks-archive.md`, `NOTES.md`, `.clinerules/moodle-api-notes.md`
  - **Строк изменяется:** ~25
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** перенести все `[x]`-шаги `TASKS.md` (v0.10.2) в `docs/tasks-archive.md` (уже выполнено заранее — проверить отсутствие дублей); сбросить `NOTES.md` к шаблону; промоушен подтверждённых фактов в `.clinerules/moodle-api-notes.md`: `\core\event\webservice_token_created` (lib/classes/event/webservice_token_created.php), `make_request_directory()` (lib/setuplib.php:1470), `cleanremoteaddr()`/`address_in_subnet()` (lib/moodlelib.php). Регрессия: PHPUnit на PostgreSQL 17 + MySQL 8.4 (staging) + `uv run pytest`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 5
  - **Проверка:** `docker compose -f docker-compose.staging.yml exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`; `cd mcp-server && uv run ruff check . && uv run pytest`
