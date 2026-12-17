# Текущий план: Патч-релиз v0.9.1 — #51 file_path, #52 mode=replace, #53 setup/deprecation

> Патч-релиз закрывает 3 задачи (#51, #52, #53) по итогам боевого E2E-прогона v0.9.0
> и устраняет все 11 PHPUnit Notices на Moodle 5.3.2 (депрекация API 5.2/5.3 + assertDebuggingCalled).
> Целевой критерий: `vendor/bin/phpunit --testsuite local_mcp_testsuite` → `OK (121 tests, ...), 0 Notices`.
> Совместимость с Moodle 5.1.10 (staging MOODLE_501_STABLE) — через feature-detection (class_exists/method_exists) с fallback.
> ⚠️ RAG-пробелы: `core_courseformat\local\cmactions` и `\core\user::create_user` в индексе отсутствуют —
> сигнатуры сверены архитектором и вписаны в Контракты шагов 4–5; расширить `TARGET_PATHS` в `.tools/moodle-rag/indexer.py` (шаг 8).

- [ ] **Шаг 1:** Относительный `file_path` в RESOURCE_ROOT (`_read_resource_file`)
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/course_tools.py` (539 строк), `mcp-server/tests/test_moodle_mcp.py` (4776 строк)
  - **Точка правки:** `_read_resource_file()` — course_tools.py:68–113
  - **Строк изменяется:** ~25 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** После `root = Path(root_raw).expanduser().resolve()`: `if not Path(file_path).is_absolute(): candidate = (root / file_path).resolve()` иначе `candidate = Path(file_path).expanduser().resolve(strict=False)`; `if not candidate.is_relative_to(root): return _failure(f"file_path вне разрешённого каталога RESOURCE_ROOT ({root}): {file_path}", errorcode="resourcerootdenied")`; затем `path = candidate` (остальное — is_file/stat/MAX_DRAFT_FILE_SIZE/read_bytes — без изменений). errorcode-ы не менять. pytest (рядом с §RESOURCE_ROOT, ~строка 4338): (a) `test_read_resource_relative_path_inside_resource_root` — создать `tmp_path/"guide.txt"`, `make_settings(resource_root=str(tmp_path))`, `file_path="guide.txt"` → успех; (b) `test_read_resource_relative_path_traversal_blocked` — `file_path="../secret.txt"` → `resourcerootdenied`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [ ] **Шаг 2:** Docstring `build_or_update_course` — семантика `mode="replace"`
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/server.py` (998 строк)
  - **Точка правки:** `build_or_update_course()` docstring — server.py:787–791 (`@param mode`)
  - **Строк изменяется:** ~10 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** Обновить `@param mode` и блок подсказок docstring (строки 787–791): `replace` удаляет модули, отсутствующие в схеме, не только из явно переданных секций, но и из существующих секций курса с `section > 0`, НЕ переданных в `sections`; секция 0 остаётся нетронутой, если не передана явно. Сигнатуру функции НЕ менять.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check .`

- [ ] **Шаг 3:** Семантика `mode="replace"` для непереданных секций + PHPUnit
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (1142 строки), `moodle-code/public/local/mcp/tests/populate_course_test.php` (2623 строки)
  - **Точка правки:** `populate_course::execute()` — строки 183–383 (вставка после цикла ~стр. 370); новый `populate_course::delete_modules_in_untouched_sections()`
  - **Строк изменяется:** ~85 (≤150)
  - **Модель:** local
  - **Риск:** medium (деструктивный путь replace)
  - **Контракт:** В `execute()` завести `$processedsectionids = []`; после `$sectionsprocessed++` (стр. 369) добавлять `$processedsectionids[] = (int) $section->id;`. После основного `foreach` (перед `rebuild_course_cache`, стр. 374) в `if ($mode === 'replace')` вызвать `self::delete_modules_in_untouched_sections($course, $allsections, $processedsectionids, $claimedidnumbers, $warnings, $modulesdeleted);` в try/catch с `debugging(...)`. Новый `protected static function delete_modules_in_untouched_sections(object $course, array $allsections, array $processedids, array $claimedidnumbers, array &$warnings, int &$modulesdeleted): void`: `$modinfo = get_fast_modinfo($course);` цикл по `$allsections`: `$sectionnum = (int) $section->section`; пропуск при `$sectionnum <= 0` или `in_array((int) $section->id, $processedids, true)`; `$sectioncminfo = $modinfo->get_sections()[$sectionnum] ?? [];`; `$existingcmlist = self::index_existing_modules($modinfo, (array) $sectioncminfo);`; `$orderedcmids = self::preserved_module_cmids($modinfo, (array) $sectioncminfo);`; `self::delete_leftover_modules($existingcmlist, $orderedcmids, $warnings, $modulesdeleted, $claimedidnumbers);`; при непустом `$orderedcmids` — `self::reorder_section_modules((int) $section->id, $orderedcmids);`. warningcode-ы `PARAM_ALPHANUM` (без `_`). Тест `test_populate_course_replace_deletes_modules_in_untouched_sections()`: курс с секцией 1 (label "A"), секцией 2 (page "B"), секцией 0 (label "General"); `populate_course::execute($courseid, 'replace', [['sectionnum'=>1,'modules'=>[['modname'=>'label','name'=>'A',...]]]])`; ассерты: модуль секции 2 удалён, label секции 0 сохранён, секция 1 обработана.
  - **Ядро к проверке (`search_moodle_core`):** `get_fast_modinfo` (lib/modinfolib.php), `rebuild_course_cache` — стандартные (RAG-вызов ≤1). НЕ `course_delete_module`/`moveto_module` (их замена — шаг 4).
  - **Зависимости:** нет (шаг 4 переиспользует `delete_leftover_modules`)
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/populate_course.php` → `phpcbf --standard=moodle` → `phpcs --standard=moodle` (0/0) + `vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 4:** Замена `course_delete_module()` / `moveto_module()` на `\core_courseformat\local\cmactions`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (1142 строки)
  - **Точка правки:** `populate_course::delete_leftover_modules()` (стр. 632) + `populate_course::move_matched_module()` (стр. 555)
  - **Строк изменяется:** ~20 (≤150)
  - **Модель:** local
  - **Риск:** medium (смена ядерного вызова)
  - **Контракт:** В `delete_leftover_modules()`: `course_delete_module($cmidtodelete)` → `if (class_exists(\core_courseformat\local\cmactions::class)) { $cmactions = new \core_courseformat\local\cmactions(get_course((int) $leftovercm->course)); $cmactions->delete($cmidtodelete); } else { course_delete_module($cmidtodelete); }`. В `move_matched_module()`: `moveto_module($cmrecord, $section)` → `if (class_exists(\core_courseformat\local\cmactions::class)) { $cmactions = new \core_courseformat\local\cmactions($course); $cmactions->move_end_section($cmid, (int) $section->id); } else { $cmrecord = get_coursemodule_from_id('', $cmid, 0, false, MUST_EXIST); moveto_module($cmrecord, $section); }` (`$cmrecord` нужен только в else-ветке). Сигнатуры ядра (сверено): `cmactions::__construct(\stdClass $course)`; `::delete(int $cmid, bool $async = false): void`; `::move_end_section(int $cmid, int $targetsectionid): bool`.
  - **Ядро к проверке (`search_moodle_core`):** `\core_courseformat\local\cmactions` (RAG-пробел — сигнатуры вписаны выше; индекс не покрывает `course/format/classes/local/cmactions.php`)
  - **Зависимости:** шаг 3 (разные методы того же файла)
  - **Проверка:** `php -l` + `phpcbf`/`phpcs --standard=moodle` по populate_course.php; `vendor/bin/phpunit --testsuite local_mcp_testsuite` (депрекации delete/move → 0 Notices)

- [ ] **Шаг 5:** Замена `user_create_user()` на `\core\user::create_user()`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/setup/role_manager.php` (397 строк)
  - **Точка правки:** `role_manager::ensure_service_user()` — строка 237
  - **Строк изменяется:** ~12 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `$userid = (int) user_create_user($newuser, false, false);` → `if (method_exists(\core\user::class, 'create_user')) { $userid = \core\user::create_user($newuser, false, false); } else { $userid = (int) user_create_user($newuser, false, false); }`. `$newuser` уже `\stdClass`. Сигнатура (сверено): `\core\user::create_user(\stdClass $user, bool $updatepassword = true, bool $triggerevent = true): int` (@since 5.3). Гейт именно `method_exists` (класс `\core\user` есть и в 5.1, метод — только с 5.3).
  - **Ядро к проверке (`search_moodle_core`):** `\core\user::create_user` (RAG-пробел — сигнатура вписана; индекс не покрывает `lib/classes/user.php`), `user_create_user` (lib/deprecatedlib.php, deprecated 5.3)
  - **Зависимости:** нет
  - **Проверка:** `php -l` + `phpcbf`/`phpcs --standard=moodle` по role_manager.php; `vendor/bin/phpunit --testsuite local_mcp_testsuite` (setup_test → 0 Notices)

- [ ] **Шаг 6:** Выравнивание баннера токена в `setup.php` (единый контейнер уведомления)
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/setup.php` (177 строк)
  - **Точка правки:** блок `if ($token !== null) { ... }` — setup.php:73–82
  - **Строк изменяется:** ~14 (≤20)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** Объединить интро-строку, блок `.env` (`MOODLE_URL`/`MOODLE_TOKEN`/`MOODLE_SERVICE`) и поясняющую подпись `setupenvblock` в единый контейнер и передать его в `\core\notification::warning()`: `$banner = html_writer::start_div('local-mcp-token-banner') . html_writer::tag('p', get_string('setupservicetokenintro', 'local_mcp')) . html_writer::tag('pre', s($envblock), ['class' => 'bg-light p-2 border rounded']) . html_writer::tag('p', get_string('setupenvblock', 'local_mcp'), ['class' => 'mb-0']) . html_writer::end_div(); echo \core\notification::warning($banner);`. Логику/CSRF/вывод токена не менять; lang-строки не добавлять.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/setup.php`; `phpcbf --standard=moodle`; `phpcs --standard=moodle public/local/mcp/setup.php` → 0/0

- [ ] **Шаг 7:** `assertDebuggingCalled()` в 3 негативных тестах quiz_test.php
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/quiz_test.php` (474 строки)
  - **Точка правки:** `test_import_xml_failures()` (стр. 133), `test_create_quiz_permissions_and_errors()` (стр. 153), `test_create_quiz_rejects_foreign_question()` (стр. 225)
  - **Строк изменяется:** ~18 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** (a) `test_import_xml_failures`: после каждого из двух вызовов `execute()` (невалидный XML, несуществующий курс), порождающих `debugging()`, вызвать `$this->assertDebuggingCalled();` (по одному на вызов). (b) `test_create_quiz_permissions_and_errors`: после `create_quiz::execute(999999, ...)` (debugging от несуществующего курса) — `$this->assertDebuggingCalled();`; для ветки с `required_capability_exception` НЕ использовать `$this->expectException(...)` — обернуть вызов в `try { create_quiz::execute(...); $this->fail('A student without capabilities must be rejected.'); } catch (\required_capability_exception $e) { $this->assertSame('nopermissions', $e->errorcode); }` и СРАЗУ после `try/catch` вызвать `$this->assertDebuggingCalled();` (ассерт выполнится гарантированно, даже если `debugging()` срабатывает в throwing-пути). (c) `test_create_quiz_rejects_foreign_question`: после `create_quiz::execute(...)` с чужим вопросом — `$this->assertDebuggingCalled();`. Если фактический счётчик иной — `assertDebuggingCalledCount(n)`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 4–5 (общий прогон сьюта)
  - **Проверка:** `vendor/bin/phpunit --testsuite local_mcp_testsuite` → `OK (121 tests, ... assertions)`, `0 Notices`

- [ ] **Шаг 8:** Бамп версии патч-релиза до v0.9.1 + bookkeeping
  - **Слой:** Docs
  - **Файлы:** `moodle-code/public/local/mcp/version.php` (31), `mcp-server/pyproject.toml` (40), `mcp-server/src/moodle_mcp/__init__.py` (3), `mcp-server/uv.lock` (version), `CHANGELOG.md` (171), `README.md` (188), `docs/ARCHITECTURE.md` (174)
  - **Точка правки:** версии `0.9.0`/`2026121700` → `0.9.1`/`2026121701` по всем файлам; `uv.lock` — `name = "moodle-mcp"` блок (строка `version = "0.9.0"`)
  - **Строк изменяется:** ~25 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** `version.php`: `$plugin->version = 2026121701;` + `$plugin->release = '0.9.1';`; `pyproject.toml` `version = "0.9.1"`; `__init__.py` `__version__ = "0.9.1"`; `uv.lock` `name = "moodle-mcp"` → `version = "0.9.1"`; `CHANGELOG.md` — секция `## [0.9.1] - 2026-12-17` с 3 фиксами (#51/#52/#53) и устранением Notices; `README.md`/`docs/ARCHITECTURE.md` — `v0.9.0`→`v0.9.1`, `2026121700`→`2026121701`, образ `moodle-mcp:0.9.0`→`moodle-mcp:0.9.1`. Промоушен в `.clinerules/moodle-api-notes.md` уже выполнен при планировании; расширить `TARGET_PATHS` в `.tools/moodle-rag/indexer.py` файлами `course/format/classes/local/cmactions.php` и `lib/classes/user.php`.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 1–7
  - **Проверка:** `wc -l .clinerules/moodle-api-notes.md` (≤120); визуальная сверка версий `0.9.1`/`2026121701`; `cd mcp-server && uv lock --check`

Финальный гейт (после всех шагов): `phpcs --standard=moodle public/local/mcp` → 0/0; `vendor/bin/phpunit --testsuite local_mcp_testsuite` (dev PostgreSQL 17 + staging MySQL 8.4) → `OK (121 tests, ...), 0 Notices`; `cd mcp-server && uv run ruff check . && uv run pytest`.
