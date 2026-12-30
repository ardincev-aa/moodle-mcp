"""Тесты транспорта, конфигурации и авторизации MCP-сервера — без сети.

Реальные Moodle и внешняя LLM не нужны: транспорт подменяется в чистых impl-функциях.

@package mcp-server"""

from __future__ import annotations

from pathlib import Path
from urllib.parse import parse_qsl

import httpx
import pytest

from helpers import (
    _middleware_call,
    make_settings,
)
from moodle_mcp.moodle_client import (
    MoodleApiError,
    MoodleClient,
    MoodleConfigError,
    MoodleHTTPError,
    Settings,
    normalize_ws_bool,
)
from moodle_mcp.server import (
    _bearer_token_ok,
    _delete_empty_sections_impl,
    parse_transport_args,
    resolve_auth_token,
)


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


@pytest.mark.parametrize("raw_html", [True, False])
def test_client_get_module_content_raw_html_param(raw_html: bool) -> None:
    """#69: raw_html уходит в Moodle как '1'/'0' (PARAM_BOOL), а не 'true'/'false'."""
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

    with MoodleClient(
        settings=make_settings(),
        transport=httpx.MockTransport(handler),
    ) as client:
        result = client.get_module_content(2, [10], raw_html=raw_html)

    assert result["success"] is True
    assert captured["wsfunction"] == "local_mcp_get_module_content"
    assert captured["courseid"] == "2"
    assert captured["cmids[0]"] == "10"
    assert captured["raw_html"] == ("1" if raw_html else "0")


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
    monkeypatch.setenv("MCP_TRANSPORT", "stdio")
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

    monkeypatch.setenv("MCP_TRANSPORT", "sse")
    with pytest.raises(ValueError, match="Неизвестный транспорт"):
        parse_transport_args([])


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


def test_write_schema_mismatch_is_outcomeunknown_without_retry() -> None:
    """Неполный успешный write-ответ — outcomeunknown, один POST, токен не течёт."""
    posts = {"count": 0}

    def handler(request: httpx.Request) -> httpx.Response:
        posts["count"] += 1
        return httpx.Response(200, json={"success": True, "token": "test-token"})

    with (
        MoodleClient(
            settings=make_settings(),
            transport=httpx.MockTransport(handler),
        ) as client,
        pytest.raises(MoodleApiError) as error,
    ):
        client.populate_course(2, [])

    assert posts["count"] == 1
    assert error.value.errorcode == "outcomeunknown"
    assert "test-token" not in str(error.value)
