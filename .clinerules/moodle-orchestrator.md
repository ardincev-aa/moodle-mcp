# Инструкция агента-оркестратора Moodle MCP (HTML-контент, v0.12.0)

Краткое правило выбора формата при сборке/обновлении/чтении материалов курса через MCP-сервер `moodle-mcp`.

## Когда включать HTML-режим
- **Сложная вёрстка, изображения, таблицы, вложенные блоки** (`<img>`, `<figure>`, `<table>`, `<div>`/`<span>` с классами, `<sup>`/`<sub>`): используй `content_format="html"` (запись) и `raw_html=True` (чтение).
- **Простой текст / обычный Markdown** — оставляй дефолт `content_format="markdown"`, `raw_html=False` (обратная совместимость).
- Изображения в Moodle-разметке — ссылка `src="@@PLUGINFILE@@/<файл>"`: при записи `content_format="html"` она сохраняется; сам файл прикрепляется штатным путём (draft-зона/редактор модуля).

## Запись (`build_or_update_course`, `update_module`)
- `PageModule`, `LabelModule`, `BookChapterSchema` и `UpdateModuleSchema`: поле `content_format: "markdown" | "html"` (default `"markdown"`). Применяется только к `content` (label — `content`) и к главам книги; `intro`/`summary` **всегда** Markdown→HTML.
- При `content_format="html"` текст проходит только санитайзер (`nh3.clean()` по whitelist) без Markdown-конвертации. Разрешены `img` (`src/alt/title/width/height/class/id/loading`), `div/span/figure/figcaption`, `table/th/td`, `sup/sub/s/u/small/mark`, списки/`kbd`/`samp`; `javascript:`/`data:`/`<script>`/`on*` вырезаются. Не полагайся на запрещённые атрибуты — они будут удалены.
- `resource`/`url`/`quiz`/`assign` HTML-режим не поддерживают (формат не применяется).
- Обновление глав `book` — **in-place** по `pagenum`: id глав и файлы `mod_book/chapter/<id>` (`@@PLUGINFILE@@`) сохраняются; лишние главы удаляются со своими файлами.

## Чтение (`get_course_materials`)
- `get_course_materials(courseid, cmids, max_chars=60000, raw_html=True)` → `page`/`label`/главы `book` возвращаются HTML-разметкой с `format="html"` (заголовки глав `<h2>`/`<h3>`); прочие типы не меняются.
- При `format="html"` частичная обрезка по `max_chars` отключена: модуль, который не влезает целиком, уходит в `omitted_cmids` (разметка не рвётся). Увеличивай `max_chars` или запрашивай модули по частям.
- Если нужен обычный текст для рассуждений LLM — читай с `raw_html=False` (дефолт).

## Ограничения и риски
- HTML-разметка не гарантирует полный перенос стилей: `<style>`, `<script>`, HTML-комментарии и base64 `data:`-URI вырезаются.
- Возвращаемый `content` при `raw_html=True` — «как сохранено в Moodle», без рендера темы платформы.
