"""Тесты импорта XML в Moodle (local_mcp_import_xml) — без сети.

Реальные Moodle и внешняя LLM не нужны: транспорт подменяется в чистых impl-функциях.

@package mcp-server"""

from __future__ import annotations

from urllib.parse import parse_qsl

import httpx
import pytest

from helpers import (
    VALID_XML,
    make_settings,
    moodle_transport,
)
from moodle_mcp.moodle_client import MoodleClient
from moodle_mcp.server import _import_quiz_xml_impl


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
