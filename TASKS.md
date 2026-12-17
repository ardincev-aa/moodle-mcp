# Текущий план: Автонастройка роли mcp_service, CLI и UI-мастер (Issue #50, v0.9.0)
**Issue:** #50

> Эталон 34 capability и логики — `staging/setup_service_user.php` + `docs/DEPLOYMENT.md` §3.2.
> ⚠️ Shortname WS-сервиса = `mcp` (НЕ `local_mcp`, как в тексте Issue; см. `db/services.php:138-154`).
> ⚠️ Сброс кэшей ролей: прод — `accesslib_clear_all_caches(true)`; тесты — `accesslib_clear_all_caches_for_unit_testing()` (НЕ `..._tests()`).
> Все PHP-файлы — `defined('MOODLE_INTERNAL') || die();`, `phpcs --standard=moodle` 0/0; lang ключи — алфавитно.

- [ ] **Шаг 1:** `classes/setup/role_manager.php` — константы + `get_required_capabilities()` + `ensure_role()` + `enable_webservices_and_rest()`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/setup/role_manager.php` (новый, ~140 строк после шага)
  - **Точка правки:** `local_mcp\setup\role_manager::ensure_role()` / `::enable_webservices_and_rest()` — весь новый файл
  - **Строк изменяется:** ~140
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:** `namespace local_mcp\setup;`. Константы: `ROLE_SHORTNAME='mcp_service'`, `ROLE_NAME='MCP Service (minimal RBAC)'`, `ROLE_DESCRIPTION='Minimal capability set for the Moodle MCP service account (docs/DEPLOYMENT.md 3.2)'`. Уровни контекста — НЕ в `const` (CONTEXT_SYSTEM — define-константа): `private static function context_levels(): array { return [CONTEXT_SYSTEM, CONTEXT_COURSECAT, CONTEXT_COURSE]; }`.
    `public static function get_required_capabilities(): array` — ровно 34 строки, строго из `staging/setup_service_user.php:52-95` (совпадает с `docs/DEPLOYMENT.md` §3.2): 8 курсы/категории + 7 addinstance (label,page,book,quiz,resource,url,assign) + 6 вопросы/quiz + 11 чтение (вкл. `mod/qbank:view`) + `moodle/user:manageownfiles` + `webservice/rest:use`.
    `public static function ensure_role(bool $reset_extra = false): int` — `$DB->get_record('role',['shortname'=>ROLE_SHORTNAME])`; нет → `create_role(ROLE_NAME, ROLE_SHORTNAME, ROLE_DESCRIPTION, '')`; `set_role_contextlevels($roleid, self::context_levels())`; если `$reset_extra` → `$DB->delete_records('role_capabilities',['roleid'=>$roleid])`; цикл по 34 cap: `if (!get_capability_info($cap)) { debugging($cap, DEBUG_DEVELOPER); continue; } assign_capability($cap, CAP_ALLOW, $roleid, $sysctx->id, true);`; в конце `accesslib_clear_all_caches(true)`; return `(int)$roleid`.
    `public static function enable_webservices_and_rest(): array` — `get_config('core','enablewebservices')`→0 значит `set_config('enablewebservices',1)`; `get_config('core','webserviceprotocols')`→если `'rest'` не в списке, `set_config('webserviceprotocols', implode(',', array_unique([...parts,'rest'])))`; `$service=$DB->get_record('external_services',['shortname'=>'mcp'])`→если `enabled!=1` `$DB->set_field('external_services','enabled',1,['id'=>$service->id])`; возврат `['enablewebservices'=>bool,'rest_protocol'=>bool,'service_enabled'=>bool]` (состояние ПОСЛЕ).
  - **Ядро к проверке (`search_moodle_core`):** `create_role` (`lib/accesslib.php:1303`), `set_role_contextlevels` (`:3602`), `assign_capability` (`:1411`, кидает `coding_exception` если cap нет), `get_capability_info`, `accesslib_clear_all_caches` — сигнатуры сверены планировщиком и вписаны в Контракт; RAG-вызов опционален (≤1).
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/setup/role_manager.php` → `phpcbf --standard=moodle` → `phpcs --standard=moodle ...` → 0/0

- [ ] **Шаг 2:** `role_manager` — `ensure_service_user()` + `run_diagnostics()`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/setup/role_manager.php` (добавить 2 метода; файл станет ~270 строк)
  - **Точка правки:** `local_mcp\setup\role_manager::ensure_service_user()` / `::run_diagnostics()` — вставка в конец класса
  - **Строк изменяется:** ~130
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    `public static function ensure_service_user(string $username = 'mcp_service', string $serviceshortname = 'mcp', bool $rotatetoken = false, string $iprestriction = '', int $validuntil = 0): array` — `$user=$DB->get_record('user',['username'=>$username,'deleted'=>0])`; нет → `new stdClass()` (`username, firstname='MCP', lastname='Service', email='mcp_service@example.com', lang='ru', confirmed=1, mnethostid=$CFG->mnet_localhost_id, auth='manual'`) + `password=hash_internal_user_password(uniqid('',true))`, `user_create_user($newuser,false,false)`; `$roleid=self::ensure_role()`; если нет `user_has_role_assignment($user->id,$roleid,$sysctx->id)` → `role_assign($roleid,$user->id,$sysctx->id)`; `$service=$DB->get_record('external_services',['shortname'=>$serviceshortname],'*',MUST_EXIST)`; `$wsmanager=new webservice();` если нет `get_ws_authorised_user($service->id,$user->id)` → `add_ws_authorised_user((object)['externalserviceid'=>$service->id,'userid'=>$user->id])`; токен: `$conditions=['userid'=>$user->id,'externalserviceid'=>$service->id,'tokentype'=>EXTERNAL_TOKEN_PERMANENT]`; если `$rotatetoken` → `$DB->delete_records('external_tokens',$conditions)` и выпустить новый; иначе `$DB->get_record('external_tokens',$conditions)`; нет → `external_generate_token(EXTERNAL_TOKEN_PERMANENT, $service, $user->id, $sysctx, $validuntil, $iprestriction)`; **токен НЕ сохранять в конфиг плагина**, только в return. Возврат: `['username'=>string,'userid'=>int,'roleid'=>int,'serviceid'=>int,'token'=>string,'tokenid'=>?int,'created'=>bool,'token_rotated'=>bool]`.
    `public static function run_diagnostics(string $username = 'mcp_service', string $serviceshortname = 'mcp'): array` — возврат 5 проверок: `['enablewebservices'=>bool,'rest_protocol'=>bool,'service_enabled'=>bool,'role_capabilities'=>['total'=>34,'assigned'=>int,'missing'=>string[]],'user_and_token'=>['userid'=>?int,'authorised'=>bool,'has_valid_token'=>bool]]`.
  - **Ядро к проверке (`search_moodle_core`):** `role_assign` (`lib/accesslib.php:1579`), `user_has_role_assignment`, `external_generate_token` (`lib/externallib.php:62`), `EXTERNAL_TOKEN_PERMANENT`, `webservice::get_ws_authorised_user`/`add_ws_authorised_user` (`webservice/lib.php`, RAG-пробел — брать из staging) — сверено, сигнатуры в Контракте.
  - **Зависимости:** шаг 1
  - **Проверка:** `php -l` → `phpcbf` → `phpcs --standard=moodle public/local/mcp/classes/setup/role_manager.php` → 0/0; `python3 .clinerules/tools/list_methods.py moodle-code/public/local/mcp/classes/setup/role_manager.php`

- [ ] **Шаг 3:** `db/install.php` + `db/upgrade.php` + bump `version.php`
  - **Слой:** PHP
  - **Файлы:** `db/install.php` (новый), `db/upgrade.php` (новый), `version.php` (31 строка)
  - **Точка правки:** `xmldb_local_mcp_install()`, `xmldb_local_mcp_upgrade($oldversion)`, `version.php:$plugin->version`
  - **Строк изменяется:** ~45
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `install.php`: `function xmldb_local_mcp_install() { \local_mcp\setup\role_manager::ensure_role(); }` (без пользователей/токенов!). `upgrade.php`: `function xmldb_local_mcp_upgrade($oldversion) { global $DB; $result=true; if ($oldversion < 2026121700) { if ($DB->record_exists('role',['shortname'=>\local_mcp\setup\role_manager::ROLE_SHORTNAME])) { \local_mcp\setup\role_manager::ensure_role(); } upgrade_plugin_savepoint(true, 2026121700, 'local_mcp'); } return $result; }`. `version.php`: `$plugin->version = 2026121700;`, `$plugin->release = '0.9.0';` (строго > текущего `2026121602`).
  - **Ядро к проверке (`search_moodle_core`):** `upgrade_plugin_savepoint` (`lib/upgradelib.php`) — сверить сигнатуру.
  - **Зависимости:** шаги 1–2
  - **Проверка:** `php -l` по 3 файлам; `phpcs --standard=moodle` по 3 файлам → 0/0; `php admin/cli/upgrade.php --non-interactive` + `purge_caches.php` + `php public/admin/tool/phpunit/cli/init.php`

- [ ] **Шаг 4:** CLI `cli/setup_service_user.php` + тонкая обёртка `staging/setup_service_user.php`
  - **Слой:** PHP
  - **Файлы:** `cli/setup_service_user.php` (новый, ~140 строк), `staging/setup_service_user.php` (209 → ~20 строк, полная перезапись)
  - **Точка правки:** новый `cli/setup_service_user.php`; `staging/setup_service_user.php` целиком
  - **Строк изменяется:** ~150
  - **Модель:** local
  - **Риск:** medium (ротация токена, вывод секрета)
  - **Контракт:** CLI: `define('CLI_SCRIPT', true); require(__DIR__.'/../../../config.php'); require_once($CFG->libdir.'/clilib.php');`. `cli_get_params(['username'=>'mcp_service','service'=>'mcp','rotate-token'=>false,'iprestriction'=>'','validuntil'=>0,'check'=>false,'help'=>false], ['rotate-token','check','help'])`. `--check` → только `run_diagnostics()` и выход. Иначе: `enable_webservices_and_rest()`, `ensure_role()`, `ensure_service_user(...)`; печать блока `.env`: `MOODLE_URL={$CFG->wwwroot}`, `MOODLE_TOKEN={token}`, `MOODLE_SERVICE=mcp`. `--help` → справка. `staging/setup_service_user.php`: `define('CLI_SCRIPT', true); require('/var/www/moodle/config.php'); require($CFG->dirroot.'/local/mcp/cli/setup_service_user.php');`. Легаси-очистка роли `manager` из старого staging НЕ переносится (mcp_service сам несёт `webservice/rest:use`; задокументировать).
  - **Ядро к проверке (`search_moodle_core`):** `cli_get_params`/`cli_writeln`/`cli_error` (`lib/clilib.php`) — сверено по staging.
  - **Зависимости:** шаги 1–2
  - **Проверка:** `php -l` по 2 файлам; `phpcs --standard=moodle` по 2 файлам → 0/0; smoke `php public/local/mcp/cli/setup_service_user.php --check`

- [ ] **Шаг 5:** `settings.php` + lang-строки в `lang/en/local_mcp.php`
  - **Слой:** PHP
  - **Файлы:** `settings.php` (новый, ~15 строк), `lang/en/local_mcp.php` (104 строки)
  - **Точка правки:** новый `settings.php`; `lang/en/local_mcp.php` — добавить ~10 ключей, сохранить алфавитный порядок
  - **Строк изменяется:** ~35
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `settings.php`: `defined('MOODLE_INTERNAL') || die(); if ($hassiteconfig) { $ADMIN->add('localplugins', new admin_externalpage('local_mcp_setup', get_string('setuppagetitle','local_mcp'), new moodle_url('/local/mcp/setup.php'), 'moodle/site:config')); }`. Lang (алфавитно): `setupcheckrolecapabilities`, `setupcheckrestprotocol`, `setupcheckserviceenabled`, `setupcheckuserandtoken`, `setupcheckwebservices`, `setupdiagnostics`, `setupenvblock`, `setuppagetitle`, `setupservicetokenintro`, `setupsyncrole` (тексты англ.).
  - **Ядро к проверке (`search_moodle_core`):** `admin_externalpage`/`admin_category` (`lib/adminlib.php`, RAG-пробел) — паттерн в Контракте.
  - **Зависимости:** шаги 1–2
  - **Проверка:** `php -l` по 2 файлам; `phpcs --standard=moodle` по 2 файлам → 0/0

- [ ] **Шаг 6:** UI-страница `setup.php`
  - **Слой:** PHP
  - **Файлы:** `setup.php` (новый, ~140 строк)
  - **Точка правки:** весь новый файл
  - **Строк изменяется:** ~140
  - **Модель:** local
  - **Риск:** medium (вывод токена, CSRF)
  - **Контракт:** `require_once(__DIR__.'/../../config.php'); require_login(); $context=context_system::instance(); require_capability('moodle/site:config',$context);` + `$PAGE->set_url/set_title/set_heading`, `admin_externalpage_setup('local_mcp_setup')`. Все POST — `require_sesskey()`; действия: `syncrole` → `role_manager::ensure_role(true)`; `enablews` → `enable_webservices_and_rest()`; `provision` (username, `enablews`, `rotatetoken`, `iprestriction`) → `ensure_service_user(...)`. Таблица 5 проверок `run_diagnostics()` со статусами OK/WARNING/ERROR (`html_writer`). Токен показывать **однократно** в баннере (`\core\notification::warning`) с шаблоном `.env`; открытый токен никуда не сохранять. `echo $OUTPUT->header()`/`footer()`.
  - **Ядро к проверке (`search_moodle_core`):** `admin_externalpage_setup` (`lib/adminlib.php`, RAG-пробел), `\core\notification::warning` — сверить; `require_sesskey`, `optional_param` — стандарт.
  - **Зависимости:** шаг 5
  - **Проверка:** `php -l public/local/mcp/setup.php`; `phpcbf`; `phpcs --standard=moodle public/local/mcp/setup.php` → 0/0

- [ ] **Шаг 7:** PHPUnit `tests/setup_test.php`
  - **Слой:** PHP
  - **Файлы:** `tests/setup_test.php` (новый, ~150 строк, append-mostly)
  - **Точка правки:** класс `local_mcp\setup_test` (extends `\advanced_testcase`)
  - **Строк изменяется:** ~150
  - **Модель:** local
  - **Риск:** medium (глобальные настройки/роль/токен; `resetAfterTest(true)`)
  - **Контракт:** `namespace local_mcp; use local_mcp\setup\role_manager;` `class setup_test extends \advanced_testcase`; `setUp(): void { $this->resetAfterTest(true); }`. Тесты: `test_ensure_role_creates_role_with_34_capabilities()` (создание + `role_capabilities` count==34 + идемпотентность повторного вызова); `test_enable_webservices_and_rest()`; `test_ensure_service_user_creates_assigns_token()` (userid, роль в `context_system`, `external_services_users`, `external_tokens`); `test_ensure_service_user_rotates_token()` (`$rotatetoken=true` → старый токен удалён, новый выпущен); `test_run_diagnostics_reports_all_five_checks()`. В тестах — `accesslib_clear_all_caches_for_unit_testing()`.
  - **Ядро к проверке (`search_moodle_core`):** `accesslib_clear_all_caches_for_unit_testing` (`lib/accesslib.php:203`) — сверено.
  - **Зависимости:** шаги 1–6
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`; `phpcs --standard=moodle public/local/mcp/tests/setup_test.php` → 0/0

- [ ] **Шаг 8:** Документация и bookkeeping (DEPLOYMENT, README, moodle-api-notes, архив)
  - **Слой:** Docs
  - **Файлы:** `docs/DEPLOYMENT.md` (334), `README.md` (187), `.clinerules/moodle-api-notes.md` (≤120), `docs/tasks-archive.md`
  - **Точка правки:** DEPLOYMENT §3.2 (3 способа настройки: UI-мастер `/local/mcp/setup.php`, CLI `local/mcp/cli/setup_service_user.php`, ручной); README — v0.9.0 + новый функционал; moodle-api-notes — секция role_manager (≤120 строк); архив — `[x]` Issue #48.
  - **Строк изменяется:** ~40
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** DEPLOYMENT §3.2 переписать на 3 способа; README — версии `0.9.0`, `version.php 2026121700`; `moodle-api-notes.md` держать ≤120 строк; заархивировать `[x]` шаги Issue #48.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 1–7
  - **Проверка:** `wc -l .clinerules/moodle-api-notes.md` (≤120); визуальная сверка версий `0.9.0`/`2026121700`

Финальный гейт (после всех шагов): `phpcs --standard=moodle public/local/mcp` → 0/0; `vendor/bin/phpunit --testsuite local_mcp_testsuite` (dev PostgreSQL 17 + staging MySQL 8.4); `cd mcp-server && uv run ruff check . && uv run pytest`.
