"""Схемы успешных ответов read-функций Moodle REST."""

from typing import Literal

from pydantic import BaseModel, ConfigDict, ValidationError


class WsSchemaError(Exception):
    """Контролируемая ошибка схемы ответа; текст не содержит payload."""


class _WsModel(BaseModel):
    model_config = ConfigDict(extra="allow", strict=True)


class ModuleMetaModel(_WsModel):
    cmid: int
    modname: str
    name: str
    visible: int
    url: str
    uservisible: bool
    supported: bool
    char_count_estimate: int
    idnumber: str
    is_system: bool


class SectionModel(_WsModel):
    sectionid: int
    section: int
    name: str
    summary: str
    visible: int
    available: bool
    modules: list[ModuleMetaModel]


class CourseStructureResultModel(_WsModel):
    success: Literal[True]
    courseid: int
    fullname: str
    shortname: str
    idnumber: str
    sections: list[SectionModel]
    warnings: list[object] | None = None


class ModuleContentModel(_WsModel):
    cmid: int
    modname: str
    name: str
    content: str
    format: str
    truncated: bool
    warnings: list[object] | None = None


class ModuleContentResultModel(_WsModel):
    success: Literal[True]
    courseid: int
    modules: list[ModuleContentModel]
    warnings: list[object] | None = None


class CourseSearchEntryModel(_WsModel):
    id: int
    shortname: str
    fullname: str
    categoryid: int
    categoryname: str
    visible: bool


class FindCoursesResultModel(_WsModel):
    success: Literal[True]
    courses: list[CourseSearchEntryModel]
    total: int
    has_more: bool
    warnings: list[object] | None = None


READ_MODELS: dict[str, type[BaseModel]] = {
    "local_mcp_get_course_structure": CourseStructureResultModel,
    "local_mcp_get_module_content": ModuleContentResultModel,
    "local_mcp_find_courses": FindCoursesResultModel,
}


def parse_ws_model(model_cls: type[BaseModel], data: dict[str, object]) -> dict[str, object]:
    """Проверить dict схемой; extras сохраняются, ValidationError не протекает наружу."""
    try:
        parsed = model_cls.model_validate(data)
    except ValidationError:
        raise WsSchemaError("Ответ WS не соответствует схеме") from None
    return parsed.model_dump(exclude_unset=True)


def validate_read(wsfunction: str, data: dict[str, object]) -> dict[str, object]:
    """Проверить тело успешного read-ответа по ``wsfunction``."""
    model_cls = READ_MODELS.get(wsfunction)
    if model_cls is None:
        raise WsSchemaError("Неизвестная read-функция WS")
    return parse_ws_model(model_cls, data)
