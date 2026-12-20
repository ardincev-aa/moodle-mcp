# Текущий план: Issue #69 — сохранение HTML-вёрстки, изображений @@PLUGINFILE@@ и режим raw_html
**Issue:** #69

> Версия: **v0.12.0** (minor — необязательные входные параметры + новое значение `format='html'` в ответе; обратная совместимость дефолтами `raw_html=False`, `content_format='markdown'`).
> Ключевые решения:
> - `raw_html` — только HTML-тела: `page.content`, `label.intro`, главы `book` (`format='html'`); `resource`/`url`/`quiz`/`assign` не меняются. `page.intro` в WS `get_module_content` сейчас не читается вовсе — вне scope (при необходимости — отдельная доработка схемы ответа).
> - При `format='html'` частичная обрезка по `max_chars` отключается (не рвём разметку) — не влезающие модули целиком уходят в `omitted_cmids`.
> - `content_format` управляет только `content`/главами; `intro`/`summary` остаются Markdown→HTML.
> - `@@PLUGINFILE@@` переживает `nh3.clean` как относительный URL (проверено на `nh3 0.3.8`); `javascript:`/`data:`/`<script>`/`on*` вырезаются.

- [x] **Шаг 1:** Python — санитайзер + `content_format` (путь записи)
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/course_schema.py` (392 строки), `mcp-server/src/moodle_mcp/course_tools.py` (666 строк)
  - **Точка правки:** `ALLOWED_TAGS`/`ALLOWED_ATTRS` (строки 20–48); `sanitize_html_fragment()` (84–86); `BookChapterSchema`/`LabelModule`/`PageModule` (89–114); `section_to_payload()` (270–386); `course_tools.py` `UpdateModuleSchema` (337–371), `_update_module_impl()` (373–455)
  - **Строк изменяется:** ~65 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - `ALLOWED_TAGS += {img, div, span, figure, figcaption, sup, sub, s, u, small, mark, dl, dt, dd, kbd, samp}`
    - `ALLOWED_ATTRS` → `img:{src,alt,title,width,height,class,id,loading}`, `a:{href,title,target,rel,class}`, `div/span/figure/figcaption:{class,id}`, `table:{class}`, `th:{scope,colspan,rowspan,class}`, `td:{colspan,rowspan,class}`
    - `ContentFormat = Literal["markdown", "html"]`; `render_content(text: str, content_format: ContentFormat = "markdown") -> str`
    - `PageModule.content_format` / `LabelModule.content_format` / `BookChapterSchema.content_format` (default `"markdown"`)
    - `section_to_payload()`: `content`/главы через `render_content(...)`; `intro`/`summary` — без изменений (`markdown_to_html`)
    - `UpdateModuleSchema.content_format: ContentFormat = "markdown"`; `_update_module_impl()`: `content`/`chapters[].content` через `render_content(...)`
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest` (тесты: `test_sanitize_html_fragment_preserves_img_and_pluginfile`, `test_sanitize_strips_script_onerror_javascript_data`, `test_section_to_payload_html_content_format`, `test_update_module_html_content_format_sends_raw_html`, `test_update_module_default_markdown_regression` — в `tests/test_materials.py`, `tests/test_update_module.py`, `tests/test_courses.py`)

- [x] **Шаг 2:** Python — чтение `raw_html`
  - **Слой:** Python
  - **Файлы:** `mcp-server/src/moodle_mcp/moodle_client.py` (961 строка), `mcp-server/src/moodle_mcp/server.py` (1086 строк)
  - **Точка правки:** `MoodleClient.get_module_content()` (492–520); `_build_materials_text()` (249–315); `_get_course_materials_impl()` (405–497); MCP-инструмент `get_course_materials()` (631–645)
  - **Строк изменяется:** ~35 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:**
    - `MoodleClient.get_module_content(courseid, cmids, raw_html: bool = False) -> ModuleContentResult`; payload `raw_html` (через `normalize_ws_bool`)
    - `_get_course_materials_impl(..., raw_html: bool = False)`; MCP-инструмент `get_course_materials(courseid, cmids, max_chars=DEFAULT_MAX_CHARS, raw_html=False)`
    - `_build_materials_text()`: при `module["format"] == "html"` **не** выполнять частичную обрезку `content.strip()[:keep]` — модуль целиком уходит в `omitted_cmids`
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `cd mcp-server && uv run ruff check . && uv run pytest` (тесты: `test_client_get_module_content_raw_html_param`, `test_get_course_materials_raw_html_passes_flag`, `test_build_materials_text_no_partial_truncation_for_html` — в `tests/test_materials.py`, `tests/test_transport.py`)

- [x] **Шаг 3:** PHP — `content_helper::html_to_safe_fragment()`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/content_helper.php` (372 строки)
  - **Точка правки:** `content_helper::html_to_clean_text()` (60–75) → рядом новый метод
  - **Строк изменяется:** ~25 (≤150)
  - **Модель:** local
  - **Риск:** low
  - **Контракт:** `content_helper::html_to_safe_fragment(string $html): string` — та же regex-чистка `<style>`/`<script>`/HTML-комментариев/`data:`-URI, но **без** `html_to_text()` — возвращает HTML-разметку
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** нет
  - **Проверка:** `docker compose exec -T -w /var/www/moodle moodle php -l public/local/mcp/classes/content_helper.php` → `phpcbf`/`phpcs --standard=moodle` → PHPUnit (сюит `local_mcp_testsuite`); тест в `tests/content_test.php`

- [x] **Шаг 4:** PHP — `get_module_content` параметр `raw_html` + `format='html'`
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/get_module_content.php` (779 строк) + `tests/content_test.php` (1132 строки, тест)
  - **Точка правки:** `execute_parameters()` (61–71); `module_content_structure()` (95–106); `execute()` (115–330); `read_book_chapters()` (498–525)
  - **Строк изменяется:** ~70 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** medium
  - **Контракт:**
    - `execute_parameters()`: `'raw_html' => new external_value(PARAM_BOOL, ..., VALUE_DEFAULT, false)`; `execute(int $courseid, array $cmids = [], bool $raw_html = false)`
    - `module_content_structure()`: `format` — `PARAM_ALPHA`, описание `text|markdown|html`
    - dispatch `page`→`html_to_safe_fragment($page->content)`; `label`→`html_to_safe_fragment($label->intro)`; `book`→`read_book_chapters($cm, $rawhtml)` (`<h2>`/`<h3>`+html); `format='html'`
    - `read_book_chapters(\core_course\cm_info $cm, bool $rawhtml = false): array`
  - **Ядро к проверке (`search_moodle_core`):** нет (используется собственный `content_helper`; `PARAM_BOOL`/`PARAM_ALPHA` — известны)
  - **Зависимости:** шаг 3
  - **Проверка:** `php -l` → `phpcbf`/`phpcs --standard=moodle` → `docker compose exec -T -w /var/www/moodle moodle vendor/bin/phpunit --testsuite local_mcp_testsuite`; тесты: `test_get_module_content_raw_html_page/label/book_*`, `test_get_module_content_raw_html_strips_script_and_style`, `test_get_module_content_default_format_unchanged`

- [x] **Шаг 5:** PHP — не удалять файлы `mod_book`/`chapter` при обновлении глав
  - **Слой:** PHP
  - **Файлы:** `moodle-code/public/local/mcp/classes/external/populate/book_helper.php` (215 строк) + `tests/populate_course_test.php` / `tests/update_module_test.php` (тесты)
  - **Точка правки:** `book_helper::sync_book_chapters()` (132–214); также `module_processor::update_module()` — проверить, что файлы `mod_page` (`content`/`intro`) не трогаются
  - **Строк изменяется:** ~60 (≤150)
  - **Модель:** [CLOUD]
  - **Риск:** high
  - **Контракт:**
    - `sync_book_chapters()`: заменить delete-all + insert-all на **in-place** обновление по `pagenum` — сохранять `book_chapters.id` (и файлы `mod_book`/`chapter`/<id> + `@@PLUGINFILE@@`), delta-insert новых и delta-delete лишних (с чисткой файлов только удаляемых глав)
    - `page`/`label`: файлы `mod_page`/`content`,`intro` не удаляются (`introeditor`/`page` с `itemid => 0` → `file_save_draft_area_files` no-op) — закрепить регрессионным тестом, код не меняется
  - **Ядро к проверке (`search_moodle_core`):** `mod/book` filearea `chapter` (itemid = id главы, component `mod_book`); `\mod_book\event\chapter_updated` (проверить наличие, иначе только `chapter_created`/`chapter_deleted`); `file_storage::delete_area_files()` (уже в коде)
  - **Зависимости:** нет
  - **Проверка:** `php -l` → `phpcbf`/`phpcs --standard=moodle` → PHPUnit (сюит `local_mcp_testsuite`); тест: `test_update_book_preserves_chapter_files_and_pluginfile`

- [x] **Шаг 6:** Docs — версия `0.12.0`, CHANGELOG, API.md, инструкция оркестратора, гигиена заметок
  - **Слой:** Docs
  - **Файлы:** `moodle-code/public/local/mcp/version.php` (31 строка), `mcp-server/pyproject.toml`, `mcp-server/src/moodle_mcp/__init__.py` (3 строки), `mcp-server/uv.lock`, `CHANGELOG.md`, `docs/API.md`, `docs/tasks-archive.md`, `.clinerules/moodle-api-notes.md`, `NOTES.md`
  - **Точка правки:** `version.php` `$plugin->version`/`release`; `__init__.py` `__version__`
  - **Строк изменяется:** ~40 (docs — не лимитируется)
  - **Модель:** [CLOUD]
  - **Риск:** low
  - **Контракт:** `$plugin->version = 2026122003`, `release = '0.12.0'`; `pyproject.toml`/`__init__.py`/`uv.lock` → `0.12.0`; `CHANGELOG [0.12.0]`; `docs/API.md` — новые параметры + `format='html'`; инструкция оркестратора (файл `.agents/rules/moodle-orchestrator.md` в репо **отсутствует** — создать или обновить эквивалент в `.clinerules/`) — правило «сложная вёрстка/изображения → `raw_html=True` + `content_format="html"`»; перенести `[x]`-шаги в `tasks-archive.md`, сбросить `NOTES.md`
  - **Ядро к проверке (`search_moodle_core`):** нет
  - **Зависимости:** шаги 1–5
  - **Проверка:** `python3 .clinerules/tools/list_methods.py` (структурная целостность); `uv lock --check`; `ruff + pytest`; PHPUnit; `git status --short`
