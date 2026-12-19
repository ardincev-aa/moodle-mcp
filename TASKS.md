# Текущий план: Релиз v0.11.0 — закрытие регресса (#56/#59/#60/#61) + CI/CD + декомпозиция + релизная гигиена

## Этап 0 — Закрытие оставшихся багов регресса [блокирует остальной план]

- [x] **Шаг 1:** #61 — читать контент `page` из `$data->content` (строка), а не `$data->page['text']`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate/module_processor.php` (487 строк)
  - **Точка правки:** `module_processor::update_module()` — якорь; строка 343 — подсказка
  - **Строк изменяется:** ~5 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - Строку 343 заменить на `$currentpage = (string) ($data->content ?? '');` — контент `page` хранится в колонке `page.content` (string), возвращаемой `get_moduleinfo_data()` как `$data->content`; поля `$data->page` в этот момент НЕТ (это массив-редактор, который `page_update_instance()` читает уже после).
    - Строку 411 (`$data->page = ['text' => $content, 'format' => FORMAT_HTML, 'itemid' => 0];`) **не трогать** — `page_update_instance()` читает `$data->page['text']` → `$data->content`.
    - `intro` уже корректен: строка 342 читает `$data->intro` (колонка `page.intro`), merge-семантика на строке 360 сохраняет его при `null`. Явно `''` для `content`/`intro` по-прежнему очищает поле.
  - **Ядро к проверке (`search_moodle_core`):** `can_update_moduleinfo($cm)` / `get_moduleinfo_data($cm,$course)` (`course/modlib.php:604/853` — `$data` = instance-запись, `page.content` string, без `$data->page`); `page_update_instance()` (`mod/page/lib.php:161-162` — `$data->content = $data->page['text']`)
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/external/populate/module_processor.php`; `phpcbf --standard=moodle` + `phpcs --standard=moodle` (точечно); `vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [x] **Шаг 2:** #61 — PHPUnit-тесты сохранения `content`/`intro` у `page` и `externalurl` у `url`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/update_module_test.php` (374 строки, append)
  - **Точка правки:** новые методы класса (по якорю `update_module_test`)
  - **Строк изменяется:** ~60 (≤150)
  - **Модель:** local (тестовый файл не подпадает под `/split-file`)
  - **Риск:** low
  - **Контракт:**
    - page с непустыми `content`/`intro` обновляется только по `name`+`visible` → `content` и `intro` сохраняются (`$DB->get_field('page','content',['id'=>$cm->instance])` и `intro`).
    - `url` обновляется по `name`+`visible` без `externalurl` → `url.externalurl` сохраняется.
    - Явное изменение `content`/`intro`/`externalurl` обновляет поля.
    - Регресс: `test_update_page`, `test_update_url`, `test_update_book_with_chapters`, `test_update_sets_idnumber` зелёные.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 1
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [x] **Шаг 3:** #61 — pytest тест payload `update_module` + верификация юнит-тестов #56/#59/#60
  - **Слой:** Python
  - **Файлы:** `mcp-server/tests/test_update_module.py` (392 строки, append)
  - **Точка правки:** новые тест-методы (по якорю модуля)
  - **Строк изменяется:** ~40 (≤150)
  - **Модель:** local (тестовый файл)
  - **Риск:** low
  - **Контракт:**
    - `UpdateModuleSchema(cmid=…, name=…, visible=1)` не отправляет в WS пустые `content`/`intro`/`externalurl` (проверка `payload` после `_update_module_impl`, только `model_fields_set`).
    - Явно переданные `content`/`intro`/`externalurl` уходят как раньше.
    - Верифицировать, что тесты #56 (`_build_materials_text` обрезка первого блока), #59 (`_failure_from_warnings` → `errorcode`), #60 (`_check_shortanswer` warning) присутствуют и зелёные (при отсутствии — добавить).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет (выполняется параллельно шагу 2)
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [x] **Шаг 4:** #56/#59/#60 — пересборка контейнера `moodle-mcp` + smoke-проверка 4 кейсов на staging
  - **Слой:** Docs (деплой/верификация; исходники не меняются)
  - **Файлы:** нет (операционный шаг: `docker compose` + smoke-запросы)
  - **Точка правки:** — (инфраструктурный шаг)
  - **Строк изменяется:** 0
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:**
    - `docker compose -f docker-compose.staging.yml up -d --build moodle-mcp` — доставляем уже закоммиченные Python-фиксы #56/#59/#60.
    - PHP-фикс #61 виден без пересборки (код смонтирован): `docker compose -f docker-compose.staging.yml exec -T -w /var/www/moodle moodle php admin/cli/purge_caches.php`.
    - Smoke на `localhost:8081`: (1) `get_course_materials(max_chars=100)` single module → обрезка + `[TRUNCATED: ...]`; (2) `update_module(cmid=999999)` → `errorcode=updatemodnotfound`, без `repr`-словаря; (3) `generate_quiz_xml`/`validate_quiz_xml` shortanswer c пустым feedback → warning; (4) `update_module(page, name+visible)` → `content`/`intro` сохранены.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 1–3
  - **Проверка:** smoke-запросы (4 кейса) на staging; затем `docker compose -f docker-compose.staging.yml exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite` и `cd mcp-server && uv run pytest`

## Этап 1 (P0) — Автоматизация проверок в CI/CD

- [ ] **Шаг 5:** `.github/workflows/ci.yml` — три джобы (`python`, `php-static`, `phpunit-mysql`)
  - **Слой:** Docs (CI-воркфлоу)
  - **Файлы:** `.github/workflows/ci.yml` (новый, ~120 строк)
  - **Точка правки:** новый файл
  - **Строк изменяется:** ~120
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:**
    - `python`: `astral-sh/setup-uv@v5` → `uv sync --project mcp-server` → `uv run ruff check .` → `uv run pytest`.
    - `php-static`: checkout → `php -l` по `moodle-code/public/local/mcp/**/*.php`; `phpcs --standard=moodle` (moodle-cs) по файлам плагина.
    - `phpunit-mysql`: service-контейнер MySQL 8.4 → установка Moodle (config.php) → `php admin/tool/phpunit/cli/init.php` → `vendor/bin/phpunit --testsuite local_mcp_testsuite`.
    - Триггеры: `push` на `main` + `pull_request`; пути фильтруют `mcp-server/**` и `moodle-code/public/local/mcp/**`.
  - **Ядро к проверке (`search_moodle_core`):** нет (процедура настройки PHPUnit — по `docs/LOCAL_DEV.md`)
  - **Зависимости:** Этап 0 (нужен зелёный тестовый базис)
  - **Проверка:** `gh workflow run ci.yml` / ручной прогон Actions; YAML-валидация

- [ ] **Шаг 6:** гейт в `release-artifacts.yml` — сборка артефактов только после зелёного CI
  - **Слой:** Docs
  - **Файлы:** `.github/workflows/release-artifacts.yml` (61 строка)
  - **Точка правки:** job `release-assets` — добавить `needs: [ci]` / `workflow_run` на успешный `ci.yml`
  - **Строк изменяется:** ~15 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** сборка `local_mcp_*.zip` / wheel / Docker-образа выполняется только после успешного `ci.yml` (`workflow_run` по `completed` + `conclusion == 'success'` или `needs`). Дублирующий `release-plugin-zip.yml` — не блокирует.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 5
  - **Проверка:** YAML-валидация + ревью diff

- [ ] **Шаг 7:** PHPUnit-тест пограничных контрактов `update_module` для `page` (отсутствует / `null` / `""`)
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/tests/update_module_test.php` (append)
  - **Точка правки:** новые методы (по якорю класса)
  - **Строк изменяется:** ~50 (≤150)
  - **Модель:** local (тестовый файл)
  - **Риск:** low
  - **Контракт:** три состояния для `content`: поле отсутствует / `null` → контент сохраняется; `""` → очищается; непустое значение → обновляется. То же для `intro`. Фиксирует семантику «null=keep / ''=clear» на уровне WS-контракта.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 2 (дополняет #61-тесты)
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

## Этап 2 (P1) — Декомпозиция крупных файлов и статическая типизация

- [ ] **Шаг 8:** разбить `test_moodle_mcp.py` на тематические файлы
  - **Слой:** Python
  - **Файлы:** `mcp-server/tests/test_moodle_mcp.py` (4934 строки) → `test_quiz.py`, `test_import.py`, `test_materials.py`, `test_courses.py`, `test_transport.py`
  - **Точка правки:** структурная (через `.clinerules/workflows/split-file.md`)
  - **Строк изменяется:** перемещение (без потери тестов)
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** каждый новый файл импортирует общие фикстуры/хелперы (`Settings`, `MockTransport`, общие `OK_RESPONSE`); ни один тест не теряется; `pytest` зелёный.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** Этап 0
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest`

- [ ] **Шаг 9:** разбить `populate_course.php` по `split-file.md`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate_course.php` (1266 строк)
  - **Точка правки:** структурная (вынос групп методов в `classes/external/populate/`, тонкие обёртки в `populate_course`)
  - **Строк изменяется:** перемещение
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:** `SUPPORTED_MODS` уже в `module_processor`; вынести оставшиеся блоки оркестрации без изменения публичных сигнатур WS; сверка `list_methods.py` до/после (без дублей и исчезновений); `global $CFG;`/`global $DB;` в каждой извлечённой функции проверять вручную.
  - **Ядро к проверке (`search_moodle_core`):** нет (если трогаются вызовы ядра — сверять точечно)
  - **Зависимости:** Этап 0
  - **Проверка:** `python3 .clinerules/tools/list_methods.py moodle-code/public/local/mcp/classes/external/populate_course.php` до/после; `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`

- [ ] **Шаг 10:** `mypy` в dev-зависимости + вынос compat-импорта `MCPServer`/`FastMCP` в отдельный модуль
  - **Слой:** Python
  - **Файлы:** `mcp-server/pyproject.toml` (dev-группа), новый `mcp-server/src/moodle_mcp/_compat.py`, `mcp-server/src/moodle_mcp/server.py` (строки 33–36)
  - **Точка правки:** `server.py` — строки 33–36 (compat-импорт); `pyproject.toml` — `[dependency-groups].dev` + `[tool.mypy]`
  - **Строк изменяется:** ~30 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:** `_compat.py` с `try/except` импортом `MCPServer` (fallback `FastMCP as MCPServer`); `server.py` импортирует `from moodle_mcp._compat import MCPServer`; `mypy` в `dev`-зависимостях + `[tool.mypy]` посильно (`check_untyped_defs`); `uv run mypy src` проходит.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** Этап 0
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest && uv run mypy src`

## Этап 3 (P2) — Воспроизводимость Docker-сборки и релизная гигиена

- [ ] **Шаг 11:** пиннинг версий (`moodle-cs`, Composer, Python) в `Dockerfile` + `HEALTHCHECK` для `streamable-http`
  - **Слой:** Docs (Docker)
  - **Файлы:** `mcp-server/Dockerfile` (~26 строк), `moodle-code/Dockerfile`
  - **Точка правки:** `mcp-server/Dockerfile` — base image / `HEALTHCHECK`; `moodle-code/Dockerfile` — `moodle-cs` + `composer` installer
  - **Строк изменяется:** ~30 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:** зафиксировать версию `moodle-cs` в `composer create-project`, версию Composer installer (по checksum), Python base-образ (`ghcr.io/astral-sh/uv`) по digest/конкретному тегу; `HEALTHCHECK` в `mcp-server/Dockerfile` (curl `/mcp` или health-эндпоинт streamable-http); `uv.lock` уже зафиксирован.
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `docker compose build moodle-mcp` + `docker compose up -d moodle-mcp` → контейнер `healthy`

- [ ] **Шаг 12:** автоматическая сверка версий `pyproject.toml` ↔ `version.php` + генерация release notes из `CHANGELOG.md`
  - **Слой:** Docs (release bookkeeping)
  - **Файлы:** новый скрипт сверки (`.github/scripts/check_versions.py`), `.github/workflows/release-artifacts.yml` (генерация body), `CHANGELOG.md`
  - **Точка правки:** новый скрипт + шаг в release-воркфлоу
  - **Строк изменяется:** ~40 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** скрипт парсит `mcp-server/pyproject.toml` (`project.version`) и `moodle-code/public/local/mcp/version.php` (`$plugin->release`), падает (exit≠0) при расхождении; release notes — из последней секции `CHANGELOG.md` в body GitHub Release (шаг в `release-artifacts.yml`).
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаг 6
  - **Проверка:** прогнать скрипт на текущих версиях (`0.10.4` ↔ `2026121902`), ревью diff
