"""Общие хелперы и тестовые данные для тестов MCP-сервера.

Сеть не используется: транспорт Moodle подменяется через ``httpx.MockTransport``.

@package mcp-server"""

from __future__ import annotations

import asyncio
from pathlib import Path
from urllib.parse import parse_qsl

import httpx

from moodle_mcp.moodle_client import Settings
from moodle_mcp.server import BearerAuthMiddleware

QUIZ_XML_STRUCTURE_FIXTURES_DIR = (
    Path(__file__).resolve().parent.parent.parent
    / "moodle-code/public/local/mcp/tests/fixtures/quiz_xml"
)


def read_structure_fixture(filename: str) -> str:
    """Load shared Moodle XML structure fixture (issue #79), same path as PHP plugin tests."""
    path = QUIZ_XML_STRUCTURE_FIXTURES_DIR / filename
    if not path.is_file():
        msg = f"Missing structure fixture: {filename}"
        raise FileNotFoundError(msg)
    return path.read_text(encoding="utf-8")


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


CATEGORY_XML = '<quiz>  <category name="Категория A" path="/Категория A"></category></quiz>'


CATEGORY_AND_QUESTION_XML = VALID_XML.replace(
    '<question type="multichoice">',
    '<question type="category">\n'
    "  <name><text>Категория</text></name>\n"
    "</question>\n"
    '<question type="multichoice">',
)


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
                    "visible": int(form.get("visible", "0") or 0),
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


def _input_schema(tool: object) -> dict[str, object]:
    """JSON Schema входных параметров Tool (совместимо с input_schema / inputSchema)."""
    raw = getattr(tool, "input_schema", None)
    if raw is None:
        raw = getattr(tool, "inputSchema", None)
    assert isinstance(raw, dict)
    return raw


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
