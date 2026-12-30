"""Схемы успешных ответов write-функций Moodle REST."""

from typing import Literal

from pydantic import BaseModel, ConfigDict

from moodle_mcp.ws_read import WsSchemaError, parse_ws_model


class _WsModel(BaseModel):
    model_config = ConfigDict(extra="allow", strict=True)


class ImportResultModel(_WsModel):
    success: Literal[True]
    imported: int | None = None
    skipped: int | None = None
    categoryid: int | None = None
    questionids: list[int] | None = None
    warnings: list[object] | None = None


class CreateQuizResultModel(_WsModel):
    success: Literal[True]
    quizid: int
    cmid: int
    url: str
    addedcount: int
    warnings: list[object] | None = None


class FindCategoryResultModel(_WsModel):
    success: Literal[True]
    categoryid: int
    created: bool
    warnings: list[object] | None = None


class EnsureCourseResultModel(_WsModel):
    success: Literal[True]
    courseid: int
    created: bool
    visible: int
    warnings: list[object] | None = None


class ModuleActionModel(_WsModel):
    modname: str
    name: str
    action: str
    cmid: int


class PopulateCourseResultModel(_WsModel):
    success: Literal[True]
    courseid: int
    sectionsprocessed: int
    modulescreated: int
    modulesupdated: int | None = None
    modulesdeleted: int
    modules: list[ModuleActionModel] | None = None
    warnings: list[object] | None = None


class UploadDraftFileResultModel(_WsModel):
    success: Literal[True]
    draftitemid: int
    filename: str
    filesize: int
    warnings: list[dict[str, object]] | None = None


class DeleteEmptySectionsSectionModel(_WsModel):
    section: int
    name: str


class DeleteEmptySectionsResultModel(_WsModel):
    success: Literal[True]
    courseid: int
    deletedcount: int
    sections: list[DeleteEmptySectionsSectionModel]
    warnings: list[object] | None = None


class UpdateModuleResultModel(_WsModel):
    success: Literal[True]
    cmid: int
    action: str
    warnings: list[object] | None = None


WRITE_MODELS: dict[str, type[BaseModel]] = {
    "local_mcp_import_xml": ImportResultModel,
    "local_mcp_create_quiz": CreateQuizResultModel,
    "local_mcp_find_or_create_category": FindCategoryResultModel,
    "local_mcp_ensure_course": EnsureCourseResultModel,
    "local_mcp_populate_course": PopulateCourseResultModel,
    "local_mcp_upload_draft_file": UploadDraftFileResultModel,
    "local_mcp_delete_empty_sections": DeleteEmptySectionsResultModel,
    "local_mcp_update_module": UpdateModuleResultModel,
}


def validate_write(wsfunction: str, data: dict[str, object]) -> dict[str, object]:
    """Проверить тело успешного write-ответа по ``wsfunction``."""
    model_cls = WRITE_MODELS.get(wsfunction)
    if model_cls is None:
        raise WsSchemaError("Неизвестная write-функция WS")
    return parse_ws_model(model_cls, data)
