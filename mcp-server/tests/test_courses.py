"""Тесты курсов и модулей (course_schema, populate_course, upload_course_resource) — без сети.

Реальные Moodle и внешняя LLM не нужны: транспорт подменяется в чистых impl-функциях.

@package mcp-server"""

from __future__ import annotations

import asyncio
import base64
from pathlib import Path
from urllib.parse import parse_qsl

import httpx
import pytest
from pydantic import ValidationError

from helpers import (
    VALID_XML,
    _build_course_mock_transport,
    _input_schema,
    _StubCourseClient,
    make_settings,
)
from moodle_mcp.course_schema import (
    AssignModule,
    BookChapterSchema,
    BookModule,
    CourseSchema,
    CourseSectionSchema,
    LabelModule,
    QuizModule,
    ResourceModule,
    UrlModule,
    section_to_payload,
)
from moodle_mcp.course_tools import (
    _decode_resource_content,
    _read_resource_file,
)
from moodle_mcp.moodle_client import (
    DeleteEmptySectionsResult,
    MoodleApiError,
    MoodleClient,
    Settings,
)
from moodle_mcp.server import (
    _build_or_update_course_impl,
    _delete_empty_sections_impl,
    _find_courses_impl,
    _list_course_materials_impl,
    _resolve_course_id,
    _upload_course_resource_impl,
    build_or_update_course,
    cleanup_empty_sections,
    find_courses,
    mcp,
)


def test_course_schema_valid_parses() -> None:
    """Полная валидная схема парсится без ошибок."""
    schema = CourseSchema.model_validate(
        {
            "shortname": "course-1",
            "fullname": "Тестовый курс",
            "summary": "**Привет**",
            "sections": [
                {
                    "sectionnum": 0,
                    "name": "Введение",
                    "modules": [
                        {"type": "label", "content": "# Привет"},
                        {
                            "type": "quiz",
                            "name": "Тест",
                            "question_ids": [5, 6],
                            "maxgrade": 10.0,
                        },
                    ],
                }
            ],
        }
    )
    assert schema.shortname == "course-1"


def test_course_schema_invalid_rejected() -> None:
    """Невалидные схемы → ValidationError."""
    # Пустой shortname (strip_required_text / min_length).
    with pytest.raises(ValidationError):
        CourseSchema(shortname="   ", fullname="C")

    # subchapter вне 0..1.
    with pytest.raises(ValidationError):
        BookChapterSchema(title="Т", content="", subchapter=2)

    # Неизвестный тип модуля (discriminated union).
    with pytest.raises(ValidationError):
        CourseSchema.model_validate(
            {
                "shortname": "c",
                "fullname": "C",
                "sections": [{"modules": [{"type": "forum", "name": "Форум"}]}],
            }
        )

    # quiz с обоими источниками вопросов одновременно.
    with pytest.raises(ValidationError):
        QuizModule(type="quiz", name="Q", question_ids=[1], xmlcontent="<quiz/>")


def test_build_or_update_course_impl_happy_path() -> None:
    """4 WS-вызова в правильном порядке; questionids из import_xml подставлены."""
    transport, calls = _build_course_mock_transport()
    schema = CourseSchema.model_validate(
        {
            "shortname": "course-1",
            "fullname": "Тестовый курс",
            "summary": "**Привет**",
            "sections": [
                {
                    "sectionnum": 0,
                    "name": "Введение",
                    "modules": [
                        {"type": "label", "content": "# Привет"},
                        {
                            "type": "book",
                            "name": "Книга",
                            "chapters": [{"title": "Глава 1", "content": "Текст"}],
                        },
                        {
                            "type": "quiz",
                            "name": "Тест",
                            "xmlcontent": VALID_XML,
                        },
                    ],
                }
            ],
        }
    )

    result = _build_or_update_course_impl(
        make_settings(),
        "course-1",
        "Тестовый курс",
        "Категория",
        schema,
        moodle_transport=transport,
    )
    assert result["success"] is True
    assert calls == [
        "local_mcp_find_or_create_category",
        "local_mcp_ensure_course",
        "local_mcp_import_xml",
        "local_mcp_populate_course",
    ]
    assert result["courseid"] == 15 and result["categoryid"] == 7
    assert result["created"] is True
    assert result["sectionsprocessed"] == 1 and result["modulescreated"] == 2
    # Новые поля ответа: счётчик обновлённых на месте модулей и отчёт по каждому модулю.
    assert result["modulesupdated"] == 1 and result["modulesdeleted"] == 0
    assert result["modules"][0]["cmid"] == 71
    assert result["modules"][0]["action"] == "updated"


def test_build_or_update_course_replace_updates_module_in_place() -> None:
    """replace: обновлённый модуль сохраняет cmid, отчёт modules[] содержит action=updated."""
    captured_modes: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        function = form.get("wsfunction", "")
        if function == "local_mcp_find_or_create_category":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "categoryid": 7,
                    "created": False,
                    "warnings": [],
                },
            )
        if function == "local_mcp_ensure_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "created": False,
                    "visible": int(form.get("visible", "0") or 0),
                    "warnings": [],
                },
            )
        if function == "local_mcp_populate_course":
            captured_modes.append(form.get("mode", ""))
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "sectionsprocessed": 1,
                    "modulescreated": 0,
                    "modulesupdated": 1,
                    "modulesdeleted": 0,
                    "modules": [
                        {"modname": "book", "name": "Книга", "action": "updated", "cmid": 71},
                    ],
                    "warnings": [],
                },
            )
        raise AssertionError(f"Неожиданный wsfunction: {function}")

    schema = CourseSchema.model_validate(
        {
            "shortname": "course-1",
            "fullname": "Тестовый курс",
            "sections": [
                {
                    "sectionnum": 0,
                    "modules": [
                        {
                            "type": "book",
                            "name": "Книга",
                            "chapters": [{"title": "Глава 1", "content": "Новый текст"}],
                        },
                    ],
                }
            ],
        }
    )

    result = _build_or_update_course_impl(
        make_settings(),
        "course-1",
        "Тестовый курс",
        "Категория",
        schema,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    # Режим по умолчанию — replace: модуль обновляется на месте, а не пересоздаётся.
    assert captured_modes == ["replace"]
    assert result["modulesupdated"] == 1 and result["modulescreated"] == 0
    modules = result["modules"]
    assert len(modules) == 1
    assert modules[0]["modname"] == "book" and modules[0]["name"] == "Книга"
    assert modules[0]["action"] == "updated" and modules[0]["cmid"] == 71


def test_build_or_update_course_populates_form_fields() -> None:
    """Поля формы populate/import/ensure передаются корректно (включая подстановку questionids)."""
    captured: dict[str, list[str]] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        function = form.get("wsfunction", "")
        if function == "local_mcp_find_or_create_category":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "categoryid": 7,
                    "created": False,
                    "warnings": [],
                },
            )
        if function == "local_mcp_ensure_course":
            # summary передаётся как скалярное поле (не индексный синтаксис).
            captured["summary"] = [form[k] for k in form if k == "summary"]
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "created": False,
                    "visible": int(form.get("visible", "0") or 0),
                    "warnings": [],
                },
            )
        if function == "local_mcp_import_xml":
            # categoryname также скалярное поле.
            captured["categoryname"] = [v for k, v in form.items() if k == "categoryname"]
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "imported": 1,
                    "skipped": 0,
                    "categoryid": 8,
                    "questionids": [42],
                    "warnings": [],
                },
            )
        if function == "local_mcp_populate_course":
            captured["quiz_questionids"] = [v for k, v in form.items() if "[questionids][" in k]
            captured["quiz_maxgrade"] = [v for k, v in form.items() if "[maxgrade]" in k]
            captured["allow_shrink"] = [v for k, v in form.items() if k == "allow_shrink"]
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "sectionsprocessed": 1,
                    "modulescreated": 2,
                    "modulesupdated": 0,
                    "modulesdeleted": 1,
                    "modules": [
                        {"modname": "page", "name": "Страница", "action": "created", "cmid": 71},
                        {"modname": "quiz", "name": "Тест", "action": "created", "cmid": 72},
                    ],
                    "warnings": [],
                },
            )
        raise AssertionError(f"Неожиданный wsfunction: {function}")

    schema = CourseSchema.model_validate(
        {
            "shortname": "course-1",
            "fullname": "Тестовый курс",
            "summary": "**Привет**",
            "sections": [
                {
                    "modules": [
                        {"type": "page", "name": "Страница", "content": "Текст"},
                        {"type": "quiz", "name": "Тест", "xmlcontent": VALID_XML, "maxgrade": 25.5},
                    ]
                }
            ],
        }
    )

    result = _build_or_update_course_impl(
        make_settings(),
        "course-1",
        "Тестовый курс",
        "Категория",
        schema,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    # ensure_course: summary передан как HTML (markdown → <strong>).
    assert any("<strong>" in value for value in captured.get("summary", []))
    # import_xml: имя категории вида "Курс/Quiz 1".
    assert captured["categoryname"] == ["Тестовый курс/Quiz 1"]
    # populate_course: questionids импортированного quiz подставлены.
    assert captured["quiz_questionids"] == ["42"]
    # populate_course: maxgrade quiz-модуля доезжает до формы (не теряется в сериализации).
    assert captured["quiz_maxgrade"] == ["25.5"]
    # populate_course: allow_shrink по умолчанию выключен (0).
    assert captured["allow_shrink"] == ["0"]


def test_build_or_update_course_passes_allow_shrink_true() -> None:
    """_build_or_update_course_impl(allow_shrink=True) шлёт allow_shrink=1 в populate_course."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        function = form.get("wsfunction", "")
        if function == "local_mcp_find_or_create_category":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "categoryid": 7,
                    "created": False,
                    "warnings": [],
                },
            )
        if function == "local_mcp_ensure_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "created": False,
                    "visible": int(form.get("visible", "0") or 0),
                    "warnings": [],
                },
            )
        assert function == "local_mcp_populate_course"
        captured.update(form)
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 15,
                "sectionsprocessed": 1,
                "modulescreated": 1,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "modules": [],
                "warnings": [],
            },
        )

    schema = CourseSchema.model_validate(
        {
            "shortname": "course-1",
            "fullname": "Тестовый курс",
            "sections": [
                {
                    "modules": [
                        {"type": "page", "name": "Страница", "content": "Текст"},
                    ]
                }
            ],
        }
    )
    result = _build_or_update_course_impl(
        make_settings(),
        "course-1",
        "Тестовый курс",
        "Категория",
        schema,
        mode="replace",
        allow_shrink=True,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert captured["wsfunction"] == "local_mcp_populate_course"
    assert captured["allow_shrink"] == "1"
    assert captured["mode"] == "replace"


def test_build_or_update_course_append_passes_mode_and_default_allow_shrink() -> None:
    """mode=append доезжает до populate_course; allow_shrink по умолчанию 0."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        function = form.get("wsfunction", "")
        if function == "local_mcp_find_or_create_category":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "categoryid": 7,
                    "created": False,
                    "warnings": [],
                },
            )
        if function == "local_mcp_ensure_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "created": False,
                    "visible": int(form.get("visible", "0") or 0),
                    "warnings": [],
                },
            )
        assert function == "local_mcp_populate_course"
        captured.update(form)
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 15,
                "sectionsprocessed": 1,
                "modulescreated": 1,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "modules": [],
                "warnings": [],
            },
        )

    schema = CourseSchema.model_validate(
        {
            "shortname": "course-1",
            "fullname": "Тестовый курс",
            "sections": [
                {
                    "modules": [
                        {"type": "page", "name": "Страница", "content": "Текст"},
                    ]
                }
            ],
        }
    )
    result = _build_or_update_course_impl(
        make_settings(),
        "course-1",
        "Тестовый курс",
        "Категория",
        schema,
        mode="append",
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert captured["mode"] == "append"
    assert captured["allow_shrink"] == "0"


def test_build_or_update_course_empty_args_tool_failure() -> None:
    """Пустые shortname/fullname/category_name → controlled-ошибка ToolFailure без сети."""

    def handler(request: httpx.Request) -> httpx.Response:
        raise AssertionError("При невалидной схеме сеть не должна вызываться")

    settings = make_settings()
    result = _build_or_update_course_impl(
        settings,
        "course-1",
        "",
        "Категория",
        CourseSchema(shortname="ok", fullname="OK"),
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False and "fullname" in result["error"].lower()

    # Пустые shortname и category_name → те же controlled-ошибки без сети.
    for bad_short, bad_cat in (("   ", "Категория"), ("ok", "")):
        res = _build_or_update_course_impl(
            settings,
            bad_short,
            "Полное имя",
            bad_cat,
            CourseSchema(shortname="ok", fullname="OK"),
            moodle_transport=httpx.MockTransport(handler),
        )
        assert res["success"] is False


def test_build_or_update_course_populate_failure_skips_section_cleanup() -> None:
    """При ошибке populate_course не вызывается delete_empty_sections; этапы в ToolFailure."""

    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        params = dict(parse_qsl(request.content.decode()))
        function = params.get("wsfunction", "")
        calls.append(function)
        if function == "local_mcp_find_or_create_category":
            return httpx.Response(
                200,
                json={"success": True, "categoryid": 3, "created": False, "warnings": []},
            )
        if function == "local_mcp_ensure_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 55,
                    "created": True,
                    "visible": 0,
                    "warnings": [],
                },
            )
        if function == "local_mcp_populate_course":
            return httpx.Response(
                200,
                json={
                    "success": False,
                    "errorcode": "populatepartial",
                    "error": "rolled back",
                    "warnings": [
                        {
                            "warningcode": "populatepartial",
                            "item": "sections",
                            "message": "partial",
                        }
                    ],
                },
            )
        raise AssertionError(f"unexpected wsfunction {function}")

    schema = CourseSchema.model_validate(
        {
            "shortname": "late-fail",
            "fullname": "Late Fail",
            "remove_empty_sections": True,
            "sections": [
                {
                    "sectionnum": 1,
                    "modules": [
                        {
                            "type": "page",
                            "name": "P",
                            "content": "<p>x</p>",
                        }
                    ],
                }
            ],
        }
    )
    result = _build_or_update_course_impl(
        make_settings(),
        "late-fail",
        "Late Fail",
        "Категория",
        schema,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "local_mcp_delete_empty_sections" not in calls
    assert result.get("completed_stages") == ["category", "course"]
    assert result.get("courseid") == 55
    assert result.get("categoryid") == 3


def test_build_or_update_course_empty_replace_rejected_before_network() -> None:
    """replace с пустым sections[] → ToolFailure emptyreplace без WS-вызовов."""
    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        calls.append(dict(parse_qsl(request.content.decode())).get("wsfunction", ""))
        raise AssertionError("network must not be used")

    schema = CourseSchema.model_validate({"shortname": "c", "fullname": "C", "sections": []})
    result = _build_or_update_course_impl(
        make_settings(),
        "c",
        "C",
        "Категория",
        schema,
        mode="replace",
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert result.get("errorcode") == "emptyreplace"
    assert calls == []


def test_build_or_update_course_moodle_api_error_propagated() -> None:
    """MoodleApiError (success=false) преобразуется в ToolFailure с errorcode."""

    def handler(request: httpx.Request) -> httpx.Response:
        function = dict(parse_qsl(request.content.decode())).get("wsfunction", "")
        if function == "local_mcp_find_or_create_category":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "categoryid": 7,
                    "created": False,
                    "warnings": [],
                },
            )
        # ensure_course падает с ошибкой Moodle.
        return httpx.Response(
            200,
            json={
                "success": False,
                "errorcode": "coursecreationfailed",
                "error": "Не удалось создать курс",
            },
        )

    schema = CourseSchema.model_validate(
        {
            "shortname": "c",
            "fullname": "C",
            "sections": [{"sectionnum": 0, "modules": []}],
        }
    )
    result = _build_or_update_course_impl(
        make_settings(),
        "c",
        "C",
        "Категория",
        schema,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert result.get("errorcode") == "coursecreationfailed"


def test_build_or_update_course_tool_rejects_invalid_schema() -> None:
    """Невалидный словарь schema → ToolFailure из ValidationError CourseSchema.model_validate."""
    result = build_or_update_course(
        shortname="course-1",
        fullname="Тестовый курс",
        category_name="Категория",
        schema={"shortname": "", "fullname": "Курс"},
    )
    assert result["success"] is False
    assert "Схема CourseSchema некорректна" in result["error"]
    assert "shortname" in result["error"]


def test_build_or_update_course_invalid_xml_rejected_before_network() -> None:
    """Некорректный XML quiz-модуля → ToolFailure до сетевых вызовов (см. AGENTS.md)."""

    def handler(request: httpx.Request) -> httpx.Response:
        raise AssertionError("При невалидном XML сеть не должна вызываться")

    schema = CourseSchema.model_validate(
        {
            "shortname": "c",
            "fullname": "C",
            "sections": [
                {"modules": [{"type": "quiz", "name": "Тест", "xmlcontent": "<notquiz/>"}]}
            ],
        }
    )
    result = _build_or_update_course_impl(
        make_settings(),
        "c",
        "C",
        "Категория",
        schema,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "не прошёл валидацию" in result["error"]


def test_build_or_update_course_mixed_quiz_sources() -> None:
    """Смесь quiz: xmlcontent импортируется, question_ids сохраняются, пустой → warning."""
    captured: dict[str, list[tuple[str, str]]] = {}
    import_categorynames: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        function = form.get("wsfunction", "")
        if function == "local_mcp_find_or_create_category":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "categoryid": 7,
                    "created": False,
                    "warnings": [],
                },
            )
        if function == "local_mcp_ensure_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "created": False,
                    "visible": int(form.get("visible", "0") or 0),
                    "warnings": [],
                },
            )
        if function == "local_mcp_import_xml":
            import_categorynames.append(form.get("categoryname", ""))
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "imported": 1,
                    "skipped": 0,
                    "categoryid": 8,
                    "questionids": [42],
                    "warnings": [],
                },
            )
        if function == "local_mcp_populate_course":
            captured["questionids"] = [
                (key, value) for key, value in form.items() if "questionids" in key
            ]
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "sectionsprocessed": 1,
                    "modulescreated": 3,
                    "modulesupdated": 0,
                    "modulesdeleted": 0,
                    "modules": [
                        {"modname": "quiz", "name": "Из XML", "action": "created", "cmid": 81},
                        {"modname": "quiz", "name": "Из банка", "action": "created", "cmid": 82},
                        {"modname": "quiz", "name": "Пустой", "action": "created", "cmid": 83},
                    ],
                    "warnings": [],
                },
            )
        raise AssertionError(f"Неожиданный wsfunction: {function}")

    schema = CourseSchema.model_validate(
        {
            "shortname": "course-1",
            "fullname": "Тестовый курс",
            "sections": [
                {
                    "modules": [
                        {"type": "quiz", "name": "Из XML", "xmlcontent": VALID_XML},
                        {"type": "quiz", "name": "Из банка", "question_ids": [5, 6]},
                        {"type": "quiz", "name": "Пустой"},
                    ]
                }
            ],
        }
    )

    result = _build_or_update_course_impl(
        make_settings(),
        "course-1",
        "Тестовый курс",
        "Категория",
        schema,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    # Импортируется ровно один quiz (только с xmlcontent), нумерация категорий с 1.
    assert import_categorynames == ["Тестовый курс/Quiz 1"]
    # questionids подставлены позиционно: модуль 0 — из XML, модуль 1 — из банка.
    assert dict(captured["questionids"]) == {
        "sections[0][modules][0][questionids][0]": "42",
        "sections[0][modules][1][questionids][0]": "5",
        "sections[0][modules][1][questionids][1]": "6",
    }
    # Пустой quiz без источников вопросов помечен warning'ом, а не потерян молча.
    warning_codes = [
        warning["warningcode"]
        for warning in result.get("warnings", [])
        if isinstance(warning, dict)
    ]
    assert "quizwithoutquestions" in warning_codes


def test_server_registers_eleven_tools() -> None:

    result = asyncio.run(mcp.list_tools())
    # Разные версии SDK возвращают то list, то ListToolsResult — поддержим оба.
    tools = result if isinstance(result, list) else getattr(result, "tools", [])
    names = sorted(t.name for t in tools)
    assert names == [
        "build_or_update_course",
        "cleanup_empty_sections",
        "create_quiz",
        "find_courses",
        "generate_quiz_xml",
        "get_course_materials",
        "import_quiz_xml",
        "list_course_materials",
        "update_module",
        "upload_course_resource",
        "validate_quiz_xml",
    ]


def test_build_or_update_course_tool_jsonschema_exposes_course_schema() -> None:
    """JSON Schema инструмента должна содержать ключевые поля для LLM."""
    result = asyncio.run(mcp.list_tools())
    tools = result if isinstance(result, list) else getattr(result, "tools", [])
    tool = next(t for t in tools if t.name == "build_or_update_course")
    schema = _input_schema(tool)

    defs = schema["$defs"]
    props = schema["properties"]
    assert isinstance(defs, dict) and isinstance(props, dict)
    # Голый dict давал {type: object, additionalProperties: true}; теперь — $ref на модель.
    assert props["schema"] == {"$ref": "#/$defs/CourseSchema"}

    course = defs["CourseSchema"]
    assert course["properties"]["sections"]["items"] == {"$ref": "#/$defs/CourseSectionSchema"}

    section = defs["CourseSectionSchema"]
    # Поля секции (sectionnum, name) описаны явно, а не «спрятаны» в голом object.
    assert "sectionnum" in section["properties"]
    assert "name" in section["properties"]

    module_items = section["properties"]["modules"]["items"]
    # Типы модулей (label/page/book/quiz) — discriminated union по полю type.
    assert "oneOf" in module_items
    assert module_items["discriminator"]["propertyName"] == "type"
    assert {"BookModule", "LabelModule", "PageModule", "QuizModule"} <= set(defs)

    # Глава книги (book chapter) описывает subchapter (0 — глава, 1 — подглава).
    assert defs["BookModule"]["properties"]["chapters"]["items"] == {
        "$ref": "#/$defs/BookChapterSchema"
    }
    assert "subchapter" in defs["BookChapterSchema"]["properties"]

    # Проверка наличия ключевых полей в описании (docstring) инструмента для LLM
    tool_description = tool.description or ""
    assert "sectionnum" in tool_description
    assert "subchapter" in tool_description
    assert "xmlcontent" in tool_description


def test_build_or_update_course_replace_documented() -> None:
    """Docstring инструмента документирует in-place update: сохранение cmid и отчёт modules[]."""
    result = asyncio.run(mcp.list_tools())
    tools = result if isinstance(result, list) else getattr(result, "tools", [])
    tool = next(t for t in tools if t.name == "build_or_update_course")
    description = tool.description or ""

    # LLM должна видеть, что replace не пересоздаёт модули, а обновляет их с сохранением cmid.
    assert "cmid" in description
    assert "modulesupdated" in description
    assert "action" in description


def test_build_or_update_course_tool_accepts_dict_and_model(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    """Инструмент принимает и dict, и CourseSchema; до impl схема доходит валидированной."""
    captured: list[CourseSchema] = []

    def fake_impl(
        settings: Settings,
        shortname: str,
        fullname: str,
        category_name: str,
        schema: CourseSchema,
        **kwargs: object,
    ) -> dict[str, object]:
        captured.append(schema)
        return {
            "success": True,
            "courseid": 1,
            "categoryid": 2,
            "created": True,
            "sectionsprocessed": 0,
            "modulescreated": 0,
            "modulesupdated": 0,
            "modulesdeleted": 0,
        }

    monkeypatch.setattr("moodle_mcp.server._build_or_update_course_impl", fake_impl)

    payload = {"shortname": "c-1", "fullname": "Курс", "sections": [{"sectionnum": 0}]}

    from_dict = build_or_update_course("c-1", "Курс", "Категория", payload)
    from_model = build_or_update_course(
        "c-1", "Курс", "Категория", CourseSchema.model_validate(payload)
    )

    assert from_dict["success"] is True
    assert from_model["success"] is True
    assert len(captured) == 2
    assert all(isinstance(item, CourseSchema) for item in captured)


def test_find_courses_success() -> None:
    """Форма запроса: wsfunction local_mcp_find_courses + query/categoryid/limit."""

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        assert request.url.path == "/webservice/rest/server.php"
        assert form["wsfunction"] == "local_mcp_find_courses"
        assert form["query"] == "math"
        assert form["categoryid"] == "7"
        assert form["offset"] == "0"
        assert form["limit"] == "5"
        return httpx.Response(
            200,
            json={
                "success": True,
                "courses": [
                    {
                        "id": 3,
                        "shortname": "math-1",
                        "fullname": "Математика",
                        "categoryid": 7,
                        "categoryname": "Наука",
                        "visible": True,
                    },
                ],
                "total": 1,
                "has_more": False,
                "warnings": [],
            },
        )

    result = _find_courses_impl(
        make_settings(),
        "math",
        7,
        0,
        5,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert [course["id"] for course in result["courses"]] == [3]
    assert result["courses"][0]["categoryname"] == "Наука"
    assert result["total"] == 1
    assert result["has_more"] is False


def test_find_courses_moodle_api_error() -> None:
    """Ответ success=false от WS превращается в ToolFailure, а не в исключение."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json={
                "success": False,
                "warnings": [{"warningcode": "findcoursesdb", "message": "DB error"}],
            },
        )

    result = _find_courses_impl(
        make_settings(),
        "",
        0,
        0,
        20,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "Поиск курсов не выполнен" in result["error"]


def test_find_courses_tool_forwards_args(monkeypatch: pytest.MonkeyPatch) -> None:
    """Инструмент find_courses пробрасывает query/category_id/limit в impl-функцию."""
    captured: list[tuple[str, int, int, int]] = []

    def fake_impl(
        settings: Settings,
        query: str = "",
        category_id: int = 0,
        offset: int = 0,
        limit: int = 20,
        **kwargs: object,
    ) -> dict[str, object]:
        captured.append((query, category_id, offset, limit))
        return {"success": True, "courses": []}

    monkeypatch.setattr("moodle_mcp.server._find_courses_impl", fake_impl)

    result = find_courses("math", 7, 0, 5)
    assert result["success"] is True
    assert captured == [("math", 7, 0, 5)]


def test_find_courses_rejects_negative_offset() -> None:
    """offset < 0 -> ToolFailure с явным текстом, без сетевого вызова."""
    result = _find_courses_impl(make_settings(), "math", 0, -1, 10)
    assert result["success"] is False
    assert "offset" in result["error"]


def test_find_courses_rejects_limit_above_max() -> None:
    """limit > 200 -> ToolFailure (диапазон 1..200), без сетевого вызова."""
    result = _find_courses_impl(make_settings(), "math", 0, 0, 201)
    assert result["success"] is False
    assert "limit" in result["error"]


def test_find_courses_rejects_limit_below_one() -> None:
    """limit < 1 -> ToolFailure, без сетевого вызова."""
    result = _find_courses_impl(make_settings(), "math", 0, 0, 0)
    assert result["success"] is False
    assert "limit" in result["error"]


def test_find_courses_rejects_negative_category_id() -> None:
    """category_id < 0 -> ToolFailure, без сетевого вызова."""
    result = _find_courses_impl(make_settings(), "math", -5, 0, 10)
    assert result["success"] is False
    assert "category_id" in result["error"]


def test_resolve_course_id_int() -> None:
    """int возвращается как есть, без обращения к WS."""
    client = _StubCourseClient([])
    assert _resolve_course_id(client, 42) == 42  # type: ignore[arg-type]
    assert client.calls == []


def test_resolve_course_id_numeric_string() -> None:
    """Числовая строка (с пробелами) приводится к int без обращения к WS."""
    client = _StubCourseClient([])
    assert _resolve_course_id(client, " 17 ") == 17  # type: ignore[arg-type]
    assert client.calls == []


def test_resolve_course_id_shortname_exact_match() -> None:
    """Точное совпадение shortname без учёта регистра даёт id курса."""
    client = _StubCourseClient(
        [
            {"id": 5, "shortname": "math", "fullname": "Математика"},
            {"id": 6, "shortname": "math-advanced", "fullname": "Математика (углублённая)"},
        ]
    )

    assert _resolve_course_id(client, "MATH") == 5  # type: ignore[arg-type]
    # Подстрочное совпадение (math-advanced) отбрасывается: резолв однозначен.
    assert client.calls == [{"query": "MATH", "category_id": 0, "offset": 0, "limit": 50}]


def test_resolve_course_id_shortname_ambiguous() -> None:
    """Два курса с одинаковым shortname — ошибка с просьбой уточнить идентификатор."""
    client = _StubCourseClient(
        [
            {"id": 5, "shortname": "math"},
            {"id": 9, "shortname": " Math "},
        ]
    )

    with pytest.raises(MoodleApiError, match="Найдено 2 курсов"):
        _resolve_course_id(client, "math")  # type: ignore[arg-type]


def test_resolve_course_id_shortname_not_found() -> None:
    """Несуществующий shortname — ошибка с явным текстом."""
    client = _StubCourseClient([{"id": 5, "shortname": "math"}])

    with pytest.raises(MoodleApiError, match="не найден"):
        _resolve_course_id(client, "physics")  # type: ignore[arg-type]


def test_resolve_course_id_paginates_has_more() -> None:
    """has_more=True на 1-й странице -> запрос offset=limit; совпадение на 2-й резолвится."""
    first_page = [{"id": 100 + index, "shortname": f"math-advanced-{index}"} for index in range(50)]
    client = _StubCourseClient(
        [],
        pages=[
            first_page,
            [{"id": 7, "shortname": "math"}],
        ],
    )

    assert _resolve_course_id(client, "math") == 7  # type: ignore[arg-type]
    assert [call["offset"] for call in client.calls] == [0, 50]


def test_cleanup_empty_sections_success() -> None:
    """MockTransport: wsfunction local_mcp_delete_empty_sections + courseid/dryrun."""

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        assert request.url.path == "/webservice/rest/server.php"
        assert form["wsfunction"] == "local_mcp_delete_empty_sections"
        assert form["courseid"] == "15"
        # Moodle PARAM_BOOL принимает только 0/1 (не 'true'/'false' от httpx).
        assert form["dryrun"] == "0"
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 15,
                "deletedcount": 2,
                "sections": [{"section": 3, "name": "Секция 3"}, {"section": 1, "name": ""}],
                "warnings": [],
            },
        )

    result: DeleteEmptySectionsResult = _delete_empty_sections_impl(
        make_settings(),
        15,
        False,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["courseid"] == 15
    assert result["deletedcount"] == 2
    assert [section["section"] for section in result["sections"]] == [3, 1]
    assert result["sections"][1]["name"] == ""


def test_cleanup_empty_sections_resolves_shortname() -> None:
    """Shortname резолвится через find_courses до вызова WS удаления."""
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
                        }
                    ],
                    "total": 1,
                    "has_more": False,
                    "warnings": [],
                },
            )
        assert form["wsfunction"] == "local_mcp_delete_empty_sections"
        assert form["courseid"] == "4"
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 4,
                "deletedcount": 1,
                "sections": [{"section": 2, "name": "Секция 2"}],
                "warnings": [],
            },
        )

    result = _delete_empty_sections_impl(
        make_settings(),
        "my-course",
        True,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["deletedcount"] == 1
    assert functions == ["local_mcp_find_courses", "local_mcp_delete_empty_sections"]


def test_cleanup_empty_sections_moodle_api_error() -> None:
    """Ответ success=false от WS превращается в ToolFailure, а не в исключение."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json={
                "success": False,
                "warnings": [{"warningcode": "deleteerrordb", "message": "DB error"}],
            },
        )

    result = _delete_empty_sections_impl(
        make_settings(),
        15,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "Удаление пустых секций не выполнено" in result["error"]
    # _post_ws извлекает message/warningcode из dict-warning (#59).
    assert result.get("errorcode") == "deleteerrordb"
    assert "DB error" in result["error"]


def test_cleanup_empty_sections_tool_forwards_args(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    """Инструмент cleanup_empty_sections прокидывает course_id/dry_run в impl."""
    captured: list[tuple[str, bool]] = []

    def fake_impl(settings: Settings, course_id: int | str, dry_run: bool = False) -> dict:
        captured.append((course_id, dry_run))
        return {"success": True, "courseid": 15, "deletedcount": 0, "sections": [], "warnings": []}

    monkeypatch.setattr("moodle_mcp.server._delete_empty_sections_impl", fake_impl)
    result = cleanup_empty_sections("my-course", True)
    assert result["success"] is True
    assert captured == [("my-course", True)]


def test_build_or_update_course_remove_empty_sections() -> None:
    """remove_empty_sections=True добавляет delete_empty_sections после populate_course."""
    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        function = form.get("wsfunction", "")
        calls.append(function)
        if function == "local_mcp_find_or_create_category":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "categoryid": 7,
                    "created": False,
                    "warnings": [],
                },
            )
        if function == "local_mcp_ensure_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "created": True,
                    "visible": 0,
                    "warnings": [],
                },
            )
        if function == "local_mcp_populate_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "sectionsprocessed": 1,
                    "modulescreated": 1,
                    "modulesupdated": 0,
                    "modulesdeleted": 0,
                    "modules": [],
                    "warnings": [],
                },
            )
        if function == "local_mcp_delete_empty_sections":
            assert form["courseid"] == "15"
            assert form["dryrun"] == "0"
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "deletedcount": 2,
                    "sections": [
                        {"section": 3, "name": "Секция 3"},
                        {"section": 1, "name": ""},
                    ],
                    "warnings": [],
                },
            )
        raise AssertionError(f"Неожиданный wsfunction: {function}")

    schema = CourseSchema.model_validate(
        {
            "shortname": "course-1",
            "fullname": "Тестовый курс",
            "remove_empty_sections": True,
            "sections": [{"sectionnum": 0, "modules": [{"type": "label", "content": "# Привет"}]}],
        }
    )

    result = _build_or_update_course_impl(
        make_settings(),
        "course-1",
        "Тестовый курс",
        "Категория",
        schema,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert "local_mcp_populate_course" in calls
    populate_idx = calls.index("local_mcp_populate_course")
    assert calls.index("local_mcp_delete_empty_sections") == populate_idx + 1
    # Счётчик удалённых секций — в сводке результата (только при включённом флаге).
    assert result["sectionsdeleted"] == 2


def test_build_or_update_course_propagates_populate_warnings() -> None:
    """warnings WS populate_course (например, о неудачном обновлении quiz) доходят до ответа."""

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        function = form.get("wsfunction", "")
        if function == "local_mcp_find_or_create_category":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "categoryid": 7,
                    "created": False,
                    "warnings": [],
                },
            )
        if function == "local_mcp_ensure_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "created": True,
                    "visible": 0,
                    "warnings": [],
                },
            )
        if function == "local_mcp_populate_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "sectionsprocessed": 1,
                    "modulescreated": 0,
                    "modulesupdated": 1,
                    "modulesdeleted": 0,
                    "modules": [
                        {"modname": "quiz", "name": "Тест", "action": "updated", "cmid": 71},
                    ],
                    "warnings": [
                        {
                            "warningcode": "populatequizupdatefailed",
                            "item": "sections[0].modules[0]",
                            "message": "The quiz could not be updated in place.",
                            "messagecode": "populateerror_quizupdatefailed",
                        },
                    ],
                },
            )
        raise AssertionError(f"Неожиданный wsfunction: {function}")

    schema = CourseSchema.model_validate(
        {
            "shortname": "course-1",
            "fullname": "Тестовый курс",
            "sections": [{"sectionnum": 0, "modules": [{"type": "label", "content": "# Привет"}]}],
        }
    )

    result = _build_or_update_course_impl(
        make_settings(),
        "course-1",
        "Тестовый курс",
        "Категория",
        schema,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    warnings = result["warnings"]
    assert len(warnings) == 1
    assert warnings[0]["warningcode"] == "populatequizupdatefailed"
    assert warnings[0]["item"] == "sections[0].modules[0]"


def test_build_or_update_course_propagates_cleanup_warnings() -> None:
    """warnings WS delete_empty_sections также попадают в сводку build_or_update_course."""

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        function = form.get("wsfunction", "")
        if function == "local_mcp_find_or_create_category":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "categoryid": 7,
                    "created": False,
                    "warnings": [],
                },
            )
        if function == "local_mcp_ensure_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "created": True,
                    "visible": 0,
                    "warnings": [],
                },
            )
        if function == "local_mcp_populate_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "sectionsprocessed": 1,
                    "modulescreated": 1,
                    "modulesupdated": 0,
                    "modulesdeleted": 0,
                    "modules": [],
                    "warnings": [],
                },
            )
        if function == "local_mcp_delete_empty_sections":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "deletedcount": 0,
                    "sections": [],
                    "warnings": [
                        {
                            "warningcode": "deleteerroraccessdenied",
                            "item": "section",
                            "message": "Access denied",
                        },
                    ],
                },
            )
        raise AssertionError(f"Неожиданный wsfunction: {function}")

    schema = CourseSchema.model_validate(
        {
            "shortname": "course-1",
            "fullname": "Тестовый курс",
            "remove_empty_sections": True,
            "sections": [{"sectionnum": 0, "modules": [{"type": "label", "content": "# Привет"}]}],
        }
    )

    result = _build_or_update_course_impl(
        make_settings(),
        "course-1",
        "Тестовый курс",
        "Категория",
        schema,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["sectionsdeleted"] == 0
    assert [w["warningcode"] for w in result["warnings"]] == ["deleteerroraccessdenied"]


def test_course_schema_remove_empty_sections_default_false() -> None:
    """Поле remove_empty_sections по умолчанию False; явный True валидируется."""
    default_schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [{"sectionnum": 0}],
        }
    )
    assert default_schema.remove_empty_sections is False

    explicit_schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "remove_empty_sections": True,
            "sections": [{"sectionnum": 0}],
        }
    )
    assert explicit_schema.remove_empty_sections is True


def test_resource_module_in_schema() -> None:
    """CourseSchema принимает resource-модуль; payload отдаёт modname/draftitemid/display."""
    schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "modules": [
                        {"type": "resource", "name": "F", "file_path": "/tmp/x.txt", "display": 4},
                    ]
                }
            ],
        }
    )
    module = schema.sections[0].modules[0]
    assert isinstance(module, ResourceModule)
    assert module.file_path == "/tmp/x.txt"
    assert module.display == 4

    payload = section_to_payload(schema.sections[0])
    resource = payload["modules"][0]
    assert resource["modname"] == "resource"
    assert resource["name"] == "F"
    assert resource["draftitemid"] == 0  # подставляется сервером после upload_draft_file
    assert resource["display"] == 4


def test_url_module_in_schema() -> None:
    """CourseSchema принимает url-модуль; payload отдаёт modname/externalurl/display/visible."""
    schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "modules": [
                        {
                            "type": "url",
                            "name": "Wiki",
                            "externalurl": "https://wiki.example.com/Page",
                            "display": 2,
                            "visible": 0,
                        },
                    ]
                }
            ],
        }
    )
    module = schema.sections[0].modules[0]
    assert isinstance(module, UrlModule)
    assert module.externalurl == "https://wiki.example.com/Page"
    assert module.display == 2
    assert module.visible == 0

    payload = section_to_payload(schema.sections[0])
    url = payload["modules"][0]
    assert url["modname"] == "url"
    assert url["name"] == "Wiki"
    assert url["externalurl"] == "https://wiki.example.com/Page"
    assert url["display"] == 2
    assert url["visible"] == 0


def test_url_module_invalid_externalurl_rejected() -> None:
    """Не-URL в externalurl отклоняется валидатором схемы."""
    with pytest.raises(ValidationError, match=r"externalurl must be a valid http\(s\) URL"):
        CourseSchema.model_validate(
            {
                "shortname": "c-1",
                "fullname": "Курс",
                "sections": [
                    {
                        "modules": [
                            {"type": "url", "name": "Broken", "externalurl": "not a url"},
                        ]
                    }
                ],
            }
        )


def test_module_visible_serialized() -> None:
    """visible модуля (0/1) попадает в payload; visible секции не перетирается модулями."""
    schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "sectionnum": 1,
                    "name": "S1",
                    "visible": 1,
                    "modules": [
                        {"type": "page", "name": "P", "content": "text", "visible": 0},
                        {"type": "label", "content": "Приветствие"},
                    ],
                }
            ],
        }
    )
    payload = section_to_payload(schema.sections[0])
    assert payload["visible"] == 1
    assert payload["modules"][0]["visible"] == 0
    assert payload["modules"][1]["visible"] == 1  # дефолт модуля, не секции


def test_populate_course_serializes_allow_shrink() -> None:
    """allow_shrink сериализуется в форму как 1/0 (bool → int через normalize_ws_bool)."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured.update(dict(parse_qsl(request.content.decode())))
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "sectionsprocessed": 1,
                "modulescreated": 0,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "modules": [],
                "warnings": [],
            },
        )

    schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "sectionnum": 1,
                    "modules": [
                        {"type": "page", "name": "Страница", "content": "Текст"},
                    ],
                }
            ],
        }
    )
    with MoodleClient(
        settings=make_settings(),
        transport=httpx.MockTransport(handler),
    ) as client:
        result = client.populate_course(
            2,
            [section_to_payload(schema.sections[0])],
            allow_shrink=True,
        )

    assert result["success"] is True
    assert captured["wsfunction"] == "local_mcp_populate_course"
    assert captured["allow_shrink"] == "1"


def test_populate_course_allow_shrink_defaults_to_zero() -> None:
    """По умолчанию allow_shrink выключен: в форму уходит 0."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured.update(dict(parse_qsl(request.content.decode())))
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "sectionsprocessed": 1,
                "modulescreated": 0,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "modules": [],
                "warnings": [],
            },
        )

    schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "sectionnum": 1,
                    "modules": [
                        {"type": "page", "name": "Страница", "content": "Текст"},
                    ],
                }
            ],
        }
    )
    with MoodleClient(
        settings=make_settings(),
        transport=httpx.MockTransport(handler),
    ) as client:
        result = client.populate_course(2, [section_to_payload(schema.sections[0])])

    assert result["success"] is True
    assert captured["allow_shrink"] == "0"


def test_populate_course_serializes_url_fields() -> None:
    """populate_course шлёт externalurl/display/visible url-модуля и visible секции раздельно."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured.update(dict(parse_qsl(request.content.decode())))
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "sectionsprocessed": 1,
                "modulescreated": 1,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "modules": [],
                "warnings": [],
            },
        )

    schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "sectionnum": 1,
                    "name": "S1",
                    "visible": 1,
                    "modules": [
                        {
                            "type": "url",
                            "name": "Wiki",
                            "externalurl": "https://wiki.example.com/Page",
                            "display": 4,
                            "visible": 0,
                        },
                    ],
                }
            ],
        }
    )
    with MoodleClient(
        settings=make_settings(),
        transport=httpx.MockTransport(handler),
    ) as client:
        result = client.populate_course(2, [section_to_payload(schema.sections[0])])

    assert result["success"] is True
    assert captured["wsfunction"] == "local_mcp_populate_course"
    assert captured["sections[0][visible]"] == "1"
    assert captured["sections[0][modules][0][modname]"] == "url"
    assert captured["sections[0][modules][0][externalurl]"] == "https://wiki.example.com/Page"
    assert captured["sections[0][modules][0][display]"] == "4"
    assert captured["sections[0][modules][0][visible]"] == "0"


def test_get_course_structure_visible_int_and_url() -> None:
    """Ответ структуры с visible int (0|1) и url у url-модуля проходит без изменений."""

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        assert form["wsfunction"] == "local_mcp_get_course_structure"
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "fullname": "Курс",
                "shortname": "K",
                "idnumber": "",
                "warnings": [],
                "sections": [
                    {
                        "sectionid": 1,
                        "section": 1,
                        "name": "S1",
                        "summary": "",
                        "visible": 0,
                        "available": True,
                        "modules": [
                            {
                                "cmid": 10,
                                "modname": "url",
                                "name": "Wiki",
                                "visible": 0,
                                "url": "https://wiki.example.com/Page",
                                "uservisible": True,
                                "supported": True,
                                "char_count_estimate": 0,
                                "idnumber": "",
                                "is_system": False,
                            }
                        ],
                    }
                ],
            },
        )

    with MoodleClient(
        settings=make_settings(),
        transport=httpx.MockTransport(handler),
    ) as client:
        result = client.get_course_structure(2)

    section = result["sections"][0]
    assert section["visible"] == 0
    assert not isinstance(section["visible"], bool)  # строго int, не bool
    module = section["modules"][0]
    assert module["visible"] == 0
    assert not isinstance(module["visible"], bool)
    assert module["url"] == "https://wiki.example.com/Page"


def test_upload_draft_file_client() -> None:
    """upload_draft_file шлёт форму WS и парсит ответ в UploadDraftFileResult."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        captured.update(form)
        return httpx.Response(
            200,
            json={
                "success": True,
                "draftitemid": 77,
                "filename": "x.txt",
                "filesize": 5,
                "warnings": [],
            },
        )

    with MoodleClient(
        settings=make_settings(),
        transport=httpx.MockTransport(handler),
    ) as client:
        result = client.upload_draft_file("x.txt", b"hello")

    assert result["success"] is True
    assert result["draftitemid"] == 77
    assert result["filename"] == "x.txt"
    assert result["filesize"] == 5
    assert captured["wsfunction"] == "local_mcp_upload_draft_file"
    assert captured["filename"] == "x.txt"
    assert captured["contentbase64"] == base64.b64encode(b"hello").decode("ascii")
    assert captured["draftitemid"] == "0"


def test_upload_draft_file_too_large() -> None:
    """Файл > 15 МБ отклоняется до сетевого вызова."""
    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        calls.append(request.url.path)
        return httpx.Response(200, json={"success": True})

    with (
        MoodleClient(
            settings=make_settings(),
            transport=httpx.MockTransport(handler),
        ) as client,
        pytest.raises(MoodleApiError, match="больше 15 МБ"),
    ):
        client.upload_draft_file("big.bin", b"A" * (15 * 1024 * 1024 + 1))

    assert calls == []


def test_upload_course_resource_tool_registered() -> None:
    """Инструмент upload_course_resource зарегистрирован с нужными параметрами."""
    result = asyncio.run(mcp.list_tools())
    tools = result if isinstance(result, list) else getattr(result, "tools", [])
    tool = next(t for t in tools if t.name == "upload_course_resource")
    schema = _input_schema(tool)
    props = schema["properties"]
    assert "course_id" in props
    assert "section" in props
    assert "name" in props
    assert "file_path" in props
    assert "intro" in props
    assert "display" in props


def test_upload_course_resource_success(tmp_path: Path) -> None:
    """Временный файл → upload_draft_file → populate_course(mode=append) с draftitemid."""
    file_path = tmp_path / "notes.txt"
    file_path.write_bytes(b"content")
    functions: list[str] = []
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        function = form["wsfunction"]
        functions.append(function)
        if function == "local_mcp_upload_draft_file":
            assert form["filename"] == "notes.txt"
            assert form["contentbase64"] == base64.b64encode(b"content").decode("ascii")
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "draftitemid": 42,
                    "filename": "notes.txt",
                    "filesize": 7,
                    "warnings": [],
                },
            )
        assert function == "local_mcp_populate_course"
        captured.update(form)
        assert form["allow_shrink"] == "0"
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 15,
                "sectionsprocessed": 1,
                "modulescreated": 1,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "modules": [
                    {"modname": "resource", "name": "Notes", "action": "created", "cmid": 99}
                ],
                "warnings": [],
            },
        )

    result = _upload_course_resource_impl(
        make_settings(resource_root=str(tmp_path)),
        15,
        2,
        "Notes",
        str(file_path),
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["modules"][0]["cmid"] == 99
    assert functions == ["local_mcp_upload_draft_file", "local_mcp_populate_course"]
    assert captured["mode"] == "append"
    assert captured["sections[0][sectionnum]"] == "2"
    assert captured["sections[0][modules][0][modname]"] == "resource"
    assert captured["sections[0][modules][0][draftitemid]"] == "42"


def test_upload_course_resource_missing_file(tmp_path: Path) -> None:
    """Несуществующий file_path → ToolFailure без сетевых вызовов."""
    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        calls.append(request.url.path)
        return httpx.Response(200, json={"success": True})

    result = _upload_course_resource_impl(
        make_settings(resource_root=str(tmp_path)),
        15,
        1,
        "Notes",
        str(tmp_path / "missing.txt"),
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "не найден" in result["error"]
    assert calls == []


def test_upload_course_resource_invalid_display(tmp_path: Path) -> None:
    """display вне диапазона 0..6 → ToolFailure без сетевых вызовов."""
    file_path = tmp_path / "notes.txt"
    file_path.write_bytes(b"content")
    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        calls.append(request.url.path)
        return httpx.Response(200, json={"success": True})

    result = _upload_course_resource_impl(
        make_settings(),
        15,
        1,
        "Notes",
        str(file_path),
        display=7,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "0..6" in result["error"]
    assert calls == []


def test_build_or_update_course_resource_uploads_file(tmp_path: Path) -> None:
    """Схема с ResourceModule: файл грузится в draft до populate_course, id подставляется."""
    file_path = tmp_path / "doc.txt"
    file_path.write_bytes(b"doc")
    functions: list[str] = []
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        function = form["wsfunction"]
        functions.append(function)
        if function == "local_mcp_find_or_create_category":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "categoryid": 7,
                    "created": False,
                    "warnings": [],
                },
            )
        if function == "local_mcp_ensure_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "created": True,
                    "visible": 0,
                    "warnings": [],
                },
            )
        if function == "local_mcp_upload_draft_file":
            assert form["filename"] == "doc.txt"
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "draftitemid": 42,
                    "filename": "doc.txt",
                    "filesize": 3,
                    "warnings": [],
                },
            )
        assert function == "local_mcp_populate_course"
        captured.update(form)
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 15,
                "sectionsprocessed": 1,
                "modulescreated": 1,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "modules": [
                    {"modname": "resource", "name": "Doc", "action": "created", "cmid": 99}
                ],
                "warnings": [],
            },
        )

    schema = CourseSchema.model_validate(
        {
            "shortname": "course-1",
            "fullname": "Тестовый курс",
            "sections": [
                {
                    "modules": [
                        {"type": "resource", "name": "Doc", "file_path": str(file_path)},
                    ]
                }
            ],
        }
    )

    result = _build_or_update_course_impl(
        make_settings(resource_root=str(tmp_path)),
        "course-1",
        "Тестовый курс",
        "Категория",
        schema,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["modulescreated"] == 1
    upload_idx = functions.index("local_mcp_upload_draft_file")
    populate_idx = functions.index("local_mcp_populate_course")
    assert upload_idx < populate_idx
    assert captured["sections[0][modules][0][draftitemid]"] == "42"


def test_upload_course_resource_remote_file_success() -> None:
    """Удалённая передача: base64 → декод → upload_draft_file → populate_course(mode=append)."""
    content = b"remote content"
    content_b64 = base64.b64encode(content).decode("ascii")
    functions: list[str] = []
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        function = form["wsfunction"]
        functions.append(function)
        if function == "local_mcp_upload_draft_file":
            assert form["filename"] == "remote.txt"
            assert form["contentbase64"] == content_b64
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "draftitemid": 42,
                    "filename": "remote.txt",
                    "filesize": len(content),
                    "warnings": [],
                },
            )
        assert function == "local_mcp_populate_course"
        captured.update(form)
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 15,
                "sectionsprocessed": 1,
                "modulescreated": 1,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "modules": [
                    {"modname": "resource", "name": "Remote", "action": "created", "cmid": 99}
                ],
                "warnings": [],
            },
        )

    result = _upload_course_resource_impl(
        make_settings(),
        15,
        2,
        "Remote",
        "",
        filename="remote.txt",
        file_content_base64=content_b64,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["modules"][0]["cmid"] == 99
    assert functions == ["local_mcp_upload_draft_file", "local_mcp_populate_course"]
    assert captured["mode"] == "append"
    assert captured["sections[0][sectionnum]"] == "2"
    assert captured["sections[0][modules][0][draftitemid]"] == "42"


def test_upload_course_resource_both_sources_rejected(tmp_path: Path) -> None:
    """file_path + filename/base64 одновременно → invalidparameters без сетевых вызовов."""
    file_path = tmp_path / "notes.txt"
    file_path.write_bytes(b"content")
    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        calls.append(request.url.path)
        return httpx.Response(200, json={"success": True})

    result = _upload_course_resource_impl(
        make_settings(),
        15,
        1,
        "Notes",
        str(file_path),
        filename="remote.txt",
        file_content_base64=base64.b64encode(b"content").decode("ascii"),
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert result["errorcode"] == "invalidparameters"
    assert calls == []


def test_upload_course_resource_no_source_rejected() -> None:
    """Ни file_path, ни filename+base64 → invalidparameters без сетевых вызовов."""
    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        calls.append(request.url.path)
        return httpx.Response(200, json={"success": True})

    result = _upload_course_resource_impl(
        make_settings(),
        15,
        1,
        "Notes",
        "",
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert result["errorcode"] == "invalidparameters"
    assert calls == []


def test_upload_course_resource_base64_invalid() -> None:
    """Некорректный base64 → invalidbase64 без сетевых вызовов."""
    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        calls.append(request.url.path)
        return httpx.Response(200, json={"success": True})

    result = _upload_course_resource_impl(
        make_settings(),
        15,
        1,
        "Notes",
        "",
        filename="notes.txt",
        file_content_base64="not base64!!!",
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert result["errorcode"] == "invalidbase64"
    assert calls == []


def test_upload_course_resource_filename_path_traversal() -> None:
    """Попытки Path Traversal в filename → invalidfilename без сетевых вызовов."""
    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        calls.append(request.url.path)
        return httpx.Response(200, json={"success": True})

    content_b64 = base64.b64encode(b"content").decode("ascii")
    for bad_name in ("../x", "a/b.txt", "evil\x00.txt", ".."):
        result = _upload_course_resource_impl(
            make_settings(),
            15,
            1,
            "Notes",
            "",
            filename=bad_name,
            file_content_base64=content_b64,
            moodle_transport=httpx.MockTransport(handler),
        )
        assert result["success"] is False
        assert result["errorcode"] == "invalidfilename"
    assert calls == []


def test_upload_course_resource_remote_too_large() -> None:
    """Контент > 15 МБ → filetoolarge без сетевых вызовов."""
    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        calls.append(request.url.path)
        return httpx.Response(200, json={"success": True})

    huge = b"A" * (15 * 1024 * 1024 + 1)
    result = _upload_course_resource_impl(
        make_settings(),
        15,
        1,
        "Notes",
        "",
        filename="big.bin",
        file_content_base64=base64.b64encode(huge).decode("ascii"),
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert result["errorcode"] == "filetoolarge"
    assert calls == []


def test_course_schema_idnumber_validates() -> None:
    """idnumber: None допустим, 100 символов ок, 101 символ -> ValidationError."""
    schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "modules": [
                        {"type": "label", "content": "Текст"},
                        {"type": "page", "name": "P", "content": "x"},
                        {"type": "book", "name": "B"},
                        {"type": "resource", "name": "R", "file_path": "/tmp/a.txt"},
                        {"type": "url", "name": "U", "externalurl": "https://e.com/"},
                        {"type": "quiz", "name": "Q", "question_ids": [1]},
                    ]
                }
            ],
        }
    )
    for module in schema.sections[0].modules:
        assert module.idnumber is None

    long_ok = "a" * 100
    ok_schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "modules": [
                        {"type": "page", "name": "P", "idnumber": long_ok},
                    ]
                }
            ],
        }
    )
    assert section_to_payload(ok_schema.sections[0])["modules"][0]["idnumber"] == long_ok

    with pytest.raises(ValidationError):
        CourseSchema.model_validate(
            {
                "shortname": "c-1",
                "fullname": "Курс",
                "sections": [
                    {
                        "modules": [
                            {"type": "page", "name": "P", "idnumber": "a" * 101},
                        ]
                    }
                ],
            }
        )


def test_section_to_payload_label_content_canonical() -> None:
    """label: канонический текст в content; intro дублируется для совместимости; Markdown → HTML."""
    md_section = CourseSectionSchema(
        sectionnum=0,
        modules=[LabelModule(type="label", content="# Заголовок", content_format="markdown")],
    )
    md_payload = section_to_payload(md_section)["modules"][0]
    assert md_payload["modname"] == "label"
    assert md_payload["content"] == "<h1>Заголовок</h1>"
    assert md_payload["intro"] == md_payload["content"]
    assert md_payload["name"]  # сгенерировано из текста

    html_section = CourseSectionSchema(
        sectionnum=0,
        modules=[
            LabelModule(
                type="label",
                content="<p>HTML</p>",
                content_format="html",
                idnumber="LBL-1",
            ),
        ],
    )
    html_payload = section_to_payload(html_section)["modules"][0]
    assert html_payload["content"] == "<p>HTML</p>"
    assert html_payload["intro"] == "<p>HTML</p>"
    assert html_payload["idnumber"] == "LBL-1"


def test_section_to_payload_emits_idnumber() -> None:
    """section_to_payload кладёт idnumber во все типы модулей (пустая строка по умолчанию)."""
    schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "modules": [
                        {"type": "label", "content": "Метка", "idnumber": "L1"},
                        {"type": "page", "name": "P", "content": "x", "idnumber": "P1"},
                        {"type": "book", "name": "B", "idnumber": "B1"},
                        {
                            "type": "resource",
                            "name": "R",
                            "file_path": "/tmp/a.txt",
                            "idnumber": "R1",
                        },
                        {
                            "type": "url",
                            "name": "U",
                            "externalurl": "https://e.com/",
                            "idnumber": "U1",
                        },
                        {"type": "quiz", "name": "Q", "question_ids": [1], "idnumber": "Q1"},
                        {"type": "page", "name": "NoId", "content": "y"},
                    ]
                }
            ],
        }
    )
    payload = section_to_payload(schema.sections[0])
    idnumbers = [module["idnumber"] for module in payload["modules"]]
    assert idnumbers == ["L1", "P1", "B1", "R1", "U1", "Q1", ""]


def test_get_course_structure_passes_include_system() -> None:
    """include_system уходит в форму как 1/0 и пробрасывается из impl-функции."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured.clear()
        captured.update(dict(parse_qsl(request.content.decode())))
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

    transport = httpx.MockTransport(handler)
    for flag, expected in ((False, "0"), (True, "1")):
        result = _list_course_materials_impl(
            make_settings(),
            2,
            include_system=flag,
            moodle_transport=transport,
        )
        assert result["success"] is True
        assert captured["wsfunction"] == "local_mcp_get_course_structure"
        assert captured["include_system"] == expected


def test_populate_course_serializes_idnumber() -> None:
    """idnumber модуля уходит в форму populate_course (пустая строка по умолчанию)."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        # keep_blank_values: пустой idnumber тоже должен быть виден в форме.
        captured.update(dict(parse_qsl(request.content.decode(), keep_blank_values=True)))
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "sectionsprocessed": 1,
                "modulescreated": 1,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "modules": [],
                "warnings": [],
            },
        )

    schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "sectionnum": 1,
                    "modules": [
                        {"type": "page", "name": "Страница", "content": "Текст", "idnumber": "Q1"},
                        {"type": "page", "name": "Без номера", "content": "Текст"},
                    ],
                }
            ],
        }
    )
    with MoodleClient(
        settings=make_settings(),
        transport=httpx.MockTransport(handler),
    ) as client:
        client.populate_course(2, [section_to_payload(schema.sections[0])])

    assert captured["sections[0][modules][0][idnumber]"] == "Q1"
    assert captured["sections[0][modules][1][idnumber]"] == ""


def test_schema_list_defaults_are_not_shared() -> None:
    """default_factory=list: дефолтные списки моделей не разделяются экземплярами."""
    first = CourseSchema.model_validate({"shortname": "c-1", "fullname": "Курс"})
    second = CourseSchema.model_validate({"shortname": "c-2", "fullname": "Курс 2"})
    first.sections.append(CourseSectionSchema())
    assert second.sections == []

    book_first = BookModule(type="book", name="B1")
    book_second = BookModule(type="book", name="B2")
    book_first.chapters.append(BookChapterSchema(title="Глава"))
    assert book_second.chapters == []

    section_first = CourseSectionSchema()
    section_second = CourseSectionSchema()
    section_first.modules.append(LabelModule(type="label"))
    assert section_second.modules == []

    quiz_first = QuizModule(type="quiz", name="Q1")
    quiz_second = QuizModule(type="quiz", name="Q2")
    quiz_first.question_ids.append(1)
    assert quiz_second.question_ids == []


def test_populate_course_isolated() -> None:
    """MoodleClient.populate_course напрямую (без impl): payload и разбор ответа."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured.update(dict(parse_qsl(request.content.decode(), keep_blank_values=True)))
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 7,
                "sectionsprocessed": 1,
                "modulescreated": 1,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "modules": [
                    {"cmid": 12, "modname": "page", "name": "Страница", "action": "created"}
                ],
                "warnings": [],
            },
        )

    sections = [
        {
            "sectionnum": 1,
            "name": "Введение",
            "summary": "<p>HTML</p>",
            "visible": 1,
            "modules": [
                {
                    "modname": "page",
                    "name": "Страница",
                    "intro": "",
                    "content": "<p>Текст</p>",
                    "visible": 1,
                    "idnumber": "",
                }
            ],
        }
    ]
    with MoodleClient(
        settings=make_settings(),
        transport=httpx.MockTransport(handler),
    ) as client:
        result = client.populate_course(7, sections, mode="append", allow_shrink=True)

    assert result["success"] is True
    assert result["courseid"] == 7
    assert captured["wsfunction"] == "local_mcp_populate_course"
    assert captured["courseid"] == "7"
    assert captured["mode"] == "append"
    assert captured["allow_shrink"] == "1"
    assert captured["sections[0][sectionnum]"] == "1"
    assert captured["sections[0][modules][0][modname]"] == "page"


def test_idnumber_duplicates_rejected_by_schema() -> None:
    """Дубль непустого idnumber в одной секции → ValidationError (#58, путь A)."""
    with pytest.raises(ValidationError) as exc_info:
        CourseSchema.model_validate(
            {
                "shortname": "c-1",
                "fullname": "Курс",
                "sections": [
                    {
                        "sectionnum": 1,
                        "modules": [
                            {"type": "page", "name": "P1", "idnumber": "DUP"},
                            {"type": "page", "name": "P2", "idnumber": "DUP"},
                        ],
                    }
                ],
            }
        )
    assert "duplicate idnumber 'DUP'" in str(exc_info.value)


def test_idnumber_duplicates_across_sections_rejected() -> None:
    """Дубль idnumber в разных секциях тоже отклоняется (#58)."""
    with pytest.raises(ValidationError) as exc_info:
        CourseSchema.model_validate(
            {
                "shortname": "c-1",
                "fullname": "Курс",
                "sections": [
                    {"sectionnum": 1, "modules": [{"type": "page", "name": "P1", "idnumber": "X"}]},
                    {"sectionnum": 2, "modules": [{"type": "quiz", "name": "Q", "idnumber": "X"}]},
                ],
            }
        )
    assert "duplicate idnumber 'X'" in str(exc_info.value)


def test_idnumber_empty_values_not_duplicates() -> None:
    """None/пустая/пробельная строка idnumber дублями не считаются (#58)."""
    schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "sectionnum": 1,
                    "modules": [
                        {"type": "page", "name": "P1"},
                        {"type": "page", "name": "P2", "idnumber": ""},
                        {"type": "page", "name": "P3", "idnumber": "   "},
                    ],
                }
            ],
        }
    )
    assert len(schema.sections[0].modules) == 3


def test_upload_course_resource_without_resource_root_rejected(tmp_path: Path) -> None:
    """Пустой RESOURCE_ROOT отключает чтение локальных файлов (без сетевых вызовов)."""
    file_path = tmp_path / "notes.txt"
    file_path.write_bytes(b"content")
    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        calls.append(request.url.path)
        return httpx.Response(200, json={"success": True})

    result = _upload_course_resource_impl(
        make_settings(),
        15,
        1,
        "Notes",
        str(file_path),
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert result["errorcode"] == "resourcerootrequired"
    assert calls == []


def test_upload_course_resource_path_outside_root_rejected(tmp_path: Path) -> None:
    """file_path вне RESOURCE_ROOT (в т.ч. через ..) → отказ без сетевых вызовов."""
    root = tmp_path / "allowed"
    root.mkdir()
    secret = tmp_path / "secret.txt"
    secret.write_bytes(b"secret")
    calls: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        calls.append(request.url.path)
        return httpx.Response(200, json={"success": True})

    for candidate in (str(secret), str(root / ".." / "secret.txt")):
        result = _upload_course_resource_impl(
            make_settings(resource_root=str(root)),
            15,
            1,
            "Notes",
            candidate,
            moodle_transport=httpx.MockTransport(handler),
        )
        assert result["success"] is False
        assert result["errorcode"] == "resourcerootdenied"
    assert calls == []


def test_upload_course_resource_symlink_outside_root_rejected(tmp_path: Path) -> None:
    """Симлинк внутри RESOURCE_ROOT, ведущий наружу, отклоняется после resolve()."""
    root = tmp_path / "allowed"
    root.mkdir()
    secret = tmp_path / "secret.txt"
    secret.write_bytes(b"secret")
    link = root / "link.txt"
    link.symlink_to(secret)

    result = _upload_course_resource_impl(
        make_settings(resource_root=str(root)),
        15,
        1,
        "Notes",
        str(link),
        moodle_transport=httpx.MockTransport(lambda request: httpx.Response(200, json={})),
    )
    assert result["success"] is False
    assert result["errorcode"] == "resourcerootdenied"


def test_read_resource_relative_path_inside_resource_root(tmp_path: Path) -> None:
    """Относительный file_path резолвится внутри RESOURCE_ROOT (#51)."""
    (tmp_path / "guide.txt").write_bytes(b"guide")
    settings = make_settings(resource_root=str(tmp_path))

    result = _read_resource_file("guide.txt", settings.resource_root)

    assert isinstance(result, tuple)
    name, content = result
    assert name == "guide.txt"
    assert content == b"guide"


def test_read_resource_relative_path_traversal_blocked(tmp_path: Path) -> None:
    """Относительный file_path с .. выходит за RESOURCE_ROOT → resourcerootdenied (#51)."""
    settings = make_settings(resource_root=str(tmp_path))

    result = _read_resource_file("../secret.txt", settings.resource_root)

    assert isinstance(result, dict)
    assert result["success"] is False
    assert result["errorcode"] == "resourcerootdenied"


def test_course_schema_sectionnum_over_max_rejected() -> None:
    """sectionnum=201 выходит за верхнюю границу le=200 -> ValidationError."""
    with pytest.raises(ValidationError):
        CourseSectionSchema(sectionnum=201)

    # Граничные значения допустимы.
    assert CourseSectionSchema(sectionnum=-1).sectionnum == -1
    assert CourseSectionSchema(sectionnum=200).sectionnum == 200


def test_build_course_categoryname_sanitizes_slash() -> None:
    """fullname 'A/B' -> categoryname 'A-B/Quiz 1' (только fullname чистится от '/')."""
    captured: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        function = form.get("wsfunction", "")
        if function == "local_mcp_find_or_create_category":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "categoryid": 7,
                    "created": False,
                    "warnings": [],
                },
            )
        if function == "local_mcp_ensure_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "created": False,
                    "visible": 0,
                    "warnings": [],
                },
            )
        if function == "local_mcp_import_xml":
            captured.append(form.get("categoryname", ""))
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "imported": 1,
                    "skipped": 0,
                    "categoryid": 8,
                    "questionids": [42],
                    "warnings": [],
                },
            )
        if function == "local_mcp_populate_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "sectionsprocessed": 1,
                    "modulescreated": 1,
                    "modulesupdated": 0,
                    "modulesdeleted": 0,
                    "modules": [
                        {"modname": "quiz", "name": "Тест", "action": "created", "cmid": 72},
                    ],
                    "warnings": [],
                },
            )
        raise AssertionError(f"Неожиданный wsfunction: {function}")

    schema = CourseSchema.model_validate(
        {
            "shortname": "course-1",
            "fullname": "A/B",
            "sections": [
                {
                    "modules": [
                        {"type": "quiz", "name": "Тест", "xmlcontent": VALID_XML},
                    ]
                }
            ],
        }
    )

    result = _build_or_update_course_impl(
        make_settings(),
        "course-1",
        "A/B",
        "Категория",
        schema,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert captured == ["A-B/Quiz 1"]


def test_build_course_resource_preflight_before_network(tmp_path: Path) -> None:
    """Первый файл есть, второй отсутствует -> ToolFailure, ни одного сетевого вызова."""
    existing = tmp_path / "first.txt"
    existing.write_bytes(b"ok")
    missing = tmp_path / "second.txt"
    functions: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        functions.append(form.get("wsfunction", ""))
        return httpx.Response(200, json={"success": True})

    schema = CourseSchema.model_validate(
        {
            "shortname": "course-1",
            "fullname": "Тестовый курс",
            "sections": [
                {
                    "modules": [
                        {"type": "resource", "name": "First", "file_path": str(existing)},
                        {"type": "resource", "name": "Second", "file_path": str(missing)},
                    ]
                }
            ],
        }
    )

    result = _build_or_update_course_impl(
        make_settings(resource_root=str(tmp_path)),
        "course-1",
        "Тестовый курс",
        "Категория",
        schema,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "не найден" in result["error"]
    assert functions == []


def test_decode_resource_base64_with_newlines() -> None:
    """base64 с вставленными \\n/\\r (переносы строк) декодируется корректно."""
    content = b"line1\nline2"
    encoded = base64.b64encode(content).decode("ascii")
    broken = f"{encoded[:4]}\n{encoded[4:8]}\r\n{encoded[8:]}"

    prepared = _decode_resource_content("notes.txt", broken)
    assert isinstance(prepared, tuple)
    filename, decoded = prepared
    assert filename == "notes.txt"
    assert decoded == content


def test_assign_module_validation() -> None:
    """AssignModule: дефолты и отказы валидации для grade/submissiontypes/idnumber."""
    module = AssignModule(type="assign", name="HW")
    assert module.type == "assign"
    assert module.intro == ""
    assert module.idnumber is None
    assert module.duedate is None
    assert module.allowsubmissionsfromdate == 0
    assert module.grade == 100.0
    assert module.submissiontypes == "onlinetext"
    assert module.visible == 1

    with pytest.raises(ValidationError):
        AssignModule(type="assign", name="HW", grade=0)
    with pytest.raises(ValidationError):
        AssignModule(type="assign", name="HW", submissiontypes="pdf")
    with pytest.raises(ValidationError):
        AssignModule(type="assign", name="HW", idnumber="x" * 101)
    with pytest.raises(ValidationError):
        AssignModule(type="assign", name="")


def test_assign_section_to_payload() -> None:
    """section_to_payload: assign с duedate=None → 0, submissiontypes строкой."""
    section = CourseSectionSchema.model_validate(
        {
            "sectionnum": 1,
            "modules": [
                {
                    "type": "assign",
                    "name": "HW",
                    "intro": "**Do** it",
                    "duedate": None,
                    "allowsubmissionsfromdate": 0,
                    "grade": 75.5,
                    "submissiontypes": "onlinetext,file",
                    "visible": 0,
                }
            ],
        }
    )
    payload = section_to_payload(section)
    modules = payload["modules"]
    assert isinstance(modules, list)
    module = modules[0]
    assert module["modname"] == "assign"
    assert module["name"] == "HW"
    assert module["duedate"] == 0
    assert module["allowsubmissionsfromdate"] == 0
    assert module["grade"] == 75.5
    assert module["submissiontypes"] == "onlinetext,file"
    assert module["visible"] == 0
    assert "<strong>" in str(module["intro"])


def test_populate_course_serializes_assign_fields() -> None:
    """populate_course шлёт duedate/allowsubmissionsfromdate/grade/submissiontypes assign."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured.update(dict(parse_qsl(request.content.decode())))
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 2,
                "sectionsprocessed": 1,
                "modulescreated": 1,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "modules": [],
                "warnings": [],
            },
        )

    schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "sectionnum": 1,
                    "modules": [
                        {
                            "type": "assign",
                            "name": "HW",
                            "duedate": 1893456000,
                            "allowsubmissionsfromdate": 100,
                            "grade": 50.0,
                            "submissiontypes": "file",
                        }
                    ],
                }
            ],
        }
    )
    with MoodleClient(
        settings=make_settings(),
        transport=httpx.MockTransport(handler),
    ) as client:
        result = client.populate_course(2, [section_to_payload(schema.sections[0])])

    assert result["success"] is True
    assert captured["wsfunction"] == "local_mcp_populate_course"
    assert captured["sections[0][modules][0][modname]"] == "assign"
    assert captured["sections[0][modules][0][duedate]"] == "1893456000"
    assert captured["sections[0][modules][0][allowsubmissionsfromdate]"] == "100"
    assert captured["sections[0][modules][0][grade]"] == "50.0"
    assert captured["sections[0][modules][0][submissiontypes]"] == "file"


def test_upload_course_resource_does_not_send_section_summary(tmp_path: Path) -> None:
    """Загрузка ресурса не передаёт summary секции, чтобы не затирать его при append (#64)."""
    file_path = tmp_path / "notes.txt"
    file_path.write_bytes(b"content")
    captured: dict[str, str] = {}
    functions: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode(), keep_blank_values=True))
        function = form["wsfunction"]
        functions.append(function)
        if function == "local_mcp_upload_draft_file":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "draftitemid": 42,
                    "filename": "notes.txt",
                    "filesize": 7,
                    "warnings": [],
                },
            )
        assert function == "local_mcp_populate_course"
        captured.update(form)
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 15,
                "sectionsprocessed": 1,
                "modulescreated": 1,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "modules": [
                    {"modname": "resource", "name": "Notes", "action": "created", "cmid": 99}
                ],
                "warnings": [],
            },
        )

    result = _upload_course_resource_impl(
        make_settings(resource_root=str(tmp_path)),
        15,
        2,
        "Notes",
        str(file_path),
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert functions == ["local_mcp_upload_draft_file", "local_mcp_populate_course"]
    assert captured["mode"] == "append"
    assert "sections[0][summary]" not in captured


def test_populate_course_section_summary_serialization() -> None:
    """Отсутствующий summary не уходит в payload; явная пустая строка уходит (#63/#64)."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured.clear()
        captured.update(dict(parse_qsl(request.content.decode(), keep_blank_values=True)))
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 7,
                "sectionsprocessed": 1,
                "modulescreated": 0,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "warnings": [],
            },
        )

    with MoodleClient(
        settings=make_settings(),
        transport=httpx.MockTransport(handler),
    ) as client:
        client.populate_course(7, [{"sectionnum": 1, "name": "S", "modules": []}], mode="append")
        assert "sections[0][summary]" not in captured

        client.populate_course(
            7, [{"sectionnum": 1, "name": "S", "summary": "", "modules": []}], mode="append"
        )
        assert captured["sections[0][summary]"] == ""


def test_quiz_omitted_fields_are_not_serialized_as_write_defaults() -> None:
    """Пропущенные intro/visible/maxgrade quiz не превращаются в значения записи."""
    schema = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [{"modules": [{"type": "quiz", "name": "Q", "question_ids": [1]}]}],
        }
    )
    payload = section_to_payload(schema.sections[0])["modules"][0]
    assert "intro" not in payload
    assert "visible" not in payload
    assert "maxgrade" not in payload

    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured.clear()
        captured.update(dict(parse_qsl(request.content.decode(), keep_blank_values=True)))
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 7,
                "sectionsprocessed": 1,
                "modulescreated": 0,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "warnings": [],
            },
        )

    with MoodleClient(settings=make_settings(), transport=httpx.MockTransport(handler)) as client:
        client.populate_course(7, [section_to_payload(schema.sections[0])])
    assert "sections[0][modules][0][intro]" not in captured
    assert "sections[0][modules][0][visible]" not in captured
    assert "sections[0][modules][0][maxgrade]" not in captured


def test_quiz_explicit_fields_are_serialized_without_loss() -> None:
    """Явные intro='', visible=0/1 и maxgrade уходят в REST без потери."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured.clear()
        captured.update(dict(parse_qsl(request.content.decode(), keep_blank_values=True)))
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 7,
                "sectionsprocessed": 1,
                "modulescreated": 0,
                "modulesupdated": 0,
                "modulesdeleted": 0,
                "warnings": [],
            },
        )

    schema_hidden = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "modules": [
                        {
                            "type": "quiz",
                            "name": "Q",
                            "intro": "",
                            "visible": 0,
                            "maxgrade": 17.5,
                            "question_ids": [1],
                        }
                    ]
                }
            ],
        }
    )
    schema_shown = CourseSchema.model_validate(
        {
            "shortname": "c-1",
            "fullname": "Курс",
            "sections": [
                {
                    "modules": [
                        {
                            "type": "quiz",
                            "name": "Q",
                            "visible": 1,
                            "question_ids": [1],
                        }
                    ]
                }
            ],
        }
    )
    with MoodleClient(settings=make_settings(), transport=httpx.MockTransport(handler)) as client:
        client.populate_course(7, [section_to_payload(schema_hidden.sections[0])])
        assert captured["sections[0][modules][0][intro]"] == ""
        assert captured["sections[0][modules][0][visible]"] == "0"
        assert captured["sections[0][modules][0][maxgrade]"] == "17.5"
        client.populate_course(7, [section_to_payload(schema_shown.sections[0])])
        assert captured["sections[0][modules][0][visible]"] == "1"
