"""Тесты материалов курса (list_course_materials, get_course_materials) — без сети.

Реальные Moodle и внешняя LLM не нужны: транспорт подменяется в чистых impl-функциях.

@package mcp-server"""

from __future__ import annotations

from urllib.parse import parse_qsl

import httpx

from helpers import make_settings
from moodle_mcp.course_schema import (
    CourseSectionSchema,
    PageModule,
    markdown_to_html,
    sanitize_html_fragment,
    section_to_payload,
)
from moodle_mcp.server import (
    _get_course_materials_impl,
    _list_course_materials_impl,
    get_course_materials,
)


def test_list_course_materials_success() -> None:
    """Форма запроса содержит courseid, ответ — структура курса с modules."""

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        assert request.url.path == "/webservice/rest/server.php"
        assert form["wsfunction"] == "local_mcp_get_course_structure"
        assert form["courseid"] == "2"
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "fullname": "Курс",
                "shortname": "K",
                "idnumber": "",
                "sections": [
                    {
                        "sectionid": 1,
                        "section": 1,
                        "name": "S1",
                        "summary": "",
                        "visible": 1,
                        "available": True,
                        "modules": [
                            {
                                "cmid": 10,
                                "modname": "page",
                                "name": "P",
                                "visible": 1,
                                "url": "",
                                "uservisible": True,
                                "supported": True,
                                "char_count_estimate": 12,
                                "idnumber": "",
                                "is_system": False,
                            }
                        ],
                    }
                ],
            },
        )

    result = _list_course_materials_impl(
        make_settings(),
        2,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["sections"][0]["modules"][0]["cmid"] == 10


def test_list_course_materials_numeric_string_courseid() -> None:
    """Числовая строка courseid приводится к int без запроса local_mcp_find_courses."""

    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        calls.append(form["wsfunction"])
        # Числовой идентификатор не требует поиска курса по shortname.
        assert form["wsfunction"] == "local_mcp_get_course_structure"
        assert form["courseid"] == "2"
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "fullname": "Курс",
                "shortname": "K",
                "idnumber": "",
                "sections": [],
            },
        )

    result = _list_course_materials_impl(
        make_settings(),
        "2",
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert calls == ["local_mcp_get_course_structure"]


def test_get_course_materials_success() -> None:
    """Форма запроса содержит courseid и cmids[i], материалы собраны."""

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        assert request.url.path == "/webservice/rest/server.php"
        assert form["wsfunction"] == "local_mcp_get_module_content"
        assert form["courseid"] == "2"
        assert form["cmids[0]"] == "10"
        assert form["cmids[1]"] == "11"
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "modules": [
                    {
                        "cmid": 10,
                        "modname": "page",
                        "name": "P1",
                        "content": "Текст страницы 1.",
                        "format": "markdown",
                        "truncated": False,
                        "warnings": [],
                    },
                    {
                        "cmid": 11,
                        "modname": "label",
                        "name": "L1",
                        "content": "Метка курса.",
                        "format": "markdown",
                        "truncated": False,
                        "warnings": [],
                    },
                ],
                "warnings": [],
            },
        )

    result = _get_course_materials_impl(
        make_settings(),
        2,
        [10, 11],
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert "## " in result["materials"]
    assert "cmid=" in result["materials"]
    assert result["truncated"] is False
    assert result["omitted_cmids"] == []
    # Без обрезки total_chars — это ровно длина собранного текста (разделители не удваиваются).
    assert result["total_chars"] == len(result["materials"])
    assert result["returned_chars"] == len(result["materials"])
    assert "\n\n\n\n##" not in result["materials"]


def test_get_course_materials_truncation() -> None:
    """При max_chars=50 первый модуль обрезается по остатку, второй пропускается."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "modules": [
                    {
                        "cmid": 10,
                        "modname": "page",
                        "name": "A",
                        "content": "А" * 100,
                        "format": "markdown",
                        "truncated": False,
                        "warnings": [],
                    },
                    {
                        "cmid": 11,
                        "modname": "label",
                        "name": "B",
                        "content": "Б" * 200,
                        "format": "markdown",
                        "truncated": False,
                        "warnings": [],
                    },
                ],
                "warnings": [],
            },
        )

    result = _get_course_materials_impl(
        make_settings(),
        2,
        [10, 11],
        max_chars=50,
        moodle_transport=httpx.MockTransport(handler),
    )
    # Блок = '\n\n## [modname] name (cmid=X)\n' + content; разделитель '\n\n' уже входит
    # в блок, поэтому полный total — это просто сумма длин блоков всех полученных модулей.
    block_a = len("\n\n## [page] A (cmid=10)\n") + 100
    block_b = len("\n\n## [label] B (cmid=11)\n") + 200
    header_a = len("\n\n## [page] A (cmid=10)\n")
    assert result["truncated"] is True
    assert result["omitted_cmids"] == [11]
    assert "[TRUNCATED" in result["materials"]
    # Первый модуль обрезается по остатку бюджета (#56), второй в лимит не влезает.
    assert "Б" not in result["materials"]
    # Остаток бюджета = max_chars - заголовок блока; контент обрезан ровно до него.
    assert result["modules"][0]["content"] == "А" * (50 - header_a)
    assert "А" * (50 - header_a) in result["materials"]
    assert result["returned_chars"] == len(result["materials"])
    # total_chars — полный объём всех модулей до обрезки (контракт #56).
    assert result["total_chars"] == block_a + block_b
    # В маркере пропущенных модулей — реальный общий объём и усечённый показ.
    assert f"показано {50} из {block_a + block_b} символов" in result["materials"]
    # Частично обрезанный модуль отражается в modules: content урезан, truncated=True.
    assert result["modules"][0]["truncated"] is True
    assert result["modules"][1]["truncated"] is False


def test_get_course_materials_single_module_truncated_by_max_chars() -> None:
    """#56: единственный большой модуль при малом max_chars обрезается, а не уходит целиком."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "modules": [
                    {
                        "cmid": 10,
                        "modname": "page",
                        "name": "Big",
                        "content": "X" * 500,
                        "format": "markdown",
                        "truncated": False,
                        "warnings": [],
                    },
                ],
                "warnings": [],
            },
        )

    result = _get_course_materials_impl(
        make_settings(),
        2,
        [10],
        max_chars=100,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    header = len("\n\n## [page] Big (cmid=10)\n")
    # Контент обрезан до остатка бюджета за вычетом заголовка блока.
    assert result["truncated"] is True
    assert result["omitted_cmids"] == []
    assert "X" * 500 not in result["materials"]
    assert "X" * (100 - header) in result["materials"]
    assert "обрезан до" in result["materials"]
    assert result["returned_chars"] == len(result["materials"])
    # total_chars — полный объём модуля до обрезки (контракт #56).
    assert result["total_chars"] == header + 500
    # Модуль в ответе — с обрезанным контентом и truncated=True.
    assert result["modules"][0]["truncated"] is True
    assert result["modules"][0]["content"] == "X" * (100 - header)


def test_build_materials_text_no_partial_truncation_for_html() -> None:
    """#69: HTML-модуль (format='html') не обрезается частично — уходит в omitted_cmids."""
    from moodle_mcp.server import _build_materials_text

    html_module = {
        "cmid": 10,
        "modname": "page",
        "name": "HTML-страница",
        "content": "<h2>Заголовок</h2>" + "<p>Текст</p>" * 50,
        "format": "html",
        "truncated": False,
        "warnings": [],
    }
    text_module = {
        "cmid": 11,
        "modname": "page",
        "name": "Обычная страница",
        "content": "Текст" * 50,
        "format": "markdown",
        "truncated": False,
        "warnings": [],
    }
    # max_chars мал: HTML-модуль не влезает целиком и не должен обрезаться частично.
    text, truncated, omitted, partial = _build_materials_text(
        [html_module, text_module], max_chars=100
    )
    # Ни один модуль не попал в текст (HTML не обрезаем, следующий — после break),
    # но обрезка была полной: truncated=True, все cmid'ы в omitted, partial пуст (#69).
    assert truncated is True
    assert omitted == [10, 11]
    assert partial == {}  # частичной обрезки нет
    assert "<h2>Заголовок</h2>" not in text  # контент HTML-модуля не попал в текст
    assert "[TRUNCATED:" in text
    assert "10, 11" in text
    assert "отдельным батчем" in text


def test_build_materials_text_empty_modules_returns_no_truncation() -> None:
    """#69: пустой список modules сохраняет прежний возврат без обрезки."""
    from moodle_mcp.server import _build_materials_text

    text, truncated, omitted, partial = _build_materials_text([], max_chars=100)
    assert text == ""
    assert truncated is False
    assert omitted == []
    assert partial == {}


def test_get_course_materials_raw_html_passes_flag() -> None:
    """#69: raw_html=True уходит в WS-запрос как raw_html=1 (PARAM_BOOL)."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured.update(dict(parse_qsl(request.content.decode())))
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "modules": [],
                "warnings": [],
            },
        )

    result = _get_course_materials_impl(
        make_settings(),
        2,
        [10],
        raw_html=True,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert captured["wsfunction"] == "local_mcp_get_module_content"
    assert captured["raw_html"] == "1"


def test_get_course_materials_non_int_cmid() -> None:
    """cmids со строкой вместо числа — controlled-ошибка без сети."""

    def handler(request: httpx.Request) -> httpx.Response:
        raise AssertionError("При невалидном cmids сеть не должна вызываться")

    result = _get_course_materials_impl(
        make_settings(),
        2,
        ["abc"],
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "cmids" in result["error"]


def test_get_course_materials_invalid_max_chars() -> None:
    """max_chars <= 0 — controlled-ошибка без сети."""

    def handler(request: httpx.Request) -> httpx.Response:
        raise AssertionError("При невалидном max_chars сеть не должна вызываться")

    result = _get_course_materials_impl(
        make_settings(),
        2,
        [10],
        max_chars=0,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "max_chars" in result["error"].lower()


def test_get_course_materials_all_cmids_missing() -> None:
    """Все cm_ids отсутствуют в курсе: success=true, пустые materials и предупреждения.

    PHP отвечает на неизвестный cmid заглушкой (modname='', warningcode='cmnotfound').
    Такая заглушка не должна превращаться в пустой блок '## []  (cmid=...)' в materials.
    """

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "modules": [
                    {
                        "cmid": 999999,
                        "modname": "",
                        "name": "",
                        "content": "",
                        "format": "text",
                        "truncated": False,
                        "warnings": [
                            {
                                "item": "999999",
                                "warningcode": "cmnotfound",
                                "message": "Course module was not found in this course.",
                            },
                        ],
                    },
                ],
                "warnings": [],
            },
        )

    result = _get_course_materials_impl(
        make_settings(),
        2,
        [999999],
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["materials"] == ""
    assert result["total_chars"] == 0
    assert result["returned_chars"] == 0
    assert result["truncated"] is False
    assert result["omitted_cmids"] == []
    assert result["modules"] == []
    # Ненайденный cmid виден в предупреждениях, иначе потеря была бы молчаливой.
    assert [w["warningcode"] for w in result["warnings"]] == ["cmnotfound"]
    assert result["warnings"][0]["item"] == "999999"


def test_get_course_materials_partially_missing_cmids() -> None:
    """Найденный модуль попадает в materials, ненайденный — только в warnings."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "modules": [
                    {
                        "cmid": 10,
                        "modname": "page",
                        "name": "P1",
                        "content": "Текст страницы.",
                        "format": "markdown",
                        "truncated": False,
                        "warnings": [],
                    },
                    {
                        "cmid": 999999,
                        "modname": "",
                        "name": "",
                        "content": "",
                        "format": "text",
                        "truncated": False,
                        "warnings": [
                            {
                                "item": "999999",
                                "warningcode": "cmnotfound",
                                "message": "Course module was not found in this course.",
                            },
                        ],
                    },
                ],
                "warnings": [],
            },
        )

    result = _get_course_materials_impl(
        make_settings(),
        2,
        [10, 999999],
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert [m["cmid"] for m in result["modules"]] == [10]
    assert "Текст страницы." in result["materials"]
    assert "999999" not in result["materials"]
    block = "\n\n## [page] P1 (cmid=10)\n" + "Текст страницы."
    assert result["total_chars"] == len(block)
    assert result["total_chars"] == len(result["materials"])
    assert [w["warningcode"] for w in result["warnings"]] == ["cmnotfound"]


def test_get_course_materials_docstring_mentions_quiz() -> None:
    """Docstring публичного инструмента перечисляет quiz среди читаемых типов."""

    doc = get_course_materials.__doc__ or ""
    assert "quiz" in doc


def test_markdown_to_html_formats_and_sanitizes() -> None:
    """Жирный текст и списки конвертируются; script/onclick вырезаются nh3."""
    html = markdown_to_html("**Важно**\n\n- пункт 1\n- пункт 2")
    assert "<strong>Важно</strong>" in html
    assert "<li>пункт 1</li>" in html

    clean = markdown_to_html('<script>alert(1)</script><a href="#" onclick="x()">ссылка</a>')
    assert "<script" not in clean
    assert "alert" not in clean
    assert "onclick" not in clean


def test_markdown_to_html_strips_js_tabs_and_anchor_symbols() -> None:
    """Табуляции перед списками и ¶ из Wiki.js не превращаются в <pre><code>."""
    md = "3.1. УСТАНОВКА ПЛАГИНА LOCAL_MCP¶\n\n\t* СПОСОБ А — ЧЕРЕЗ ВЕБ-ИНТЕРФЕЙС"
    html = markdown_to_html(md)
    assert "<ul>" in html
    assert "<li>СПОСОБ А — ЧЕРЕЗ ВЕБ-ИНТЕРФЕЙС</li>" in html
    assert "<pre>" not in html
    assert "<code>" not in html
    assert "¶" not in html


def test_markdown_to_html_keeps_fenced_code_block() -> None:
    """Отступы внутри явного fenced code block сохраняются, <pre><code> остаётся."""
    md = "```python\n\tprint(1)\n```"
    html = markdown_to_html(md)
    assert "<pre>" in html
    assert "<code" in html
    assert "\tprint(1)" in html or "print(1)" in html


def test_list_course_materials_resolves_shortname() -> None:
    """courseid по shortname резолвится через find_courses, затем читается структура."""
    functions: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        functions.append(form["wsfunction"])
        if form["wsfunction"] == "local_mcp_find_courses":
            assert form["query"] == "my-course"
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courses": [
                        {
                            "id": 4,
                            "shortname": "my-course",
                            "fullname": "Мой курс",
                            "categoryid": 1,
                            "categoryname": "Категория",
                            "visible": True,
                        },
                    ],
                    "total": 1,
                    "has_more": False,
                    "warnings": [],
                },
            )
        assert form["wsfunction"] == "local_mcp_get_course_structure"
        assert form["courseid"] == "4"
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 4,
                "fullname": "Мой курс",
                "shortname": "my-course",
                "idnumber": "",
                "sections": [
                    {
                        "sectionid": 1,
                        "section": 0,
                        "name": "Общее",
                        "summary": "",
                        "visible": 1,
                        "available": True,
                        "modules": [],
                    }
                ],
            },
        )

    result = _list_course_materials_impl(
        make_settings(),
        "my-course",
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["courseid"] == 4
    assert result["sections"][0]["name"] == "Общее"
    assert functions == ["local_mcp_find_courses", "local_mcp_get_course_structure"]


def test_list_course_materials_shortname_not_found() -> None:
    """Несуществующий shortname — ToolFailure; структура курса не запрашивается."""
    functions: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        functions.append(form["wsfunction"])
        return httpx.Response(
            200,
            json={"success": True, "courses": [], "total": 0, "has_more": False, "warnings": []},
        )

    result = _list_course_materials_impl(
        make_settings(),
        "missing",
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "не найден" in result["error"]
    assert functions == ["local_mcp_find_courses"]


def test_get_course_materials_resolves_shortname() -> None:
    """courseid по shortname резолвится, get_module_content вызывается с int id."""
    functions: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        functions.append(form["wsfunction"])
        if form["wsfunction"] == "local_mcp_find_courses":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courses": [
                        {
                            "id": 4,
                            "shortname": "my-course",
                            "fullname": "Мой курс",
                            "categoryid": 1,
                            "categoryname": "Категория",
                            "visible": True,
                        },
                    ],
                    "total": 1,
                    "has_more": False,
                    "warnings": [],
                },
            )
        assert form["wsfunction"] == "local_mcp_get_module_content"
        assert form["courseid"] == "4"
        assert form["cmids[0]"] == "10"
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 4,
                "modules": [
                    {
                        "cmid": 10,
                        "modname": "page",
                        "name": "P1",
                        "content": "Текст страницы.",
                        "format": "markdown",
                        "truncated": False,
                        "warnings": [],
                    },
                ],
                "warnings": [],
            },
        )

    result = _get_course_materials_impl(
        make_settings(),
        "my-course",
        [10],
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["courseid"] == 4
    assert "Текст страницы." in result["materials"]
    assert functions == ["local_mcp_find_courses", "local_mcp_get_module_content"]


def test_get_course_materials_max_chars_over_cap_rejected() -> None:
    """max_chars=200001 -> ToolFailure без сетевых вызовов."""

    def handler(request: httpx.Request) -> httpx.Response:
        raise AssertionError("При превышении cap max_chars сеть не должна вызываться")

    result = _get_course_materials_impl(
        make_settings(),
        2,
        [10],
        max_chars=200001,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "max_chars" in result["error"].lower()


def test_sanitize_html_fragment_preserves_img_and_pluginfile() -> None:
    """#69: sanitize_html_fragment сохраняет <img> с pluginfile-src и разрешённые атрибуты."""
    fragment = (
        "<p>Рисунок:</p>"
        '<img src="https://moodle.test/pluginfile.php/1234/mod_page/content/4/scheme.png"'
        ' alt="Схема" width="320">'
    )
    clean = sanitize_html_fragment(fragment)
    assert "<img" in clean
    assert "pluginfile.php/1234/mod_page/content/4/scheme.png" in clean
    assert 'alt="Схема"' in clean
    assert "<p>Рисунок:</p>" in clean


def test_sanitize_strips_script_onerror_javascript_data() -> None:
    """#69: script, onerror и javascript:-ссылки вырезаются sanitize_html_fragment."""
    fragment = (
        '<script>alert(1)</script>'
        '<img src="x.png" onerror="alert(2)">'
        '<a href="javascript:alert(3)">ссылка</a>'
    )
    clean = sanitize_html_fragment(fragment)
    assert "<script" not in clean
    assert "alert" not in clean
    assert "onerror" not in clean
    assert "javascript:" not in clean


def test_section_to_payload_html_content_format() -> None:
    """#69: PageModule с content_format='html' — контент уходит HTML без Markdown-конверсии."""
    section = CourseSectionSchema(
        sectionnum=1,
        name="Раздел",
        modules=[
            PageModule(
                type="page",
                name="Страница",
                content="<h2>Заголовок</h2><p>**не** рендерить</p>",
                content_format="html",
            )
        ],
    )
    payload = section_to_payload(section)
    modules = payload["modules"]
    assert isinstance(modules, list)
    module = modules[0]
    assert isinstance(module, dict)
    assert module["modname"] == "page"
    content = str(module["content"])
    assert "<h2>Заголовок</h2>" in content
    assert "<strong>" not in content
    assert "**не**" in content
