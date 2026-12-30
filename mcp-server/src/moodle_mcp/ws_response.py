"""Разбор JSON-ответов Moodle REST."""

from collections.abc import Callable
from typing import Protocol, cast

from moodle_mcp.ws_read import READ_MODELS, WsSchemaError, validate_read
from moodle_mcp.ws_write import WRITE_MODELS, validate_write


class ApiErrorFactory(Protocol):
    """Конструктор ошибки API: ``(message, errorcode=None)``."""

    def __call__(self, message: str, errorcode: str | None = None) -> BaseException: ...


type WarningsHandler = Callable[[list[object], str], BaseException]


def _checked_warnings(result: dict[str, object], api_error: ApiErrorFactory) -> list[object]:
    """Вернуть ``warnings`` как список; при наличии — только list, без KeyError/IndexError."""
    if "warnings" not in result:
        return []
    warnings = result.get("warnings")
    if not isinstance(warnings, list):
        raise api_error("Поле warnings должно быть списком объектов", None)
    for item in warnings:
        if isinstance(item, dict):
            message = item.get("message")
            code = item.get("warningcode")
            if message is not None and not isinstance(message, str):
                raise api_error("warnings.message должен быть строкой", None)
            if code is not None and not isinstance(code, str):
                raise api_error("warnings.warningcode должен быть строкой", None)
            continue
        if isinstance(item, str):
            continue
        raise api_error("Элемент warnings должен быть объектом", None)
    return cast("list[object]", warnings)


def validate_response(
    wsfunction: str,
    data: object,
    failure_detail: str,
    *,
    api_error: ApiErrorFactory,
    failure_from_warnings: WarningsHandler,
) -> dict[str, object]:
    """Проверить базовую оболочку ответа Moodle.

    ``wsfunction`` зарезервирован для диспетчера схем (шаг 29); на этом шаге
    оболочка общая для всех WS.
    """
    _ = wsfunction
    if not isinstance(data, dict):
        raise api_error("Неожиданный формат ответа WS (не object)", None)
    result = cast("dict[str, object]", data)
    if "exception" in result or "errorcode" in result:
        code = result.get("errorcode") or None
        message = result.get("message") or result.get("exception") or "Неизвестная ошибка Moodle."
        raise api_error(
            f"Moodle API: {message}",
            str(code) if code else None,
        )
    success = result.get("success")
    if success is True:
        _checked_warnings(result, api_error)
        return _dispatch_payload(wsfunction, result, api_error)
    if success is False:
        raise failure_from_warnings(_checked_warnings(result, api_error), failure_detail)
    raise api_error("Поле success должно быть JSON boolean true или false", None)


def _dispatch_payload(
    wsfunction: str,
    result: dict[str, object],
    api_error: ApiErrorFactory,
) -> dict[str, object]:
    """Прогнать успешную оболочку через схему read/write; неизвестные имена не трогать."""
    try:
        if wsfunction in READ_MODELS:
            return validate_read(wsfunction, result)
        if wsfunction in WRITE_MODELS:
            return validate_write(wsfunction, result)
    except WsSchemaError:
        errorcode = "outcomeunknown" if wsfunction in WRITE_MODELS else None
        raise api_error("Ответ WS не соответствует схеме", errorcode) from None
    return result
