"""Общие хелперы MCP-сервера: структурированная ошибка и резолв courseid по shortname.

Вынесены из ``server.py``, чтобы им могли пользоваться и ``server``, и
``course_tools`` без циклического импорта.

@package mcp-server
"""

from __future__ import annotations

from typing import Literal, NotRequired, TypedDict, cast

from moodle_mcp.moodle_client import MoodleApiError, MoodleClient

# Сколько курсов запрашивать при резолве courseid по shortname (запас на одноимённые курсы).
COURSE_ID_LOOKUP_LIMIT = 50

# Потолок числа страниц выдачи при резолве shortname (защита от чрезмерного обхода).
COURSE_ID_LOOKUP_MAX_PAGES = 20


class ToolFailure(TypedDict):
    """Структурированный результат инструмента при ошибке (success=false)."""

    success: Literal[False]
    error: str
    errorcode: NotRequired[str]
    completed_stages: NotRequired[list[str]]
    courseid: NotRequired[int]
    categoryid: NotRequired[int]


def _failure(message: str, errorcode: str = "") -> ToolFailure:
    """Строит стандартный результат ошибки инструмента (опционально с errorcode)."""
    result: ToolFailure = {"success": False, "error": message}
    if errorcode:
        result["errorcode"] = errorcode
    return result


def _resolve_course_id(client: MoodleClient, course_id: int | str) -> int:
    """Приводит идентификатор курса к int: числовой id либо shortname через ``find_courses``.

    @param client открытый клиент Moodle (WS ``local_mcp_find_courses`` уже зарегистрирован);
    @param course_id id курса числом/числовой строкой либо shortname курса;
    @return id курса в Moodle;
    @raises MoodleApiError если shortname пуст, не найден или неоднозначен.
    """
    if isinstance(course_id, int) and not isinstance(course_id, bool):
        if course_id <= 0:
            raise MoodleApiError(f"courseid должен быть положительным целым числом: {course_id}")
        return course_id

    raw = str(course_id).strip()
    if not raw:
        raise MoodleApiError("courseid не может быть пустым")
    if raw.isdigit():
        resolved = int(raw)
        if resolved <= 0:
            raise MoodleApiError(f"courseid должен быть положительным целым числом: {raw}")
        return resolved

    # WS фильтрует по подстроке и отдаёт страницы через has_more; собираем все
    # страницы, а точное совпадение проверяем здесь — иначе 'math' совпадёт с
    # 'math-advanced' и резолв станет неоднозначным (или потеряется на 2-й странице).
    courses: list[dict[str, object]] = []
    offset = 0
    pages = 0
    while True:
        page = client.find_courses(query=raw, limit=COURSE_ID_LOOKUP_LIMIT, offset=offset)
        page_courses = cast(list[dict[str, object]], page.get("courses") or [])
        courses.extend(page_courses)
        pages += 1
        if not page.get("has_more") or not page_courses or pages >= COURSE_ID_LOOKUP_MAX_PAGES:
            break
        offset += len(page_courses)
    matches = [
        entry for entry in courses if str(entry.get("shortname", "")).strip().lower() == raw.lower()
    ]
    if not matches:
        raise MoodleApiError(f"Курс с shortname '{raw}' не найден")
    if len(matches) > 1:
        raise MoodleApiError(
            f"Найдено {len(matches)} курсов с shortname '{raw}', уточните идентификатор"
        )
    return int(cast(int | str, matches[0]["id"]))
