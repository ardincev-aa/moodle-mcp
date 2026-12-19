"""Тесты MCP-сервера (шаги 7, 9): логика без сети, через ``httpx.MockTransport``.

Реальные Moodle и внешняя LLM не нужны: транспорт подменяется в чистых impl-функциях.

@package mcp-server
"""

from __future__ import annotations

import asyncio
import base64
from pathlib import Path
from urllib.parse import parse_qsl

import httpx
import pytest
from pydantic import ValidationError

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
    markdown_to_html,
    section_to_payload,
)
from moodle_mcp.course_tools import _decode_resource_content, _read_resource_file
from moodle_mcp.moodle_client import (
    DeleteEmptySectionsResult,
    MoodleApiError,
    MoodleClient,
    MoodleConfigError,
    MoodleHTTPError,
    Settings,
    normalize_ws_bool,
)
from moodle_mcp.quiz_builder import (
    MAX_QUESTIONS_PER_REQUEST,
    QuizBuildError,
    QuizQuestionSpec,
    ShortAnswerSpec,
    build_quiz_xml,
)
from moodle_mcp.quiz_xml import QuizXmlError
from moodle_mcp.quiz_xml import validate_quiz_xml as validate_xml
from moodle_mcp.server import (
    BearerAuthMiddleware,
    _bearer_token_ok,
    _build_or_update_course_impl,
    _create_quiz_impl,
    _delete_empty_sections_impl,
    _find_courses_impl,
    _generate_quiz_xml_impl,
    _get_course_materials_impl,
    _import_quiz_xml_impl,
    _list_course_materials_impl,
    _resolve_course_id,
    _upload_course_resource_impl,
    build_or_update_course,
    cleanup_empty_sections,
    find_courses,
    get_course_materials,
    mcp,
    parse_transport_args,
    resolve_auth_token,
)
from moodle_mcp.server import validate_quiz_xml as tool_validate_quiz_xml

VALID_XML = (
    "<quiz>"
    '  <question type="multichoice">'
    "    <name><text>Вопрос 1</text></name>"
    '    <questiontext format="html">'
    "<text><![CDATA[Сколько секунд в минуте?]]></text></questiontext>"
    "    <defaultgrade>1.0000000</defaultgrade><single>true</single>"
    '    <answer fraction="0" format="html"><text><![CDATA[30]]></text></answer>'
    '    <answer fraction="100" format="html"><text><![CDATA[60]]></text></answer>'
    "  </question>"
    "</quiz>"
)


def make_settings(**overrides: str) -> Settings:
    """Settings без влияния реального .env: все значения заданы явно."""
    base = {
        "moodle_url": "http://moodle.test",
        "moodle_token": "test-token",
        "moodle_service": "mcp",
    }
    return Settings(**{**base, **overrides})


def moodle_transport(json_body: dict[str, object]) -> httpx.MockTransport:
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(200, json=json_body)

    return httpx.MockTransport(handler)


# === validate_quiz_xml (чистая функция, сеть не нужна) ========================


def test_validate_tool_ok() -> None:
    result = tool_validate_quiz_xml(VALID_XML)
    assert result["valid"] is True
    assert result["question_count"] == 1


def test_validate_wrong_root_tag() -> None:
    result = tool_validate_quiz_xml("<html><body>not a quiz</body></html>")
    assert result["valid"] is False
    assert "<quiz>" in result["error"]


def test_validate_broken_syntax() -> None:
    result = tool_validate_quiz_xml("<quiz><unclosed></quiz>")
    assert result["valid"] is False
    assert "ParseError" in result["error"]


UNESCAPED_TAG_XML = (
    "<quiz>"
    '  <question type="multichoice">'
    "    <name><text>Вопрос с плейсхолдером</text></name>"
    '    <questiontext format="html">'
    "<text><![CDATA[Введите значение в поле <порт>.]]></text></questiontext>"
    "    <defaultgrade>1.0000000</defaultgrade><single>true</single>"
    '    <answer fraction="0" format="html"><text><![CDATA[80]]></text></answer>'
    '    <answer fraction="100" format="html"><text><![CDATA[8080]]></text></answer>'
    "  </question>"
    "</quiz>"
)

ALLOWED_TAG_XML = (
    "<quiz>"
    '  <question type="multichoice">'
    "    <name><text>Вопрос с разметкой</text></name>"
    '    <questiontext format="html">'
    "<text><![CDATA[<b>Жирный</b> текст.]]></text></questiontext>"
    "    <defaultgrade>1.0000000</defaultgrade><single>true</single>"
    '    <answer fraction="0" format="html"><text><![CDATA[80]]></text></answer>'
    '    <answer fraction="100" format="html"><text><![CDATA[8080]]></text></answer>'
    "  </question>"
    "</quiz>"
)


def test_validate_warns_on_unescaped_angle_brackets() -> None:
    result = tool_validate_quiz_xml(UNESCAPED_TAG_XML)
    assert result["valid"] is True
    assert result["question_count"] == 1
    warnings = result.get("warnings") or []
    assert any("<порт>" in warning for warning in warnings)


def test_validate_no_warning_for_allowed_html_tags() -> None:
    result = tool_validate_quiz_xml(ALLOWED_TAG_XML)
    assert result["valid"] is True
    assert not result.get("warnings")


CATEGORY_XML = '<quiz>  <category name="Категория A" path="/Категория A"></category></quiz>'

CATEGORY_AND_QUESTION_XML = VALID_XML.replace(
    '<question type="multichoice">',
    '<question type="category">\n'
    "  <name><text>Категория</text></name>\n"
    "</question>\n"
    '<question type="multichoice">',
)


def test_validate_counts_only_real_questions_not_category_nodes() -> None:
    """<question type="category"> — служебный узел категории, не должен попадать в подсчёт."""
    result = tool_validate_quiz_xml(CATEGORY_AND_QUESTION_XML)
    assert result["valid"] is True
    assert result["question_count"] == 1
    assert "category" not in result["types"]


def test_validate_category_only_document_is_invalid() -> None:
    """Документ из одних category-узлов импортировать нечего — валидация должна отклонить."""
    result = tool_validate_quiz_xml(CATEGORY_XML)
    assert result["valid"] is False
    assert "вопрос" in result["error"].lower() or "<quiz>" not in str(result.get("types", ""))


# === validate_quiz_xml: семантика (Issue #17) =================================

# Контрольный дефект #17: feedback «Неверно...» стоит у правильного варианта.
INVERTED_FEEDBACK_XML = (
    '<quiz><question type="truefalse"><name><text>Видимость курса</text></name>'
    '<questiontext format="html"><text><![CDATA[<p>Новый курс виден сразу.</p>]]></text>'
    "</questiontext>"
    '<answer fraction="0" format="html"><text>true</text>'
    '<feedback format="html"><text></text></feedback></answer>'
    '<answer fraction="100" format="html"><text>false</text>'
    '<feedback format="html"><text><![CDATA[<p>Неверно. Курс скрыт до настройки.</p>]]></text>'
    "</feedback></answer></question></quiz>"
)

CONSISTENT_FEEDBACK_XML = (
    '<quiz><question type="truefalse"><name><text>Видимость курса</text></name>'
    '<questiontext format="html"><text><![CDATA[<p>Новый курс виден сразу.</p>]]></text>'
    "</questiontext>"
    '<answer fraction="0" format="html"><text>true</text>'
    '<feedback format="html"><text>Неверно. Курс скрыт.</text></feedback></answer>'
    '<answer fraction="100" format="html"><text>false</text>'
    '<feedback format="html"><text>Верно. Курс скрыт.</text></feedback></answer>'
    "</question></quiz>"
)

CJK_INJECTION_XML = (
    '<quiz><question type="multichoice"><name><text>Ресурсы</text></name>'
    '<questiontext format="html"><text><![CDATA[Выберите верный вариант.]]></text></questiontext>'
    '<answer fraction="100" format="html">'
    "<text><![CDATA[Ресурсы 只提供 просмотр.]]></text></answer>"
    '<answer fraction="0" format="html"><text><![CDATA[Ресурсы оцениваются.]]></text></answer>'
    "</question></quiz>"
)


def test_validate_truefalse_accepts_consistent_feedback() -> None:
    result = tool_validate_quiz_xml(CONSISTENT_FEEDBACK_XML)
    assert result["valid"] is True
    assert "warnings" not in result


def test_validate_truefalse_rejects_inverted_feedback() -> None:
    """Дефект #17: fraction=100 с подписью «Неверно» — жёсткая ошибка."""
    result = tool_validate_quiz_xml(INVERTED_FEEDBACK_XML)
    assert result["valid"] is False
    assert "feedback" in result["error"]


def test_validate_truefalse_rejects_feedback_only_on_wrong_answer() -> None:
    xml = (
        '<quiz><question type="truefalse"><name><text>TF</text></name>'
        '<questiontext format="html"><text>Утверждение</text></questiontext>'
        '<answer fraction="100" format="html"><text>true</text></answer>'
        '<answer fraction="0" format="html"><text>false</text>'
        '<feedback format="html"><text>Неверно. Это не так.</text></feedback></answer>'
        "</question></quiz>"
    )
    result = tool_validate_quiz_xml(xml)
    assert result["valid"] is False
    assert "перепутаны" in result["error"]


def test_validate_truefalse_warns_on_empty_feedback() -> None:
    """Пустой feedback у обоих вариантов — не блокер, но предупреждение агенту."""
    xml = (
        '<quiz><question type="truefalse"><name><text>TF</text></name>'
        '<questiontext format="html"><text>Утверждение</text></questiontext>'
        '<answer fraction="100" format="html"><text>true</text></answer>'
        '<answer fraction="0" format="html"><text>false</text></answer>'
        "</question></quiz>"
    )
    result = tool_validate_quiz_xml(xml)
    assert result["valid"] is True
    assert any("пустой feedback" in warning for warning in result["warnings"])


def test_validate_truefalse_requires_fraction_pair() -> None:
    xml = (
        '<quiz><question type="truefalse"><name><text>TF</text></name>'
        '<questiontext format="html"><text>Утверждение</text></questiontext>'
        '<answer fraction="100" format="html"><text>true</text></answer>'
        "</question></quiz>"
    )
    result = tool_validate_quiz_xml(xml)
    assert result["valid"] is False
    assert "fraction" in result["error"]


def test_validate_rejects_cjk_mixed_with_cyrillic() -> None:
    """Иероглиф внутри русского текста — ошибка (языковая проверка)."""
    result = tool_validate_quiz_xml(CJK_INJECTION_XML)
    assert result["valid"] is False
    assert "иероглифы" in result["error"]


# === generate_quiz_xml: детерминированная сборка ==============================


def test_generate_multichoice_from_agent_spec() -> None:
    """Сборка без LLM: fraction=100 достаётся единственному correct-варианту."""
    result = _generate_quiz_xml_impl(
        [
            {
                "questiontext": "Сколько секунд в минуте?",
                "answers": [{"text": "30"}, {"text": "60", "correct": True}, {"text": "90"}],
            }
        ]
    )
    assert result["success"] is True
    assert result["question_count"] == 1
    assert result["types"] == {"multichoice": 1}
    xml = result["xmlcontent"]
    correct_block = xml.split('fraction="100"', 1)[1].split("</answer>", 1)[0]
    assert "<![CDATA[60]]>" in correct_block
    assert "Верно." in correct_block
    assert tool_validate_quiz_xml(xml)["valid"] is True


def test_generate_truefalse_ties_feedback_to_correct_variant() -> None:
    """Дефект #17 невозможен структурно: «Верно» всегда у fraction=100."""
    result = _generate_quiz_xml_impl(
        [
            QuizQuestionSpec(
                type="truefalse",
                questiontext="Новый курс Moodle виден всем сразу после создания.",
                truefalse_answer=False,
                correct_feedback="Верно. По умолчанию курс скрыт.",
                incorrect_feedback="Неверно. Курс скрыт до настройки видимости.",
            )
        ]
    )
    assert result["success"] is True
    xml = result["xmlcontent"]
    correct_block = xml.split('fraction="100"', 1)[1].split("</answer>", 1)[0]
    assert "<text>false</text>" in correct_block
    assert "Верно. По умолчанию" in correct_block
    wrong_block = xml.split('fraction="0"', 1)[1].split("</answer>", 1)[0]
    assert "<text>true</text>" in wrong_block
    assert "Неверно. Курс скрыт" in wrong_block
    assert tool_validate_quiz_xml(xml)["valid"] is True


def test_generate_truefalse_true_answer() -> None:
    """truefalse_answer=True: fraction=100 у варианта «true»."""
    result = _generate_quiz_xml_impl(
        [
            {
                "type": "truefalse",
                "questiontext": "Земля вращается вокруг Солнца.",
                "truefalse_answer": True,
            }
        ]
    )
    assert result["success"] is True
    correct_block = result["xmlcontent"].split('fraction="100"', 1)[1].split("</answer>", 1)[0]
    assert "<text>true</text>" in correct_block
    assert "Верно." in correct_block


def test_generate_rejects_empty_question_list() -> None:
    result = _generate_quiz_xml_impl([])
    assert result["success"] is False
    assert "хотя бы один вопрос" in result["error"]


def test_generate_rejects_too_many_questions() -> None:
    question = {"type": "truefalse", "questiontext": "Утверждение.", "truefalse_answer": True}
    result = _generate_quiz_xml_impl([question] * (MAX_QUESTIONS_PER_REQUEST + 1))
    assert result["success"] is False
    assert "слишком много вопросов" in result["error"]


def test_generate_rejects_two_correct_answers() -> None:
    result = _generate_quiz_xml_impl(
        [
            {
                "questiontext": "Выберите вариант.",
                "answers": [{"text": "A", "correct": True}, {"text": "B", "correct": True}],
            }
        ]
    )
    assert result["success"] is False
    assert "ровно один вариант" in result["error"]


def test_generate_rejects_truefalse_without_answer() -> None:
    result = _generate_quiz_xml_impl([{"type": "truefalse", "questiontext": "Утверждение."}])
    assert result["success"] is False
    assert "truefalse_answer" in result["error"]


def test_generate_rejects_unknown_field() -> None:
    """extra=forbid: опечатка в имени поля не должна молча игнорироваться."""
    result = _generate_quiz_xml_impl(
        [{"questiontext": "Текст.", "truefalse_answer": True, "answer": "да"}]
    )
    assert result["success"] is False
    assert "Некорректное описание вопросов" in result["error"]


def test_generate_validator_blocks_cjk_text() -> None:
    """Собранный XML проверяется валидатором: иероглифы в русском тексте блокируются."""
    result = _generate_quiz_xml_impl(
        [
            {
                "questiontext": "Выберите верный вариант.",
                "answers": [
                    {"text": "Ресурсы 只提供 просмотр.", "correct": True},
                    {"text": "Ресурсы оцениваются."},
                ],
            }
        ]
    )
    assert result["success"] is False
    assert "не прошёл валидацию" in result["error"]


def test_generate_sanitizes_unescaped_angle_brackets() -> None:
    """Плейсхолдеры <порт>/<ВАШ_ТОКЕН>/<unknown> экранируются, <b> сохраняется."""
    result = _generate_quiz_xml_impl(
        [
            {
                "questiontext": "Укажите <порт>, <ВАШ_ТОКЕН> и <unknown>.",
                "answers": [
                    {"text": "<b>жирный</b> вариант", "correct": True},
                    {"text": "<script>alert(1)</script>"},
                ],
            }
        ]
    )
    assert result["success"] is True
    xml = result["xmlcontent"]
    assert "&lt;порт&gt;" in xml
    assert "&lt;ВАШ_ТОКЕН&gt;" in xml
    assert "&lt;unknown&gt;" in xml
    assert "<b>жирный</b>" in xml
    assert "&lt;script&gt;" in xml
    assert "<script>" not in xml
    assert tool_validate_quiz_xml(xml)["valid"] is True


def test_generate_sanitize_keeps_valid_entities_and_name() -> None:
    """Голый & экранируется, валидные entity не задваиваются; name не санитизируется."""
    result = _generate_quiz_xml_impl(
        [
            {
                "name": "<b>Заголовок</b>",
                "questiontext": "A & B и &amp; C.",
                "type": "truefalse",
                "truefalse_answer": True,
                "correct_feedback": "Верно &amp; точка.",
            }
        ]
    )
    assert result["success"] is True
    xml = result["xmlcontent"]
    assert "<b>Заголовок</b>" in xml
    assert "A &amp; B и &amp; C." in xml
    assert "Верно &amp; точка." in xml
    assert tool_validate_quiz_xml(xml)["valid"] is True


def test_generate_escapes_tags_with_attributes() -> None:
    """Теги с атрибутами (onclick/style) экранируются и не остаются HTML-ом в XML."""
    result = _generate_quiz_xml_impl(
        [
            {
                "questiontext": '<p onclick="alert(1)">Текст</p> и <b style="x">жирный</b>',
                "answers": [
                    {"text": '<span onerror="x()">вариант</span>', "correct": True},
                    {"text": "<br/>перенос"},
                ],
            }
        ]
    )
    assert result["success"] is True
    xml = result["xmlcontent"]
    # Теги с атрибутами остаются только как экранированный текст.
    assert '<p onclick="alert(1)">' not in xml
    assert "<b style=" not in xml
    assert '<span onerror="x()">' not in xml
    assert '&lt;p onclick="alert(1)"&gt;' in xml
    # Голые теги без атрибутов по-прежнему сохраняются.
    assert "<br/>перенос" in xml
    result2 = _generate_quiz_xml_impl(
        [
            {
                "questiontext": "<p>текст</p>",
                "answers": [{"text": "<b>a</b>", "correct": True}, {"text": "<i>b</i>"}],
            }
        ]
    )
    assert result2["success"] is True
    assert "<p>текст</p>" in result2["xmlcontent"]
    assert "<b>a</b>" in result2["xmlcontent"]
    assert "<i>b</i>" in result2["xmlcontent"]


def test_generate_tool_schema_uses_structured_questions() -> None:
    """Схема тула отражает контракт: список вопросов вместо темы для LLM."""
    result = asyncio.run(mcp.list_tools())
    tools = result if isinstance(result, list) else getattr(result, "tools", [])
    tool = next(t for t in tools if t.name == "generate_quiz_xml")
    properties = _input_schema(tool)["properties"]
    assert isinstance(properties, dict)
    # Версионно-независимая проверка: mcp 2.4.x изменил схему (убрал "title"),
    # поэтому сверяем только структуру — type/items/$ref.
    assert properties["questions"]["type"] == "array"
    assert properties["questions"]["items"]["$ref"] == "#/$defs/QuizQuestionSpec"


# === import_quiz_xml ==========================================================


def test_import_success() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        assert request.url.path == "/webservice/rest/server.php"
        assert form["wsfunction"] == "local_mcp_import_xml"
        assert form["courseid"] == "2"
        assert "<quiz>" in form["xmlcontent"]
        return httpx.Response(
            200,
            json={
                "success": True,
                "imported": 1,
                "categoryid": 7,
                "warnings": [],
            },
        )

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["imported"] == 1


def test_import_categoryname_passed_through() -> None:
    """categoryname уходит в WS-запрос как есть."""

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        assert form["categoryname"] == "Категория A"
        return httpx.Response(200, json={"success": True, "imported": 1})

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        categoryname="Категория A",
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True


def test_import_local_validation_before_network() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        raise AssertionError("Сеть не должна вызываться при невалидном XML")

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        "<root></root>",
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "не прошёл валидацию" in result["error"]


def test_import_ws_exception_maps_to_structured_result() -> None:
    body = {"exception": "Invalid context id specified", "errorcode": "importfailed"}
    result = _import_quiz_xml_impl(
        make_settings(),
        99,
        VALID_XML,
        moodle_transport=moodle_transport(body),
    )
    assert result["success"] is False
    assert "Invalid context" in result["error"]
    assert result.get("errorcode") == "importfailed"


def test_import_ws_exception_prefers_message_over_exception() -> None:
    """При наличии message он важнее имени PHP-класса из exception.

    Регресс: раньше data.get('exception') проверялся раньше message, и клиент
    возвращал 'Moodle API: core\\exception\\moodle_exception' вместо
    человекочитаемого текста (например, quizshrinkblocked).
    """
    body = {
        "exception": "core\\exception\\moodle_exception",
        "errorcode": "quizshrinkblocked",
        "message": "Refusing to shrink the quiz from 4 to 2 question(s). "
        "Pass allow_shrink=true to override.",
    }
    result = _import_quiz_xml_impl(
        make_settings(),
        99,
        VALID_XML,
        moodle_transport=moodle_transport(body),
    )
    assert result["success"] is False
    assert "Refusing to shrink the quiz from 4 to 2 question(s)." in result["error"]
    assert "moodle_exception" not in result["error"]
    assert result.get("errorcode") == "quizshrinkblocked"


def test_import_success_false_maps_to_structured_result() -> None:
    body = {"success": False, "warnings": ["Ошибка при создании банка вопросов"]}
    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=moodle_transport(body),
    )
    assert result["success"] is False
    assert "ошибка" in result["error"].lower()


def test_import_missing_token_gives_config_error() -> None:
    """Нет токена — понятная конфигурационная ошибка без исключений."""

    def handler(request: httpx.Request) -> httpx.Response:
        raise AssertionError("При пустом токене сети не должно быть")

    result = _import_quiz_xml_impl(
        make_settings(moodle_token=""),
        2,
        VALID_XML,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "MOODLE_TOKEN" in result["error"]


def test_import_moodle_http_error() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(500, text="Internal Server Error")

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "HTTP 500" in result["error"]


@pytest.mark.parametrize("status_code", [301, 302])
def test_import_redirect_diagnosed_wwwroot_mismatch(status_code: int) -> None:
    """3xx с Location — диагностика несовпадения MOODLE_URL/$CFG->wwwroot (#23)."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            status_code,
            headers={"Location": "http://moodle.test/login/index.php"},
            text="",
        )

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert f"HTTP {status_code}" in result["error"]
    assert "wwwroot" in result["error"]
    assert "MOODLE_URL" in result["error"]


def test_import_http_401_token_hint() -> None:
    """401 — токен недействителен/истёк; значение токена не утекает (#24)."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(401, text="<html>Invalid token</html>")

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "HTTP 401" in result["error"]
    assert "MOODLE_TOKEN" in result["error"]
    assert "test-token" not in result["error"]


def test_import_http_403_html_access_denied_hint() -> None:
    """403 с HTML-телом — доступ запрещён + подсказка про enablewebservices (#23/#24)."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(403, text="<html>Access denied</html>")

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "HTTP 403" in result["error"]
    assert "доступ запрещён" in result["error"]
    assert "enablewebservices" in result["error"]
    assert "test-token" not in result["error"]


def test_import_http_404_endpoint_hint() -> None:
    """404 — эндпоинт не найден, подсказка про MOODLE_URL (#24)."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(404, text="Not found")

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "HTTP 404" in result["error"]
    assert "MOODLE_URL" in result["error"]


def test_import_http_500_html_sanitized_no_token_leak() -> None:
    """500 с HTML и токеном в теле — сниппет санитизирован, токен не протёк (#24)."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            500,
            text="<html><body>Internal Server Error wstoken=test-token</body></html>",
        )

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "HTTP 500" in result["error"]
    assert "Ошибка сервера Moodle" in result["error"]
    assert "test-token" not in result["error"]
    assert "wstoken=***" in result["error"]


def test_import_non_json_body_sanitized_no_token_leak() -> None:
    """2xx с HTML-телом и токеном в нём — токен не протёк в сообщение (#24)."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(200, text="<html>Вход в систему wstoken=test-token</html>")

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "не является JSON" in result["error"]
    assert "test-token" not in result["error"]
    assert "wstoken=***" in result["error"]


def test_import_non_object_json_body_no_token_leak() -> None:
    """2xx с JSON-массивом и токеном в элементе — токен не протёк (#24)."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(200, json=["wstoken=test-token"])

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "не object" in result["error"]
    assert "test-token" not in result["error"]
    assert "wstoken=***" in result["error"]


def test_import_non_json_body_token_at_limit_boundary_masked() -> None:
    """Токен на границе обрезки сниппета не остаётся обрезанным фрагментом (#24)."""

    def handler(request: httpx.Request) -> httpx.Response:
        # Токен начинается на 296-м символе, лимит сниппета — 300: без маскирования
        # до обрезки в сообщение попал бы фрагмент 'test'.
        return httpx.Response(200, text="A" * 296 + "test-token" + "B" * 20)

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "не является JSON" in result["error"]
    assert "test-token" not in result["error"]
    assert "***" in result["error"]


def test_import_closes_http_client_on_success(monkeypatch: pytest.MonkeyPatch) -> None:
    """Клиент обязан закрываться после импорта (менеджер контекста), иначе течёт соединение."""
    closed: list[bool] = []
    original_close = MoodleClient.close

    def spy_close(self: MoodleClient) -> None:
        closed.append(True)
        original_close(self)

    monkeypatch.setattr(MoodleClient, "close", spy_close)
    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=moodle_transport({"success": True}),
    )
    assert result["success"] is True
    assert closed == [True]


def test_import_closes_http_client_on_api_error(monkeypatch: pytest.MonkeyPatch) -> None:
    """Даже при MoodleApiError клиент должен быть закрыт."""
    closed: list[bool] = []
    original_close = MoodleClient.close

    def spy_close(self: MoodleClient) -> None:
        closed.append(True)
        original_close(self)

    monkeypatch.setattr(MoodleClient, "close", spy_close)
    body = {"exception": "Invalid context id specified", "errorcode": "importfailed"}
    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=moodle_transport(body),
    )
    assert result["success"] is False
    assert closed == [True]


# === create_quiz ===============================================================


def test_create_quiz_success() -> None:
    """Форма запроса содержит все параметры, ответ пробрасывается в CreateQuizResult."""

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        assert request.url.path == "/webservice/rest/server.php"
        assert form["wsfunction"] == "local_mcp_create_quiz"
        assert form["courseid"] == "2"
        assert form["name"] == "Контрольная"
        # Массив кодируется индексным синтаксисом questionids[idx].
        assert form["questionids[0]"] == "7"
        assert form["questionids[1]"] == "8"
        assert form["maxgrade"] == "10.0"
        return httpx.Response(
            200,
            json={
                "success": True,
                "quizid": 5,
                "cmid": 9,
                "url": "http://moodle.test/mod/quiz/view.php?id=9",
                "addedcount": 2,
            },
        )

    result = _create_quiz_impl(
        make_settings(),
        2,
        "Контрольная",
        questionids=[7, 8],
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["quizid"] == 5
    assert result["cmid"] == 9
    assert result["url"] == "http://moodle.test/mod/quiz/view.php?id=9"
    assert result["addedcount"] == 2


def test_create_quiz_empty_questionids() -> None:
    """Без вопросов форма не должна содержать ключей questionids[…]."""

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        assert not any(key.startswith("questionids[") for key in form)
        return httpx.Response(
            200,
            json={
                "success": True,
                "quizid": 5,
                "cmid": 9,
                "url": "http://moodle.test/mod/quiz/view.php?id=9",
                "addedcount": 0,
            },
        )

    result = _create_quiz_impl(
        make_settings(),
        2,
        "Пустой тест",
        questionids=[],
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["addedcount"] == 0


def test_create_quiz_invalid_name() -> None:
    """Пустое название — controlled-ошибка до любых сетевых вызовов."""

    def handler(request: httpx.Request) -> httpx.Response:
        raise AssertionError("При невалидном name сеть не должна вызываться")

    result = _create_quiz_impl(
        make_settings(),
        2,
        "   ",
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "name" in result["error"]


def test_create_quiz_non_int_questionid() -> None:
    """questionids со строкой вместо числа — controlled-ошибка без сети."""

    def handler(request: httpx.Request) -> httpx.Response:
        raise AssertionError("При невалидном questionids сеть не должна вызываться")

    result = _create_quiz_impl(
        make_settings(),
        2,
        "Тест",
        questionids=["abc"],
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert "questionids" in result["error"]


def test_create_quiz_ws_exception_maps_to_structured_result() -> None:
    """exception/errorcode от Moodle маппятся в ToolFailure со success=false."""
    body = {"exception": "Course not found", "errorcode": "createquiz_courseinvalid"}
    result = _create_quiz_impl(
        make_settings(),
        99,
        "Тест",
        moodle_transport=moodle_transport(body),
    )
    assert result["success"] is False
    assert "Course not found" in result["error"]
    assert result.get("errorcode") == "createquiz_courseinvalid"


def test_import_result_includes_questionids() -> None:
    """_import_quiz_xml_impl пробрасывает questionids из ответа WS."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json={
                "success": True,
                "imported": 1,
                "categoryid": 3,
                "questionids": [41, 42],
                "warnings": [],
            },
        )

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        VALID_XML,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert result["questionids"] == [41, 42]


def test_env_file_path_is_absolute() -> None:
    """Путь к .env разрешается от файла модуля, а не от CWD — он должен быть абсолютным."""
    env_file = Path(str(Settings.model_config.get("env_file", "")))
    assert env_file.is_absolute()


@pytest.mark.parametrize(
    "bad_url",
    ["localhost:8080", "ftp://moodle.test", "http://", "not-a-url"],
)
def test_validate_config_rejects_bad_url(bad_url: str) -> None:
    """URL без схемы http/https или без хоста — понятная конфигурационная ошибка."""
    with pytest.raises(MoodleConfigError):
        make_settings(moodle_url=bad_url).validate_config()


@pytest.mark.parametrize(
    "good_url",
    ["http://moodle.test:8080/", "https://moodle.example.com"],
)
def test_validate_config_accepts_good_url(good_url: str) -> None:
    """Корректные URL со схемой и хостом проходят валидацию."""
    make_settings(moodle_url=good_url).validate_config()


# === list_course_materials (шаг 9) ============================================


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
                        "visible": True,
                        "available": True,
                        "modules": [
                            {
                                "cmid": 10,
                                "modname": "page",
                                "name": "P",
                                "visible": True,
                                "uservisible": True,
                                "supported": True,
                                "char_count_estimate": 12,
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


# === get_course_materials (шаг 9) =============================================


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


# === markdown_to_html (шаг 5) ===================================================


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


# === Валидация CourseSchema (шаг 5) =============================================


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


# === Оркестрация build_or_update_course (шаг 7) ==================================


def _build_course_mock_transport() -> tuple[httpx.MockTransport, list[str]]:
    """MockTransport с ответами по wsfunction; фиксирует порядок вызовов."""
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
                    "visible": form.get("visible", "0"),
                    "warnings": [],
                },
            )
        if function == "local_mcp_import_xml":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "imported": 1,
                    "skipped": 0,
                    "categoryid": 8,
                    "questionids": [42],
                    "warnings": [{"warningcode": "x", "item": None}],
                },
            )
        if function == "local_mcp_populate_course":
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "courseid": 15,
                    "sectionsprocessed": 1,
                    "modulescreated": 2,
                    "modulesupdated": 1,
                    "modulesdeleted": 0,
                    "modules": [
                        {"modname": "book", "name": "Книга", "action": "updated", "cmid": 71},
                    ],
                    "warnings": [],
                },
            )
        raise AssertionError(f"Неожиданный wsfunction: {function}")

    return httpx.MockTransport(handler), calls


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
                    "visible": form.get("visible", "0"),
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
                    "visible": form.get("visible", "0"),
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
                    "visible": form.get("visible", "0"),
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
                    "visible": form.get("visible", "0"),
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

    schema = CourseSchema.model_validate({"shortname": "c", "fullname": "C"})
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
                    "visible": form.get("visible", "0"),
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


# === Регистрация инструментов ==================================================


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


def _input_schema(tool: object) -> dict[str, object]:
    """JSON Schema входных параметров Tool (совместимо с input_schema / inputSchema)."""
    raw = getattr(tool, "input_schema", None)
    if raw is None:
        raw = getattr(tool, "inputSchema", None)
    assert isinstance(raw, dict)
    return raw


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


# === find_courses (шаг 6) =====================================================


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


# === _resolve_course_id (шаг 6) ===============================================


class _StubCourseClient:
    """Двойник MoodleClient: только find_courses (для _resolve_course_id)."""

    def __init__(
        self,
        courses: list[dict[str, object]],
        *,
        pages: list[list[dict[str, object]]] | None = None,
    ) -> None:
        self.pages = pages if pages is not None else [courses]
        self.calls: list[dict[str, object]] = []

    def find_courses(
        self,
        query: str = "",
        category_id: int = 0,
        offset: int = 0,
        limit: int = 20,
    ) -> dict[str, object]:
        self.calls.append(
            {
                "query": query,
                "category_id": category_id,
                "offset": offset,
                "limit": limit,
            }
        )
        index = len(self.calls) - 1
        page = self.pages[index] if index < len(self.pages) else []
        return {
            "success": True,
            "courses": page,
            "has_more": index + 1 < len(self.pages),
        }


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


# === Резолв shortname в инструментах чтения материалов (шаг 6) ================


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
                        "visible": True,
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
        return httpx.Response(200, json={"success": True, "courses": [], "warnings": []})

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


# === cleanup_empty_sections (шаг 8) =============================================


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


# === Ресурсы: ResourceModule + upload_draft_file + upload_course_resource ======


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


# === url-модуль и per-module visible (шаги 4–5) ===============================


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


# === Удалённая передача файла: filename + file_content_base64 =====================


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


# === Issue #14: сериализация bool в form-data Moodle REST WS ======================


def test_normalize_ws_bool_converts_nested_values() -> None:
    """bool → 1/0 рекурсивно; вложенные dict/list/tuple обходятся, прочее не трогаем."""
    source = {
        "flag": True,
        "off": False,
        "nested": {"dryrun": True, "items": [False, 0, "text", None]},
        "tuple": (True, "1"),
        "number": 1,
        "text": "false",
    }
    assert normalize_ws_bool(source) == {
        "flag": 1,
        "off": 0,
        "nested": {"dryrun": 1, "items": [0, 0, "text", None]},
        "tuple": [1, "1"],
        "number": 1,
        "text": "false",
    }
    assert normalize_ws_bool(True) == 1
    assert normalize_ws_bool(False) == 0
    assert normalize_ws_bool("true") == "true"
    assert normalize_ws_bool(None) is None


@pytest.mark.parametrize(("dry_run", "expected"), [(True, "1"), (False, "0")])
def test_delete_empty_sections_bool_form_values(dry_run: bool, expected: str) -> None:
    """dry_run уходит в Moodle как '1'/'0' (PARAM_BOOL), а не 'true'/'false'."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured.update(dict(parse_qsl(request.content.decode())))
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 15,
                "deletedcount": 0,
                "sections": [],
                "warnings": [],
            },
        )

    with MoodleClient(
        settings=make_settings(),
        transport=httpx.MockTransport(handler),
    ) as client:
        result = client.delete_empty_sections(15, dry_run=dry_run)

    assert result["success"] is True
    assert captured["wsfunction"] == "local_mcp_delete_empty_sections"
    assert captured["courseid"] == "15"
    assert captured["dryrun"] == expected


@pytest.mark.parametrize("dry_run", [True, False])
def test_cleanup_empty_sections_dry_run_form_value(dry_run: bool) -> None:
    """Инструмент cleanup_empty_sections шлёт dryrun=1/0 для dry_run True/False."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured.update(dict(parse_qsl(request.content.decode())))
        return httpx.Response(
            200,
            json={
                "success": True,
                "courseid": 15,
                "deletedcount": 0,
                "sections": [],
                "warnings": [],
            },
        )

    result = _delete_empty_sections_impl(
        make_settings(),
        15,
        dry_run,
        moodle_transport=httpx.MockTransport(handler),
    )

    assert result["success"] is True
    assert captured["dryrun"] == ("1" if dry_run else "0")


def test_parse_transport_args_defaults_stdio(monkeypatch: pytest.MonkeyPatch) -> None:
    """Без CLI-флагов и env — дефолтный транспорт stdio с параметрами по умолчанию."""
    for var in (
        "MCP_TRANSPORT",
        "MCP_HOST",
        "MCP_PORT",
        "MCP_PATH",
        "MCP_MAX_REQUEST_BODY_SIZE",
    ):
        monkeypatch.delenv(var, raising=False)

    config = parse_transport_args([])

    assert config["transport"] == "stdio"
    assert config["host"] == "127.0.0.1"
    assert config["port"] == 8000
    assert config["streamable_http_path"] == "/mcp"
    assert config["max_request_body_size"] == 26_214_400


def test_parse_transport_args_env_vars(monkeypatch: pytest.MonkeyPatch) -> None:
    """Env-переменные задают транспорт и параметры, когда CLI-флагов нет."""
    monkeypatch.setenv("MCP_TRANSPORT", "streamable-http")
    monkeypatch.setenv("MCP_HOST", "0.0.0.0")
    monkeypatch.setenv("MCP_PORT", "9000")
    monkeypatch.setenv("MCP_PATH", "/custom")
    monkeypatch.setenv("MCP_MAX_REQUEST_BODY_SIZE", "1048576")

    config = parse_transport_args([])

    assert config["transport"] == "streamable-http"
    assert config["host"] == "0.0.0.0"
    assert config["port"] == 9000
    assert config["streamable_http_path"] == "/custom"
    assert config["max_request_body_size"] == 1_048_576


def test_parse_transport_args_cli_overrides_env(monkeypatch: pytest.MonkeyPatch) -> None:
    """CLI-флаги приоритетнее переменных окружения."""
    monkeypatch.setenv("MCP_TRANSPORT", "sse")
    monkeypatch.setenv("MCP_HOST", "0.0.0.0")
    monkeypatch.setenv("MCP_PORT", "9000")

    config = parse_transport_args(
        [
            "--transport",
            "streamable-http",
            "--host",
            "127.0.0.1",
            "--port",
            "8000",
        ]
    )

    assert config["transport"] == "streamable-http"
    assert config["host"] == "127.0.0.1"
    assert config["port"] == 8000


def test_parse_transport_args_rejects_unknown_transport(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    """Неизвестный транспорт отклоняется ValueError и через CLI, и через env."""
    monkeypatch.delenv("MCP_TRANSPORT", raising=False)

    with pytest.raises(ValueError, match="Неизвестный транспорт"):
        parse_transport_args(["--transport", "grpc"])

    monkeypatch.setenv("MCP_TRANSPORT", "grpc")
    with pytest.raises(ValueError, match="Неизвестный транспорт"):
        parse_transport_args([])


# === idnumber модулей (шаг 4, v0.7.0) ========================================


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


# === include_system и idnumber (шаг 5, v0.7.0) ===============================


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


# === shortanswer (шаг 1: quiz_builder) ========================================


def test_generate_shortanswer_from_agent_spec() -> None:
    """shortanswer: строка в answers становится вариантом с fraction=100."""
    result = _generate_quiz_xml_impl(
        [{"type": "shortanswer", "questiontext": "Сколько секунд в минуте?", "answers": ["60"]}]
    )
    assert result["success"] is True
    assert result["types"] == {"shortanswer": 1}
    xml = result["xmlcontent"]
    assert "<usecase>0</usecase>" in xml
    assert 'fraction="100"' in xml
    assert "<![CDATA[60]]>" in xml
    assert tool_validate_quiz_xml(xml)["valid"] is True


def test_generate_shortanswer_usecase_and_fraction() -> None:
    """usecase=True даёт <usecase>1</usecase>; доли и feedback переносятся в XML."""
    result = _generate_quiz_xml_impl(
        [
            QuizQuestionSpec(
                type="shortanswer",
                usecase=True,
                questiontext="Столица Франции?",
                answers=[
                    ShortAnswerSpec(text="Paris", fraction=100, feedback="<p>Верно.</p>"),
                    ShortAnswerSpec(text="Lyon", fraction=0),
                ],
            )
        ]
    )
    assert result["success"] is True
    xml = result["xmlcontent"]
    assert "<usecase>1</usecase>" in xml
    assert '<answer fraction="100" format="html">' in xml
    assert '<answer fraction="0" format="html">' in xml
    assert "<![CDATA[<p>Верно.</p>]]>" in xml
    assert tool_validate_quiz_xml(xml)["valid"] is True


def test_generate_shortanswer_requires_100_fraction() -> None:
    """Без варианта с fraction=100 сборка падает с QuizBuildError."""
    with pytest.raises(QuizBuildError, match="fraction=100"):
        build_quiz_xml(
            [
                {
                    "type": "shortanswer",
                    "questiontext": "Вопрос",
                    "answers": [{"text": "ответ", "fraction": 50}],
                }
            ]
        )


def test_generate_shortanswer_wildcard_and_hyphens() -> None:
    """Wildcard и дефисы в ответах сохраняются дословно: sanitize_html их не искажает."""
    result = _generate_quiz_xml_impl(
        [
            {
                "type": "shortanswer",
                "questiontext": "Назовите команду и профиль",
                "answers": ["uv run pytest*", "e2e-staging"],
            }
        ]
    )
    assert result["success"] is True
    xml = result["xmlcontent"]
    assert "<![CDATA[uv run pytest*]]>" in xml
    assert "<![CDATA[e2e-staging]]>" in xml
    assert tool_validate_quiz_xml(xml)["valid"] is True


# === shortanswer (шаг 2: quiz_xml) ============================================

SHORTANSWER_XML = (
    "<quiz>"
    '  <question type="shortanswer">'
    "    <name><text>Короткий ответ</text></name>"
    '    <questiontext format="html">'
    "<text><![CDATA[Сколько секунд в минуте?]]></text></questiontext>"
    "    <defaultgrade>1.0000000</defaultgrade>"
    "    <usecase>0</usecase>"
    '    <answer fraction="100" format="html"><text><![CDATA[60]]></text></answer>'
    '    <answer fraction="0" format="html"><text><![CDATA[30]]></text></answer>'
    "  </question>"
    "</quiz>"
)


def test_validate_shortanswer_ok() -> None:
    """Корректный shortanswer: <usecase> 0/1 и вариант с fraction=100."""
    info = validate_xml(SHORTANSWER_XML)
    assert info.question_count == 1
    assert info.types == {"shortanswer": 1}


def test_validate_shortanswer_missing_usecase() -> None:
    """Отсутствующий <usecase> — ошибка валидации."""
    broken = SHORTANSWER_XML.replace("<usecase>0</usecase>", "")
    with pytest.raises(QuizXmlError, match="usecase"):
        validate_xml(broken)


def test_validate_shortanswer_no_100_fraction_answer() -> None:
    """Нет варианта с fraction=100 и непустым <text> — ошибка валидации."""
    broken = SHORTANSWER_XML.replace(
        '<answer fraction="100" format="html">', '<answer fraction="50" format="html">'
    )
    with pytest.raises(QuizXmlError, match='fraction="100"'):
        validate_xml(broken)


def test_validate_shortanswer_empty_feedback_warning() -> None:
    """Пустой <feedback> у варианта shortanswer — некритичное предупреждение (#60)."""
    info = validate_xml(SHORTANSWER_XML)
    assert any(
        "shortanswer" in warning and "пустой feedback" in warning for warning in info.warnings
    )


def test_validate_shortanswer_feedback_present_no_warning() -> None:
    """Варианты с непустым <feedback> не дают предупреждений о пустом feedback."""
    xml = SHORTANSWER_XML.replace(
        "<text><![CDATA[60]]></text>",
        "<text><![CDATA[60]]></text><feedback>Шестьдесят секунд.</feedback>",
    ).replace(
        "<text><![CDATA[30]]></text>",
        "<text><![CDATA[30]]></text><feedback>Тридцать секунд.</feedback>",
    )
    info = validate_xml(xml)
    assert not any("shortanswer" in warning for warning in info.warnings)


# === create_quiz: санитизация intro (шаг 3) ===================================


def test_create_quiz_sanitizes_intro() -> None:
    """intro очищается по whitelist: <script> и on*-атрибуты вырезаются до отправки."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured.update(dict(parse_qsl(request.content.decode())))
        return httpx.Response(
            200,
            json={
                "success": True,
                "quizid": 5,
                "cmid": 9,
                "url": "http://moodle.test/mod/quiz/view.php?id=9",
                "addedcount": 0,
            },
        )

    result = _create_quiz_impl(
        make_settings(),
        2,
        "Тест",
        intro='<p>ok</p><script>alert(1)</script><a onclick="x">z</a>',
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    # nh3 вырезает <script> с содержимым и on*-атрибуты, добавляя rel="noopener noreferrer".
    assert captured["intro"] == '<p>ok</p><a rel="noopener noreferrer">z</a>'
    assert "script" not in captured["intro"]
    assert "onclick" not in captured["intro"]


# === Issue #9: immutable defaults и негативные pytest (шаг 4) =================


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


def test_moodle_http_error_exposes_status_code() -> None:
    """HTTP 5xx: MoodleHTTPError несёт status_code, а токен маскируется в тексте."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(503, text="<html>Service Unavailable</html>")

    with (
        MoodleClient(
            settings=make_settings(),
            transport=httpx.MockTransport(handler),
        ) as client,
        pytest.raises(MoodleHTTPError) as exc_info,
    ):
        client.populate_course(2, [])

    assert exc_info.value.status_code == 503
    assert "503" in str(exc_info.value)
    assert "test-token" not in str(exc_info.value)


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
                "modules": [{"cmid": 12, "modname": "page", "action": "created"}],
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


# === RESOURCE_ROOT: локальный file_path ограничен каталогом ====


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


# === Bearer-аутентификация streamable-http ==================================


def test_bearer_token_ok_variants() -> None:
    """Сравнение заголовка Authorization: только точный Bearer-токен."""
    assert _bearer_token_ok("Bearer secret", "secret") is True
    assert _bearer_token_ok("bearer secret", "secret") is True
    assert _bearer_token_ok("Bearer wrong", "secret") is False
    assert _bearer_token_ok("Basic secret", "secret") is False
    assert _bearer_token_ok("secret", "secret") is False
    assert _bearer_token_ok(None, "secret") is False
    assert _bearer_token_ok("Bearer secret", "") is False


def test_resolve_auth_token_outside_loopback(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    """Вне loopback без MCP_AUTH_TOKEN запуск запрещён; на 127.0.0.1 — допустим."""
    monkeypatch.delenv("MCP_AUTH_TOKEN", raising=False)
    with pytest.raises(ValueError, match="MCP_AUTH_TOKEN"):
        resolve_auth_token("0.0.0.0")
    assert resolve_auth_token("127.0.0.1") == ""

    monkeypatch.setenv("MCP_AUTH_TOKEN", "  s3cret  ")
    assert resolve_auth_token("0.0.0.0") == "s3cret"


def _middleware_call(authorization: str | None) -> tuple[list[dict[str, object]], list[str]]:
    """Прогнать один HTTP-запрос через BearerAuthMiddleware (sent-сообщения и вызовы app)."""
    sent: list[dict[str, object]] = []
    calls: list[str] = []

    async def app(scope: dict[str, object], receive: object, send: object) -> None:
        calls.append(str(scope.get("path")))

    async def receive() -> dict[str, object]:
        return {"type": "http.request", "body": b"", "more_body": False}

    async def send(message: dict[str, object]) -> None:
        sent.append(message)

    headers: list[tuple[bytes, bytes]] = []
    if authorization is not None:
        headers.append((b"authorization", authorization.encode("latin-1")))
    scope: dict[str, object] = {"type": "http", "path": "/mcp", "headers": headers}

    wrapped = BearerAuthMiddleware(app, "secret")  # type: ignore[arg-type]
    asyncio.run(wrapped(scope, receive, send))  # type: ignore[arg-type]
    return sent, calls


def test_bearer_middleware_rejects_missing_or_wrong_token() -> None:
    """Без верного Bearer-токена запрос получает 401 и приложение не вызывается."""
    for header in (None, "Bearer wrong", "Basic secret"):
        sent, calls = _middleware_call(header)
        assert calls == []
        assert sent[0]["type"] == "http.response.start"
        assert sent[0]["status"] == 401
        headers = sent[0]["headers"]
        assert isinstance(headers, list)
        assert (b"www-authenticate", b"Bearer") in headers


def test_bearer_middleware_passes_authorized_request() -> None:
    """Верный Bearer-токен пропускает запрос во внутреннее приложение."""
    sent, calls = _middleware_call("Bearer secret")
    assert sent == []
    assert calls == ["/mcp"]


# === W9/W10/W11: валидация и границы (шаг 6) ==================================


def test_course_schema_sectionnum_over_max_rejected() -> None:
    """sectionnum=201 выходит за верхнюю границу le=200 -> ValidationError."""
    with pytest.raises(ValidationError):
        CourseSectionSchema(sectionnum=201)

    # Граничные значения допустимы.
    assert CourseSectionSchema(sectionnum=-1).sectionnum == -1
    assert CourseSectionSchema(sectionnum=200).sectionnum == 200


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


def test_import_invalid_xml_has_quizvalidationfailed_errorcode() -> None:
    """Невалидный XML в _import_quiz_xml_impl -> errorcode='quizvalidationfailed'."""

    def handler(request: httpx.Request) -> httpx.Response:
        raise AssertionError("Сеть не должна вызываться при невалидном XML")

    result = _import_quiz_xml_impl(
        make_settings(),
        2,
        "<root></root>",
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is False
    assert result.get("errorcode") == "quizvalidationfailed"
    assert "не прошёл валидацию" in result["error"]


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


# === Этап 3 (mod_assign): AssignModule и сериализация (шаг 6) ==================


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
