# Текущий план: патч-релиз v0.4.2 — стабилизация под MySQL 8.4 (#21–#25)

**Issue:** #21 #22 #23 #24 #25

> Скоупы уточнены по телам Issue (gh): #21 — Python `validate_quiz_xml`/truefalse;
> #22 — PHP `char_count_estimate` для resource; #23 — Python диагностика redirect/wwwroot/
> enablewebservices; #24 — Python диагностика 401/403/404/5xx + санитизация тела; #25 — PHP
> идемпотентность `populate_course(mode="replace")` для quiz и label.
> Изоляция слоёв: PHP-шаги (1–4) не трогают Python, Python-шаги (5–7) не трогают PHP.

## PHP

- [x] **Шаг 1:** #22 — `char_count_estimate` для `mod_resource` = длина извлечённого текста, а не байты файла.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/get_course_structure.php`
  - **Точка правки:** `get_course_structure::evaluate_module_content_support()`, ветка `case 'resource'` (возврат `[true, (int) $file->get_filesize()]`).
  - **Строк изменяется:** ~15 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - `content_helper::extract_resource_text(\stored_file $file): array{text: string, format: string, warning: ?string}` — единый источник текста (уже используется в `get_module_content`).
    - Вернуть `[true, mb_strlen($result['text'])]` вместо `[true, (int) $file->get_filesize()]`.
    - При `warning !== null` (filetoolarge/docxparse/pdftotextmissing/pdftotextfailed/pdfempty) → `[true, 0]` (supported остаётся true, оценка 0).
    - Поле ответа `char_count_estimate` (PARAM_INT) и `SUPPORTED_FILE_EXTS` не меняются. Отметить в docblock: стоимость = извлечение текста, кэш вне скоупа.
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle find public/local/mcp -name '*.php' -exec php -l {} +` + `python3 .clinerules/tools/list_methods.py moodle-code/public/local/mcp/classes/external/get_course_structure.php` (после = до)

- [x] **Шаг 2:** #25 (quiz) — `populate_course(mode="replace")`: обновлять существующий quiz in-place с учётом `visible` и не обнулять слоты при пустом `questionids`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/create_quiz.php`, `moodle-code/public/local/mcp/classes/external/populate_course.php`
  - **Точка правки:**
    - `create_quiz::update_quiz()`, строки 320–443 (сигнатура; `$data->visible` на 367; блок слотов 385–421);
    - `populate_course::update_module()` ветка quiz, строки 919–925;
    - `populate_course::update_quiz_module()`, строки 1004–1040.
  - **Строк изменяется:** ~45 (≤150)
  - **Модель:** local (2 файла, точечная правка)
  - **Риск:** medium
  - **Контракт:**
    - `update_quiz(int $courseid, int $cmid, string $name, string $intro = '', array $questionids = [], float $maxgrade = 10.0, int $visible = -1): array` — добавлен только опциональный `$visible` (внутренний метод, не WS; `db/services.php` не меняется).
    - `$visible >= 0` → `$data->visible = max(0, min(1, $visible))`; иначе сохранить `(int) $cm->visible` (как сейчас, стр.367).
    - Проброс `$visible` из `populate_course::update_module()` (берётся из `$module['visible']`) в `update_quiz_module()` → `update_quiz()`.
    - Не обнулять слоты: если `sanitize_question_ids($questionids)` пуст И у quiz уже есть слоты → НЕ вызывать `remove_slot()` (оставить текущие вопросы), чтобы пустой `questionids` не стирал тест.
    - `cmid`/`instance`/`quiz_attempts` сохраняются (in-place `update_moduleinfo()` уже есть); дубли `quiz_slots` не появляются (пересборка с нуля или пропуск).
    - warning-коды (`populatequizupdatefailed`, `populatequizattempts`, `createquizerrorquestionadd`) не меняются (PARAM_ALPHANUM).
  - **Зависимости:** нет
  - **Проверка:** `php -l` по файлам + `python3 .clinerules/tools/list_methods.py` по обоим файлам (после = до + `$visible`)

- [x] **Шаг 3:** #25 (label) — матчить `mod_label` в `mode="replace"` по позиции в секции + хешу содержимого, сохраняя `cmid`.
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php`
  - **Точка правки:**
    - `index_existing_modules()`, строки 289–310 (ключ `modname|name` на 306);
    - `process_module()`, строки 408–450 (ключ матчинга на 418);
    - `build_module_info()` case `'label'` (794–798), `update_module()` case `'label'` (943–946).
  - **Строк изменяется:** ~55 (≤150)
  - **Модель:** [CLOUD] (файл > 400 строк + правка 3 методов и новый хелпер — структурная правка)
  - **Риск:** medium
  - **Контракт:**
    - Причина: у label `cm_info->name` нестабилен (производный/пустой) → ключ `modname|name` не совпадает → метка удаляется и создаётся заново (новый `cmid` каждый прогон).
    - Новый `protected static function label_match_key(string $content): string` — `sha1(mb_strtolower(preg_replace('/\s+/u', ' ', trim(strip_tags($content)))))`; первые 8 hex-символов достаточно для ключа `label|#<hash>`.
    - `index_existing_modules()`: для `label` строить ключ `'label|#<hash>'` от `format_text`/`intro` существующей метки (`$DB->get_field('label', 'intro', ['id' => $existingcm->instance])`), а не от `cm_info->name`.
    - `process_module()`: для `label` тот же ключ от `$module['content'] ?: $module['intro']`; при совпадении — `update_module()` (in-place), при реальном изменении содержимого (иной хеш) — создание.
    - Итог: неизменная метка сохраняет `cmid`, меняется только при изменении содержимого (§Issue #25: «пересоздание только при реальном изменении»).
  - **Зависимости:** нет
  - **Проверка:** `php -l` по файлу + `python3 .clinerules/tools/list_methods.py moodle-code/public/local/mcp/classes/external/populate_course.php` (после = до + `label_match_key`)

- [x] **Шаг 4:** PHPUnit — идемпотентность `replace` для quiz/label (#25) и оценка resource (#22).
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/external_test.php` (append-only; `/split-file` не применяется)
  - **Точка правки:** новые методы перед финальной `}` класса.
  - **Строк изменяется:** ~130 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - `test_get_course_structure_resource_char_estimate()`: resource `.txt` → `char_count_estimate` = числу символов текста (`mb_strlen`), ≠ `filesize`.
    - `test_populate_course_quiz_replace_idempotent()`: два прогона `populate_course(mode='replace')` с quiz; после второго — тот же `cmid`/`instance`, `count_records('quiz_attempts', ['quiz'=>$instance])` не изменился, число `quiz_slots` не выросло, `action=updated`, `modulesupdated` ≥ 1; `visible=0` из схемы применён к `course_modules.visible`.
    - `test_populate_course_label_replace_preserves_cmid()`: два прогона с неизменным label → тот же `cmid`; изменение содержимого → новый `cmid`.
    - Использовать `get_sample_xml()`, `create_label_module()`, `external_api::clean_returnvalue(populate_course::execute_returns(), ...)`.
  - **Зависимости:** шаги 1–3
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit public/local/mcp/tests/external_test.php`


## Python

- [x] **Шаг 5:** #21 — `validate_quiz_xml` предупреждает о локализованных ответах `truefalse` (Moodle требует ровно `true`/`false`).
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/quiz_xml.py` (проверка), `mcp-server/src/moodle_mcp/server.py` (docstring `validate_quiz_xml`, 915–938)
  - **Точка правки:** `_check_truefalse_feedback()`, строки 166–209.
  - **Строк изменяется:** ~35 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - После проверки пары fraction 100/0: брать `_plain_text(a.find('text'))` обоих ответов; если нормализованный текст (lower/strip) НЕ входит в `{'true','false'}` → `warnings.append(...)` (НЕ ошибка: импорт сторонних XML не блокируем).
    - Текст предупреждения: «Вопрос truefalse '<label>': тексты ответов должны быть ровно 'true'/'false' (найдено '<...>'), иначе Moodle угадывает правильный ответ по порядку, а не по fraction».
    - `_generate_quiz_xml_impl` уже генерирует `true`/`false` (`build_quiz_xml`) → для сгенерированного XML warning не появится; `validate_quiz_xml` (tool) вернёт его в `warnings`.
    - `_validate_quiz_xml` остаётся жёсткой (raises `QuizXmlError`) только для структурных дефектов; новый чек — предупреждающий. Сигнатуру не менять.
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`


- [x] **Шаг 6:** #23 — `moodle_client` диагностирует redirect (301/302/303/307/308) как несовпадение `MOODLE_URL`/$CFG->wwwroot и 403 как вероятный `enablewebservices=0`.
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py`
  - **Точка правки:** `MoodleClient::_post_ws()`, строки 717–795 (ветка `status_code >= 400` на 768; не-JSON на 775–778).
  - **Строк изменяется:** ~40 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - Новый хелпер диагностики (вызов до `response.json()`): `status_code in (301,302,303,307,308)` → «Moodle вернул HTTP {code} (Location: {Location}) вместо JSON — MOODLE_URL не совпадает с $CFG->wwwroot; проверьте http/https, www и слэш».
    - `403` + не-JSON тело → подсказка про `$CFG->enablewebservices`, `webservice/rest:use`, привязку токена к сервису.
    - Сохранять код и короткий сниппет (≤200 симв., HTML→текст); `wstoken`/пароль не выводить (маскировать `token=***`).
    - Успешные JSON-ответы не затрагиваются; `MoodleHTTPError(message, status_code)` — сигнатура неизменна.
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 7:** #24 — явные 401/403/404/5xx до `json.loads()` + санитизация тела; интеграция с хелпером #23.
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py`, `mcp-server/tests/test_moodle_mcp.py` (append-only)
  - **Точка правки:** `_post_ws()` (768–788); тесты — после `test_import_moodle_http_error`.
  - **Строк изменяется:** ~70 (≤150)
  - **Модель:** local
  - **Риск:** medium
  - **Контракт:**
    - До `json.loads()`/`response.json()`: `401` → «токен недействителен/истёк: проверьте MOODLE_TOKEN»; `403` → «токен валиден, но доступ запрещён (capability / enablewebservices / IP)»; `404` → «эндпоинт не найден: проверьте MOODLE_URL»; `5xx` → «ошибка сервера Moodle».
    - Переиспользовать санитизацию из шага 6 (HTML→text ≤200, `token=***`); НЕ дублировать обработку 301/302/303.
    - Разные тексты для 401 и 403; значение `MOODLE_TOKEN` ни в одном сообщении не появляется.
    - pytest: `httpx.Response(302/301, headers={'Location':...})`, `(403)` HTML, `(401)`, `(500)` HTML через `moodle_transport=httpx.MockTransport(handler)` в `_import_quiz_xml_impl(...)`; проверять подстроки кода/подсказки и отсутствие утечки токена.
  - **Зависимости:** шаг 6
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`
  - **Доводка по ревью (выполнено):** маскирование значения `MOODLE_TOKEN` перенесено в `_sanitize_error_body(token=...)` до обрезки по `limit` и применено во всех ветках с телом ответа — `>=400`, «ответ не является JSON» (`response.text[:300]` → сниппет с маскировкой) и «не object» (`str(data)[:300]` → то же). Добавлены 3 теста на отсутствие утечки токена в 2xx-ветках, включая случай токена на границе обрезки. Итог: `ruff` OK, `pytest` 108 passed.


## Docs

- [x] **Шаг 8:** CHANGELOG + версии + moodle-api-notes + README (#21 truefalse).
  - **Слой:** Docs
  - **Файлы:** `CHANGELOG.md`, `moodle-code/public/local/mcp/version.php`, `mcp-server/pyproject.toml`, `mcp-server/src/moodle_mcp/__init__.py`, `.clinerules/moodle-api-notes.md`, `mcp-server/README.md`
  - **Точка правки:** новая секция `## [v0.4.2]`; bump версии; note о resource estimate; note о требовании `true`/`false`.
  - **Строк изменяется:** ~35 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - `version.php`: `$plugin->version = 2026121300`, `$plugin->release = '0.4.2'`.
    - `pyproject.toml`: `version = "0.4.2"`; `__init__.py`: `__version__ = "0.4.2"`.
    - `CHANGELOG.md`: #21 (validate_quiz_xml предупреждает о truefalse), #22 (resource estimate по тексту), #23/#24 (HTTP-диагностика redirect/wwwroot/enablewebservices + 401/403/404/5xx + санитизация), #25 (идемпотентный replace quiz/label).
    - `.clinerules/moodle-api-notes.md`: заменить note «для `resource` estimate = `filesize`» → «= `mb_strlen(extract_resource_text()->text)`, `0` при warning»; добавить факт «truefalse: тексты ответов строго `true`/`false`, иначе Moodle угадывает по порядку».
    - `mcp-server/README.md`: раздел `validate_quiz_xml`/`generate_quiz_xml` — требование `true`/`false` для truefalse.
  - **Зависимости:** шаги 1–7
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php admin/cli/upgrade.php --non-interactive` + `docker compose exec -T -w /var/www/moodle moodle php admin/cli/purge_caches.php` (меняется `version.php`) + `docker compose exec -T -w /var/www/moodle moodle php public/admin/tool/phpunit/cli/init.php`

## Итоговая проверка задачи

- `php -l` по всем файлам плагина (шаги 1–4).
- PHPUnit `public/local/mcp/tests/external_test.php` — полный прогон зелёный (+3 новых теста).
- `cd mcp-server && uv run ruff check . && uv run pytest` — зелёный (шаги 5–7, новые тесты #21/#23/#24).
- `CHANGELOG.md` + версии `0.4.2` (PHP + Python) актуализированы; `moodle-api-notes.md` и `README.md` обновлены.
- После каждого шага — `python3 .clinerules/tools/list_methods.py` до/после: список после = до + новый метод, без дублей/исчезновений.
- `NOTES.md` — держать ≤150 строк (сырые discoveries текущей задачи); подтверждённые факты промоутить в `.clinerules/moodle-api-notes.md`.

