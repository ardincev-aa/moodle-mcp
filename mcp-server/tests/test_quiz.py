"""Тесты сборки и валидации XML теста (quiz_builder, quiz_xml, create_quiz) — без сети.

Реальные Moodle и внешняя LLM не нужны: транспорт подменяется в чистых impl-функциях.

@package mcp-server"""

from __future__ import annotations

import asyncio
from urllib.parse import parse_qsl

import httpx
import pytest

from helpers import (
    ALLOWED_TAG_XML,
    CATEGORY_AND_QUESTION_XML,
    CATEGORY_XML,
    CJK_INJECTION_XML,
    CONSISTENT_FEEDBACK_XML,
    INVERTED_FEEDBACK_XML,
    SHORTANSWER_XML,
    UNESCAPED_TAG_XML,
    VALID_XML,
    _input_schema,
    make_settings,
    moodle_transport,
    read_structure_fixture,
)
from moodle_mcp.quiz_builder import (
    MAX_QUESTIONS_PER_REQUEST,
    QuizBuildError,
    QuizQuestionSpec,
    ShortAnswerSpec,
    build_quiz_xml,
)
from moodle_mcp.quiz_xml import (
    QuizXmlError,
)
from moodle_mcp.quiz_xml import (
    validate_quiz_xml as validate_xml,
)
from moodle_mcp.server import (
    _create_quiz_impl,
    _generate_quiz_xml_impl,
    mcp,
)
from moodle_mcp.server import (
    validate_quiz_xml as tool_validate_quiz_xml,
)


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


STRUCTURE_INVALID_FIXTURES = (
    "invalid_root_html.xml",
    "invalid_root_Quiz.xml",
    "invalid_xmlns_default.xml",
    "invalid_prefixed_root.xml",
    "invalid_prefixed_question.xml",
    "invalid_nested_question.xml",
    "invalid_empty_quiz.xml",
    "invalid_category_only.xml",
    "invalid_broken.xml",
)


@pytest.mark.parametrize("fixture", STRUCTURE_INVALID_FIXTURES)
def test_validate_structure_invalid_shared_fixtures(fixture: str) -> None:
    """Shared quiz_xml fixtures (issue #79) must be rejected — same set as PHPUnit step 3."""
    result = tool_validate_quiz_xml(read_structure_fixture(fixture))
    assert result["valid"] is False
    assert result.get("error")


STRUCTURE_VALID_FIXTURES: tuple[tuple[str, int], ...] = (
    ("valid_two_questions.xml", 2),
    ("valid_category_then_question.xml", 1),
)


@pytest.mark.parametrize(("fixture", "expected_count"), STRUCTURE_VALID_FIXTURES)
def test_validate_structure_valid_shared_fixtures(fixture: str, expected_count: int) -> None:
    result = tool_validate_quiz_xml(read_structure_fixture(fixture))
    assert result["valid"] is True
    assert result["question_count"] == expected_count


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
