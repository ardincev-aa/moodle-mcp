"""Тесты разбора ответов Moodle REST."""

from collections.abc import Callable

import httpx
import pytest

from helpers import make_settings
from moodle_mcp.moodle_client import MoodleApiError, MoodleClient, _failure_from_warnings
from moodle_mcp.ws_read import READ_MODELS, WsSchemaError, validate_read
from moodle_mcp.ws_response import validate_response
from moodle_mcp.ws_write import WRITE_MODELS, validate_write


def _validate(wsfunction: str, data: object, failure_detail: str) -> dict[str, object]:
    return validate_response(
        wsfunction,
        data,
        failure_detail,
        api_error=MoodleApiError,
        failure_from_warnings=_failure_from_warnings,
    )


def test_response_success() -> None:
    data = {"success": True, "value": 3}
    assert _validate("test", data, "Ошибка") == data


def test_response_exception() -> None:
    with pytest.raises(MoodleApiError) as error:
        _validate(
            "test", {"exception": "x", "message": "отказ", "errorcode": "denied"}, "Ошибка"
        )
    assert str(error.value) == "Moodle API: отказ"
    assert error.value.errorcode == "denied"


def test_response_failure_warnings() -> None:
    response = {"success": False, "warnings": [{"message": "отказ", "warningcode": "denied"}]}
    with pytest.raises(MoodleApiError) as error:
        _validate("test", response, "Ошибка")
    assert str(error.value) == "Ошибка: отказ"
    assert error.value.errorcode == "denied"


def test_response_exception_before_success() -> None:
    with pytest.raises(MoodleApiError) as error:
        _validate(
            "test",
            {
                "success": True,
                "exception": "moodle_exception",
                "message": "отказ",
                "errorcode": "denied",
            },
            "Ошибка",
        )
    assert error.value.errorcode == "denied"


@pytest.mark.parametrize("success", ["true", "false", "1", 1, 0])
def test_response_rejects_non_boolean_success(success: object) -> None:
    with pytest.raises(MoodleApiError, match="JSON boolean") as error:
        _validate("test", {"success": success}, "Ошибка")
    assert "ValidationError" not in str(error.value)
    assert repr(success) not in str(error.value)


def test_response_rejects_non_list_warnings() -> None:
    with pytest.raises(MoodleApiError, match="списком объектов"):
        _validate("test", {"success": False, "warnings": {"message": "x"}}, "Ошибка")


def test_response_empty_warnings_has_no_index_error() -> None:
    with pytest.raises(MoodleApiError) as error:
        _validate("test", {"success": False, "warnings": []}, "Ошибка")
    assert "сервер не вернул success=true" in str(error.value)


def test_response_warning_object_uses_get_not_keyerror() -> None:
    with pytest.raises(MoodleApiError) as error:
        _validate("test", {"success": False, "warnings": [{}]}, "Ошибка")
    assert str(error.value) == "Ошибка: "


def _structure_ok() -> dict[str, object]:
    return {
        "success": True,
        "courseid": 2,
        "fullname": "Курс",
        "shortname": "K",
        "idnumber": "",
        "extra": "keep",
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
    }


def test_validate_read_structure_keeps_nested_modules_and_extras() -> None:
    data = _structure_ok()
    result = validate_read("local_mcp_get_course_structure", data)
    assert result["sections"][0]["modules"][0]["cmid"] == 10
    assert result["extra"] == "keep"


def test_validate_read_structure_rejects_bool_visible() -> None:
    data = _structure_ok()
    data["sections"][0]["visible"] = True  # type: ignore[index]
    with pytest.raises(WsSchemaError, match="схеме") as error:
        validate_read("local_mcp_get_course_structure", data)
    assert "True" not in str(error.value)
    assert "ValidationError" not in str(error.value)


def test_validate_read_structure_rejects_missing_sections() -> None:
    data = _structure_ok()
    del data["sections"]
    with pytest.raises(WsSchemaError):
        validate_read("local_mcp_get_course_structure", data)


def test_validate_read_module_content() -> None:
    data: dict[str, object] = {
        "success": True,
        "courseid": 2,
        "modules": [
            {
                "cmid": 10,
                "modname": "page",
                "name": "P",
                "content": "text",
                "format": "text",
                "truncated": False,
            }
        ],
    }
    result = validate_read("local_mcp_get_module_content", data)
    assert result["modules"][0]["content"] == "text"


def test_validate_read_find_courses_total() -> None:
    data: dict[str, object] = {
        "success": True,
        "courses": [
            {
                "id": 5,
                "shortname": "c",
                "fullname": "C",
                "categoryid": 1,
                "categoryname": "cat",
                "visible": True,
            }
        ],
        "total": 1,
        "has_more": False,
    }
    result = validate_read("local_mcp_find_courses", data)
    assert result["total"] == 1
    assert result["courses"][0]["id"] == 5


def test_validate_read_find_courses_rejects_bool_id() -> None:
    data: dict[str, object] = {
        "success": True,
        "courses": [
            {
                "id": True,
                "shortname": "c",
                "fullname": "C",
                "categoryid": 1,
                "categoryname": "cat",
                "visible": True,
            }
        ],
        "total": 1,
        "has_more": False,
    }
    with pytest.raises(WsSchemaError):
        validate_read("local_mcp_find_courses", data)


def test_validate_write_import_optional_questionids() -> None:
    data: dict[str, object] = {"success": True, "imported": 1}
    result = validate_write("local_mcp_import_xml", data)
    assert result == {"success": True, "imported": 1}
    assert "questionids" not in result


def test_validate_write_import_questionids_rejects_bool() -> None:
    data: dict[str, object] = {"success": True, "questionids": [True]}
    with pytest.raises(WsSchemaError):
        validate_write("local_mcp_import_xml", data)


def test_validate_write_import_rejects_bool_categoryid() -> None:
    with pytest.raises(WsSchemaError):
        validate_write("local_mcp_import_xml", {"success": True, "categoryid": True})


def test_validate_write_create_quiz_zero_addedcount() -> None:
    data: dict[str, object] = {
        "success": True,
        "quizid": 3,
        "cmid": 9,
        "url": "http://moodle.test/mod/quiz/view.php?id=9",
        "addedcount": 0,
    }
    result = validate_write("local_mcp_create_quiz", data)
    assert result["addedcount"] == 0


def test_validate_write_create_quiz_rejects_bool_id() -> None:
    data: dict[str, object] = {
        "success": True,
        "quizid": True,
        "cmid": 9,
        "url": "http://moodle.test/mod/quiz/view.php?id=9",
        "addedcount": 1,
    }
    with pytest.raises(WsSchemaError):
        validate_write("local_mcp_create_quiz", data)


def test_validate_write_category_created_false() -> None:
    data: dict[str, object] = {"success": True, "categoryid": 7, "created": False}
    result = validate_write("local_mcp_find_or_create_category", data)
    assert result["created"] is False


def test_validate_write_ensure_course_visible_int() -> None:
    data: dict[str, object] = {
        "success": True,
        "courseid": 15,
        "created": True,
        "visible": 0,
    }
    result = validate_write("local_mcp_ensure_course", data)
    assert result["visible"] == 0
    assert result["visible"] is not True


def test_validate_write_ensure_course_rejects_bool_visible() -> None:
    data: dict[str, object] = {
        "success": True,
        "courseid": 15,
        "created": True,
        "visible": True,
    }
    with pytest.raises(WsSchemaError):
        validate_write("local_mcp_ensure_course", data)


def test_validate_write_populate_without_modulesupdated() -> None:
    data: dict[str, object] = {
        "success": True,
        "courseid": 15,
        "sectionsprocessed": 1,
        "modulescreated": 2,
        "modulesdeleted": 0,
        "modules": [{"modname": "book", "name": "Книга", "action": "updated", "cmid": 71}],
    }
    result = validate_write("local_mcp_populate_course", data)
    assert "modulesupdated" not in result
    assert result["modules"][0]["cmid"] == 71


def test_validate_write_populate_rejects_bool_counter() -> None:
    data: dict[str, object] = {
        "success": True,
        "courseid": 15,
        "sectionsprocessed": True,
        "modulescreated": 0,
        "modulesdeleted": 0,
    }
    with pytest.raises(WsSchemaError):
        validate_write("local_mcp_populate_course", data)


def test_validate_write_upload_draft_file() -> None:
    data: dict[str, object] = {
        "success": True,
        "draftitemid": 77,
        "filename": "x.txt",
        "filesize": 5,
        "warnings": [],
    }
    result = validate_write("local_mcp_upload_draft_file", data)
    assert result["draftitemid"] == 77


def test_validate_write_upload_rejects_bool_filesize() -> None:
    data: dict[str, object] = {
        "success": True,
        "draftitemid": 77,
        "filename": "x.txt",
        "filesize": True,
    }
    with pytest.raises(WsSchemaError):
        validate_write("local_mcp_upload_draft_file", data)


def test_validate_write_delete_empty_sections() -> None:
    data: dict[str, object] = {
        "success": True,
        "courseid": 15,
        "deletedcount": 1,
        "sections": [{"section": 3, "name": "Пустая"}],
    }
    result = validate_write("local_mcp_delete_empty_sections", data)
    assert result["sections"][0]["section"] == 3


def test_validate_write_delete_empty_sections_rejects_bool_section() -> None:
    data: dict[str, object] = {
        "success": True,
        "courseid": 15,
        "deletedcount": 0,
        "sections": [{"section": True, "name": "x"}],
    }
    with pytest.raises(WsSchemaError):
        validate_write("local_mcp_delete_empty_sections", data)


def test_validate_write_update_module() -> None:
    data: dict[str, object] = {"success": True, "cmid": 7, "action": "updated"}
    result = validate_write("local_mcp_update_module", data)
    assert result["action"] == "updated"


def test_validate_write_update_module_rejects_bool_cmid() -> None:
    with pytest.raises(WsSchemaError):
        validate_write(
            "local_mcp_update_module",
            {"success": True, "cmid": True, "action": "updated"},
        )


def _ok_body(wsfunction: str) -> dict[str, object]:
    bodies: dict[str, dict[str, object]] = {
        "local_mcp_import_xml": {"success": True, "imported": 1},
        "local_mcp_create_quiz": {
            "success": True,
            "quizid": 3,
            "cmid": 9,
            "url": "http://moodle.test/mod/quiz/view.php?id=9",
            "addedcount": 0,
        },
        "local_mcp_get_course_structure": _structure_ok(),
        "local_mcp_get_module_content": {
            "success": True,
            "courseid": 2,
            "modules": [],
        },
        "local_mcp_find_courses": {
            "success": True,
            "courses": [],
            "total": 0,
            "has_more": False,
        },
        "local_mcp_find_or_create_category": {
            "success": True,
            "categoryid": 7,
            "created": False,
        },
        "local_mcp_ensure_course": {
            "success": True,
            "courseid": 15,
            "created": True,
            "visible": 0,
        },
        "local_mcp_populate_course": {
            "success": True,
            "courseid": 15,
            "sectionsprocessed": 0,
            "modulescreated": 0,
            "modulesdeleted": 0,
        },
        "local_mcp_upload_draft_file": {
            "success": True,
            "draftitemid": 1,
            "filename": "x.txt",
            "filesize": 2,
        },
        "local_mcp_delete_empty_sections": {
            "success": True,
            "courseid": 15,
            "deletedcount": 0,
            "sections": [],
        },
        "local_mcp_update_module": {"success": True, "cmid": 7, "action": "updated"},
    }
    return bodies[wsfunction]


def _call_ws(client: MoodleClient, wsfunction: str) -> object:
    callers: dict[str, Callable[[MoodleClient], object]] = {
        "local_mcp_import_xml": lambda item: item.import_quiz_xml(1, "<quiz/>"),
        "local_mcp_create_quiz": lambda item: item.create_quiz(1, "Q"),
        "local_mcp_get_course_structure": lambda item: item.get_course_structure(2),
        "local_mcp_get_module_content": lambda item: item.get_module_content(2, [10]),
        "local_mcp_find_courses": lambda item: item.find_courses(),
        "local_mcp_find_or_create_category": lambda item: item.find_or_create_category("cat"),
        "local_mcp_ensure_course": lambda item: item.ensure_course("s", "F", 1),
        "local_mcp_populate_course": lambda item: item.populate_course(2, []),
        "local_mcp_upload_draft_file": lambda item: item.upload_draft_file("x.txt", b"hi"),
        "local_mcp_delete_empty_sections": lambda item: item.delete_empty_sections(15),
        "local_mcp_update_module": lambda item: item.update_module(7, {"name": "N"}),
    }
    return callers[wsfunction](client)


_ALL_WS = tuple(sorted({*READ_MODELS, *WRITE_MODELS}))


@pytest.mark.parametrize("wsfunction", _ALL_WS)
def test_client_ok_response_for_each_ws(wsfunction: str) -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(200, json=_ok_body(wsfunction))

    with MoodleClient(settings=make_settings(), transport=httpx.MockTransport(handler)) as client:
        result = _call_ws(client, wsfunction)
    assert result["success"] is True  # type: ignore[index]


def _bad_success_body(wsfunction: str) -> dict[str, object]:
    if wsfunction == "local_mcp_import_xml":
        return {"success": True, "questionids": [True]}
    return {"success": True}


@pytest.mark.parametrize("wsfunction", _ALL_WS)
def test_client_field_error_for_each_ws(wsfunction: str) -> None:
    posts = {"count": 0}

    def handler(request: httpx.Request) -> httpx.Response:
        posts["count"] += 1
        return httpx.Response(200, json=_bad_success_body(wsfunction))

    with (
        MoodleClient(settings=make_settings(), transport=httpx.MockTransport(handler)) as client,
        pytest.raises(MoodleApiError) as error,
    ):
        _call_ws(client, wsfunction)
    assert posts["count"] == 1
    assert "схеме" in str(error.value)
    if wsfunction in WRITE_MODELS:
        assert error.value.errorcode == "outcomeunknown"
    else:
        assert error.value.errorcode is None


@pytest.mark.parametrize("wsfunction", _ALL_WS)
def test_client_warnings_for_each_ws(wsfunction: str) -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json={"success": False, "warnings": [{"message": "отказ", "warningcode": "denied"}]},
        )

    with (
        MoodleClient(settings=make_settings(), transport=httpx.MockTransport(handler)) as client,
        pytest.raises(MoodleApiError) as error,
    ):
        _call_ws(client, wsfunction)
    assert error.value.errorcode == "denied"
    assert "отказ" in str(error.value)


@pytest.mark.parametrize("wsfunction", _ALL_WS)
def test_client_moodle_exception_for_each_ws(wsfunction: str) -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json={"exception": "moodle_exception", "message": "нет", "errorcode": "nopermissions"},
        )

    with (
        MoodleClient(settings=make_settings(), transport=httpx.MockTransport(handler)) as client,
        pytest.raises(MoodleApiError) as error,
    ):
        _call_ws(client, wsfunction)
    assert error.value.errorcode == "nopermissions"
    assert "test-token" not in str(error.value)


@pytest.mark.parametrize("wsfunction", _ALL_WS)
def test_client_non_json_masks_token_for_each_ws(wsfunction: str) -> None:
    posts = {"count": 0}

    def handler(request: httpx.Request) -> httpx.Response:
        posts["count"] += 1
        return httpx.Response(200, text="login wstoken=test-token")

    with (
        MoodleClient(settings=make_settings(), transport=httpx.MockTransport(handler)) as client,
        pytest.raises(MoodleApiError) as error,
    ):
        _call_ws(client, wsfunction)
    text = str(error.value)
    assert posts["count"] == 1
    assert "test-token" not in text
    assert "wstoken=***" in text
    assert "не является JSON" in text
