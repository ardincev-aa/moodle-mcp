"""Тесты инструмента update_module (шаг 5): схема, payload, ошибки — без сети.

Транспорт Moodle подменяется через ``httpx.MockTransport``; реальная сеть не нужна.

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

from moodle_mcp.course_tools import UpdateModuleSchema, _update_module_impl
from moodle_mcp.moodle_client import MoodleClient, Settings
from moodle_mcp.server import mcp

OK_RESPONSE: dict[str, object] = {
    "success": True,
    "cmid": 101,
    "action": "updated",
    "warnings": [],
}


def make_settings(**overrides: str) -> Settings:
    """Settings без влияния реального .env: все значения заданы явно."""
    base = {
        "moodle_url": "http://moodle.test",
        "moodle_token": "test-token",
        "moodle_service": "mcp",
    }
    return Settings(**{**base, **overrides})


def capture_handler(
    captured: dict[str, str],
    calls: list[str] | None = None,
    response: dict[str, object] | None = None,
) -> httpx.MockTransport:
    """MockTransport, сохраняющий form-data последнего POST в ``captured``."""

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode(), keep_blank_values=True))
        if calls is not None:
            calls.append(form.get("wsfunction", ""))
        captured.update(form)
        return httpx.Response(200, json=response or OK_RESPONSE)

    return httpx.MockTransport(handler)


def test_schema_requires_cmid() -> None:
    """cmid обязателен — без него ValidationError."""
    with pytest.raises(ValidationError):
        UpdateModuleSchema.model_validate({"name": "Страница"})


@pytest.mark.parametrize(
    ("field", "value"),
    [("visible", 2), ("visible", -1), ("display", 7), ("display", -1)],
)
def test_schema_rejects_out_of_range(field: str, value: int) -> None:
    """visible вне 0..1 и display вне 0..6 → ValidationError."""
    with pytest.raises(ValidationError):
        UpdateModuleSchema.model_validate({"cmid": 1, field: value})


def test_schema_idnumber_too_long() -> None:
    """idnumber длиннее 100 символов → ValidationError."""
    with pytest.raises(ValidationError):
        UpdateModuleSchema.model_validate({"cmid": 1, "idnumber": "x" * 101})


def test_schema_rejects_empty_name() -> None:
    """name="" → ValidationError (#57): пустое имя не должно уходить в PHP no-op."""
    with pytest.raises(ValidationError):
        UpdateModuleSchema.model_validate({"cmid": 1, "name": ""})


def test_update_module_sends_only_explicit_fields() -> None:
    """Только cmid → payload содержит лишь cmid/draftitemid/idnumber (#57/#61/#62)."""
    captured: dict[str, str] = {}
    schema = UpdateModuleSchema(cmid=109)
    result = _update_module_impl(
        make_settings(), 109, schema, moodle_transport=capture_handler(captured)
    )
    assert result["success"] is True
    assert captured["wsfunction"] == "local_mcp_update_module"
    assert captured["cmid"] == "109"
    assert captured["draftitemid"] == "0"
    assert captured["idnumber"] == ""
    for absent in ("name", "intro", "content", "externalurl", "display", "visible"):
        assert absent not in captured


def test_update_module_empty_intro_clears_field() -> None:
    """Явный intro="" отправляется (очистка поля, #61), а не пропускается."""
    captured: dict[str, str] = {}
    schema = UpdateModuleSchema.model_validate({"cmid": 110, "intro": ""})
    result = _update_module_impl(
        make_settings(), 110, schema, moodle_transport=capture_handler(captured)
    )
    assert result["success"] is True
    assert captured["intro"] == ""
    assert "name" not in captured


def test_update_module_tool_registered() -> None:
    """Инструмент update_module зарегистрирован и экспонирует поля схемы."""
    result = asyncio.run(mcp.list_tools())
    tools = result if isinstance(result, list) else getattr(result, "tools", [])
    tool = next(t for t in tools if t.name == "update_module")
    raw = getattr(tool, "input_schema", None)
    if raw is None:
        raw = getattr(tool, "inputSchema", None)
    assert isinstance(raw, dict)
    props = raw["properties"]["schema"]["$ref"]
    assert props == "#/$defs/UpdateModuleSchema"
    assert "cmid" in raw["$defs"]["UpdateModuleSchema"]["properties"]


def test_update_page_payload() -> None:
    """page: name/intro/content (Markdown → HTML) и visible уходят в WS."""
    captured: dict[str, str] = {}
    schema = UpdateModuleSchema(
        cmid=101, name="Новая", intro="**Intro**", content="## Раздел", visible=0
    )
    result = _update_module_impl(
        make_settings(), 101, schema, moodle_transport=capture_handler(captured)
    )
    assert result["success"] is True
    assert result["cmid"] == 101
    assert result["action"] == "updated"
    assert captured["wsfunction"] == "local_mcp_update_module"
    assert captured["cmid"] == "101"
    assert captured["name"] == "Новая"
    assert "<strong>Intro</strong>" in captured["intro"]
    assert "<h2>Раздел</h2>" in captured["content"]
    assert captured["visible"] == "0"


def test_update_book_payload_chapters() -> None:
    """book: главы уходят индексным синтаксисом chapters[k][title/content/subchapter]."""
    captured: dict[str, str] = {}
    schema = UpdateModuleSchema.model_validate(
        {
            "cmid": 102,
            "name": "Книга",
            "chapters": [
                {"title": "Глава 1", "content": "Текст", "subchapter": 0},
                {"title": "Подглава", "content": "**Жирный**", "subchapter": 1},
            ],
        }
    )
    result = _update_module_impl(
        make_settings(), 102, schema, moodle_transport=capture_handler(captured)
    )
    assert result["success"] is True
    assert captured["chapters[0][title]"] == "Глава 1"
    assert captured["chapters[0][subchapter]"] == "0"
    assert captured["chapters[1][title]"] == "Подглава"
    assert captured["chapters[1][subchapter]"] == "1"
    assert "<strong>Жирный</strong>" in captured["chapters[1][content]"]


def test_update_url_payload() -> None:
    """url: externalurl и display уходят в WS."""
    captured: dict[str, str] = {}
    schema = UpdateModuleSchema(
        cmid=103, name="Ссылка", externalurl="https://example.com", display=2
    )
    result = _update_module_impl(
        make_settings(), 103, schema, moodle_transport=capture_handler(captured)
    )
    assert result["success"] is True
    assert captured["externalurl"] == "https://example.com"
    assert captured["display"] == "2"


def test_update_label_payload_content() -> None:
    """label: содержимое уходит в content (Markdown → HTML); незаданные поля не шлются."""
    captured: dict[str, str] = {}
    schema = UpdateModuleSchema(cmid=104, name="Метка", content="Привет")
    result = _update_module_impl(
        make_settings(), 104, schema, moodle_transport=capture_handler(captured)
    )
    assert result["success"] is True
    assert "<p>Привет</p>" in captured["content"]
    assert "intro" not in captured


def test_update_resource_uploads_file_with_draftitemid(tmp_path: Path) -> None:
    """resource: file_path от RESOURCE_ROOT → upload_draft_file → draftitemid в WS."""
    (tmp_path / "guide.txt").write_bytes(b"guide")
    functions: list[str] = []
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        form = dict(parse_qsl(request.content.decode()))
        function = form["wsfunction"]
        functions.append(function)
        if function == "local_mcp_upload_draft_file":
            assert form["filename"] == "guide.txt"
            assert form["contentbase64"] == base64.b64encode(b"guide").decode("ascii")
            return httpx.Response(
                200,
                json={
                    "success": True,
                    "draftitemid": 77,
                    "filename": "guide.txt",
                    "filesize": 5,
                    "warnings": [],
                },
            )
        captured.update(form)
        return httpx.Response(200, json=OK_RESPONSE)

    schema = UpdateModuleSchema(cmid=105, name="Файл", file_path="guide.txt", display=6)
    result = _update_module_impl(
        make_settings(resource_root=str(tmp_path)),
        105,
        schema,
        moodle_transport=httpx.MockTransport(handler),
    )
    assert result["success"] is True
    assert functions == ["local_mcp_upload_draft_file", "local_mcp_update_module"]
    assert captured["wsfunction"] == "local_mcp_update_module"
    assert captured["draftitemid"] == "77"
    assert captured["display"] == "6"


def test_update_file_outside_root_rejected(tmp_path: Path) -> None:
    """file_path вне RESOURCE_ROOT → resourcerootdenied без сетевых вызовов."""
    root = tmp_path / "allowed"
    root.mkdir()
    (tmp_path / "secret.txt").write_bytes(b"secret")
    calls: list[str] = []
    schema = UpdateModuleSchema(cmid=106, name="Файл", file_path=str(tmp_path / "secret.txt"))
    result = _update_module_impl(
        make_settings(resource_root=str(root)),
        106,
        schema,
        moodle_transport=capture_handler({}, calls),
    )
    assert result["success"] is False
    assert result.get("errorcode") == "resourcerootdenied"
    assert calls == []


def test_update_both_file_sources_rejected(tmp_path: Path) -> None:
    """file_path + filename одновременно → invalidparameters без сетевых вызовов."""
    (tmp_path / "a.txt").write_bytes(b"a")
    calls: list[str] = []
    schema = UpdateModuleSchema(
        cmid=107,
        name="Файл",
        file_path="a.txt",
        filename="b.txt",
        file_content_base64=base64.b64encode(b"b").decode("ascii"),
    )
    result = _update_module_impl(
        make_settings(resource_root=str(tmp_path)),
        107,
        schema,
        moodle_transport=capture_handler({}, calls),
    )
    assert result["success"] is False
    assert result.get("errorcode") == "invalidparameters"
    assert calls == []


def test_update_moodle_error_preserves_errorcode() -> None:
    """exception/errorcode/message от Moodle → ToolFailure.errorcode и текст message."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json={
                "exception": "required_capability_exception",
                "errorcode": "nopermissions",
                "message": "Sorry, you do not have the required capability",
            },
        )

    schema = UpdateModuleSchema(cmid=108, name="X")
    result = _update_module_impl(
        make_settings(), 108, schema, moodle_transport=httpx.MockTransport(handler)
    )
    assert result["success"] is False
    assert result.get("errorcode") == "nopermissions"
    assert "capability" in result["error"]


def test_update_success_false_becomes_tool_failure() -> None:
    """success=false (updatemodnotfound) → ToolFailure, а не исключение."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json={
                "success": False,
                "cmid": 0,
                "action": "",
                "warnings": [
                    {"warningcode": "updatemodnotfound", "item": "", "message": "not found"}
                ],
            },
        )

    schema = UpdateModuleSchema(cmid=999, name="X")
    result = _update_module_impl(
        make_settings(), 999, schema, moodle_transport=httpx.MockTransport(handler)
    )
    assert result["success"] is False
    assert "Обновление модуля не выполнено" in result["error"]


def test_update_success_false_extracts_warning_message_and_errorcode() -> None:
    """success=false + dict warning → errorcode=warningcode, текст из message (#59)."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json={
                "success": False,
                "warnings": [
                    {
                        "warningcode": "populateidnumbertoolong",
                        "item": "page-1",
                        "message": "idnumber слишком длинный",
                    }
                ],
            },
        )

    schema = UpdateModuleSchema(cmid=201, name="X")
    result = _update_module_impl(
        make_settings(), 201, schema, moodle_transport=httpx.MockTransport(handler)
    )
    assert result["success"] is False
    assert result.get("errorcode") == "populateidnumbertoolong"
    assert "idnumber слишком длинный" in str(result["error"])


def test_update_success_false_falls_back_to_joined_warnings() -> None:
    """success=false + не-словарные warnings → fallback: склейка первых пяти (#59)."""

    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json={"success": False, "warnings": ["ошибка один", "ошибка два"]},
        )

    schema = UpdateModuleSchema(cmid=202, name="X")
    result = _update_module_impl(
        make_settings(), 202, schema, moodle_transport=httpx.MockTransport(handler)
    )
    assert result["success"] is False
    assert "ошибка один; ошибка два" in str(result["error"])
    assert "errorcode" not in result


def test_client_update_module_posts_cmid_and_payload() -> None:
    """MoodleClient.update_module шлёт cmid и payload и разбирает ответ WS."""
    captured: dict[str, str] = {}
    with MoodleClient(settings=make_settings(), transport=capture_handler(captured)) as client:
        result = client.update_module(7, {"name": "Имя", "visible": 1})

    assert result["success"] is True
    assert result["cmid"] == 101
    assert captured["wsfunction"] == "local_mcp_update_module"
    assert captured["cmid"] == "7"
    assert captured["name"] == "Имя"
    assert captured["visible"] == "1"


def test_update_module_rejects_non_positive_cmid() -> None:
    """cmid <= 0 → invalidcmid без сетевых вызовов."""
    calls: list[str] = []
    schema = UpdateModuleSchema(cmid=0, name="X")
    result = _update_module_impl(
        make_settings(), 0, schema, moodle_transport=capture_handler({}, calls)
    )
    assert result["success"] is False
    assert result.get("errorcode") == "invalidcmid"
    assert calls == []


def test_update_module_name_and_visible_only_omits_optional_fields() -> None:
    """name+visible без опциональных полей → content/intro/externalurl не уходят в WS (#61)."""
    captured: dict[str, str] = {}
    schema = UpdateModuleSchema(cmid=111, name="Страница", visible=1)
    result = _update_module_impl(
        make_settings(), 111, schema, moodle_transport=capture_handler(captured)
    )
    assert result["success"] is True
    assert captured["name"] == "Страница"
    assert captured["visible"] == "1"
    for absent in ("content", "intro", "externalurl"):
        assert absent not in captured


def test_update_module_explicit_content_intro_externalurl_sent() -> None:
    """Явно переданные content/intro/externalurl уходят в WS как раньше (#61)."""
    captured: dict[str, str] = {}
    schema = UpdateModuleSchema.model_validate(
        {
            "cmid": 112,
            "intro": "Вступление",
            "content": "Основной текст",
            "externalurl": "https://example.org/page",
        }
    )
    result = _update_module_impl(
        make_settings(), 112, schema, moodle_transport=capture_handler(captured)
    )
    assert result["success"] is True
    assert "<p>Вступление</p>" in captured["intro"]
    assert "<p>Основной текст</p>" in captured["content"]
    assert captured["externalurl"] == "https://example.org/page"


def test_update_module_html_content_format_sends_raw_html() -> None:
    """#69: content_format='html' — content уходит HTML без Markdown-конверсии."""
    captured: dict[str, str] = {}
    schema = UpdateModuleSchema.model_validate(
        {
            "cmid": 120,
            "content": "<h2>Раздел</h2><p>**не** рендерить</p>",
            "content_format": "html",
        }
    )
    result = _update_module_impl(
        make_settings(), 120, schema, moodle_transport=capture_handler(captured)
    )
    assert result["success"] is True
    assert "<h2>Раздел</h2>" in captured["content"]
    assert "<strong>" not in captured["content"]
    assert "**не**" in captured["content"]


def test_update_module_default_markdown_regression() -> None:
    """#69 регрессия: дефолтный content_format='markdown' — Markdown по-прежнему в HTML."""
    captured: dict[str, str] = {}
    schema = UpdateModuleSchema(cmid=121, content="## Раздел\n\n**жирный** текст")
    result = _update_module_impl(
        make_settings(), 121, schema, moodle_transport=capture_handler(captured)
    )
    assert result["success"] is True
    assert "<h2>Раздел</h2>" in captured["content"]
    assert "<strong>жирный</strong>" in captured["content"]
