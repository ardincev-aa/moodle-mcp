"""Инструменты MCP-сервера для управления курсами Moodle.

Вынесено из ``server.py`` (наполнение курса, загрузка ресурсов, удаление пустых
секций), чтобы разгрузить основной модуль. Реализация (``*_impl``) и приватные
хелперы живут здесь; тонкие MCP-обёртки остаются в ``server.py`` ради сохранения
monkeypatch-тестов (они патчат ``moodle_mcp.server._*_impl``).

@package mcp-server
"""

from __future__ import annotations

import base64
import binascii
from pathlib import Path
from typing import Literal, NotRequired, TypedDict, cast
from urllib.parse import urlparse

import httpx
from pydantic import BaseModel, Field, field_validator

from moodle_mcp._shared import ToolFailure, _failure, _resolve_course_id
from moodle_mcp.course_schema import (
    BookChapterSchema,
    ContentFormat,
    CourseModule,
    CourseSchema,
    QuizModule,
    ResourceModule,
    markdown_to_html,
    render_content,
    section_to_payload,
)
from moodle_mcp.moodle_client import (
    MAX_DRAFT_FILE_SIZE,
    TIMEOUT_UPLOAD,
    DeleteEmptySectionsResult,
    ImportResult,
    ModuleAction,
    MoodleApiError,
    PopulateCourseResult,
    Settings,
    UpdateModuleResult,
    UploadDraftFileResult,
    build_client,
)
from moodle_mcp.quiz_xml import QuizXmlError

# Алиас: внутренняя проверка XML вызывает исходный валидатор под явным именем.
from moodle_mcp.quiz_xml import validate_quiz_xml as _validate_quiz_xml


class BuildCourseResult(TypedDict):
    """Успешный результат инструмента build_or_update_course (шаг 7)."""

    success: Literal[True]
    courseid: int
    categoryid: int
    created: bool
    sectionsprocessed: int
    modulescreated: int
    modulesupdated: int
    modulesdeleted: int
    # Заполняется только при schema.remove_empty_sections=True (сколько секций удалено).
    sectionsdeleted: NotRequired[int]
    modules: NotRequired[list[ModuleAction]]
    warnings: NotRequired[list[object]]


# Имя inline-категории для XML вопросов quiz-модуля; суффикс — порядковый номер.
_QUIZ_CATEGORY_PREFIX = "Quiz "


def _read_resource_file(file_path: str, resource_root: str = "") -> tuple[str, bytes] | ToolFailure:
    """Читает локальный файл ресурса внутри RESOURCE_ROOT (лимит 15 МБ).

    Доступ к файловой системе ограничен каталогом RESOURCE_ROOT: путь
    резолвится (включая симлинки) и обязан остаться внутри корня. Пустой
    RESOURCE_ROOT полностью отключает чтение локальных файлов — тогда файл
    передаётся через ``filename`` + ``file_content_base64``.

    Проверки выполняются до любых сетевых вызовов: несуществующий, запрещённый
    или слишком крупный файл не должен создавать/обновлять курс в Moodle.

    @param file_path путь к локальному файлу на машине, где запущен MCP-сервер;
    @param resource_root корневой каталог RESOURCE_ROOT (пусто — чтение запрещено);
    @return ``(имя файла, содержимое)`` либо ToolFailure с текстом ошибки.
    """
    root_raw = resource_root.strip()
    if not root_raw:
        return _failure(
            "Локальное чтение файлов отключено: задайте RESOURCE_ROOT в окружении/.env "
            "или передайте файл через filename + file_content_base64",
            errorcode="resourcerootrequired",
        )
    root = Path(root_raw).expanduser().resolve()
    if not Path(file_path).is_absolute():
        candidate = (root / file_path).resolve()
    else:
        candidate = Path(file_path).expanduser().resolve(strict=False)
    if not candidate.is_relative_to(root):
        return _failure(
            f"file_path вне разрешённого каталога RESOURCE_ROOT ({root}): {file_path}",
            errorcode="resourcerootdenied",
        )
    path = candidate
    if not path.is_file():
        return _failure(f"Файл ресурса не найден: {file_path}")
    try:
        size = path.stat().st_size
    except OSError as exc:
        return _failure(f"Не удалось получить размер файла {file_path}: {exc}")
    if size > MAX_DRAFT_FILE_SIZE:
        return _failure(
            f"Файл ресурса '{path.name}' больше 15 МБ ({size} байт) — "
            "загрузка отменена до отправки в Moodle"
        )
    try:
        content = path.read_bytes()
    except OSError as exc:
        return _failure(f"Не удалось прочитать файл ресурса {file_path}: {exc}")
    return path.name, content


def _decode_resource_content(
    filename: str,
    content_base64: str,
) -> tuple[str, bytes] | ToolFailure:
    """Валидирует имя файла и декодирует base64-контент в памяти (без temp-файлов).

    Защита от Path Traversal: имя должно быть «голым» именем файла —
    без ``/``, ``\\``, NUL-байта, сегментов ``..`` и абсолютных путей.

    @param filename имя файла с расширением (после strip() — голое имя);
    @param content_base64 содержимое файла в base64 (строгий decode, validate=True);
    @return ``(имя файла, содержимое)`` либо ToolFailure:
        invalidfilename / invalidbase64 / filetoolarge (> 15 МБ).
    """
    trimmed = filename.strip()
    if not trimmed:
        return _failure("filename не может быть пустым", errorcode="invalidfilename")
    if "\x00" in trimmed:
        return _failure("filename не может содержать NUL-байты", errorcode="invalidfilename")
    if "/" in trimmed or "\\" in trimmed:
        return _failure(
            "filename не может содержать разделители пути (/ или \\)",
            errorcode="invalidfilename",
        )
    if ".." in Path(trimmed).parts:
        return _failure("filename не может содержать сегменты '..'", errorcode="invalidfilename")
    if Path(trimmed).is_absolute():
        return _failure("filename не может быть абсолютным путём", errorcode="invalidfilename")
    if Path(trimmed).name != trimmed:
        return _failure("filename должен быть «голым» именем файла", errorcode="invalidfilename")
    content_base64 = "".join(content_base64.split())
    try:
        decoded = base64.b64decode(content_base64, validate=True)
    except (binascii.Error, ValueError) as exc:
        return _failure(
            f"file_content_base64 не является корректным base64: {exc}",
            errorcode="invalidbase64",
        )
    if len(decoded) > MAX_DRAFT_FILE_SIZE:
        return _failure(
            f"Файл '{trimmed}' больше 15 МБ ({len(decoded)} байт) — "
            "загрузка отменена до отправки в Moodle",
            errorcode="filetoolarge",
        )
    return trimmed, decoded


def _prepare_resource_source(
    file_path: str,
    filename: str,
    file_content_base64: str,
    resource_root: str = "",
) -> tuple[str, bytes] | ToolFailure:
    """Определяет ровно один источник ресурса: file_path XOR (filename + base64).

    @param file_path путь к локальному файлу на машине MCP-сервера (опционально);
    @param filename имя файла для удалённой передачи (опционально);
    @param file_content_base64 содержимое файла в base64 (опционально);
    @param resource_root корневой каталог RESOURCE_ROOT для локального file_path;
    @return ``(имя файла, содержимое)`` либо ToolFailure invalidparameters,
        если заданы оба источника или не задан ни один.
    """
    has_path = bool(file_path.strip())
    has_remote = bool(filename.strip()) or bool(file_content_base64.strip())
    if has_path and has_remote:
        return _failure(
            "Укажи только один источник ресурса: file_path или filename + file_content_base64",
            errorcode="invalidparameters",
        )
    if not has_path and not has_remote:
        return _failure(
            "Укажи источник ресурса: file_path или filename + file_content_base64",
            errorcode="invalidparameters",
        )
    if has_path:
        return _read_resource_file(file_path, resource_root)
    return _decode_resource_content(filename, file_content_base64)


def _delete_empty_sections_impl(
    settings: Settings,
    course_id: int | str,
    dry_run: bool = False,
    *,
    moodle_transport: httpx.BaseTransport | None = None,
) -> DeleteEmptySectionsResult | ToolFailure:
    """Удаляет пустые секции курса (реализация инструмента cleanup_empty_sections).

    Пустая секция — без модулей и с пустым summary; секция 0 (General) не удаляется
    никогда (гарантия на стороне WS ``local_mcp_delete_empty_sections``).

    @param settings конфигурация приложения;
    @param course_id id курса Moodle либо его shortname (резолвится через find_courses);
    @param dry_run True — только найти пустые секции, ничего не удаляя;
    @param moodle_transport транспорт для HTTP-вызовов Moodle (только тесты);
    @return DeleteEmptySectionsResult либо {\"success\": False, \"error\", \"errorcode\"?}.
    """
    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc))

    try:
        # Менеджер контекста гарантирует закрытие httpx.Client даже при MoodleApiError.
        with build_client(settings, transport=moodle_transport) as client:
            resolved = _resolve_course_id(client, course_id)
            data = client.delete_empty_sections(resolved, dry_run=dry_run)
    except MoodleApiError as exc:
        result: ToolFailure = {"success": False, "error": str(exc)}
        if exc.errorcode:
            result["errorcode"] = exc.errorcode
        return result

    # client.delete_empty_sections бросает исключение при success=false.
    data["success"] = True
    return data


def _upload_course_resource_impl(
    settings: Settings,
    course_id: int | str,
    section: int | str,
    name: str,
    file_path: str = "",
    intro: str = "",
    display: int = 0,
    *,
    filename: str = "",
    file_content_base64: str = "",
    moodle_transport: httpx.BaseTransport | None = None,
) -> PopulateCourseResult | ToolFailure:
    """Загружает локальный файл в draft-зону и создаёт новый resource-модуль курса.

    Тонкая обёртка над двумя WS: ``local_mcp_upload_draft_file`` (файл → draft)
    и ``local_mcp_populate_course`` с ``mode=append`` (draft → ``mod_resource``).
    Валидация аргументов и локального файла выполняется до сетевых вызовов.

    @param settings конфигурация приложения;
    @param course_id id курса Moodle либо его shortname (резолвится через find_courses);
    @param section номер секции курса (-1 — новая секция в конце);
    @param name название модуля-ресурса;
    @param file_path путь к локальному файлу на машине MCP-сервера (≤ 15 МБ;
        опционален, взаимоисключен с filename + file_content_base64);
    @param intro необязательное описание модуля (Markdown → HTML);
    @param display режим отображения ресурса: 0=auto, 1=embed, 2=frame, 3=new,
        4=download, 5=open, 6=popup;
    @param filename имя файла для удалённой передачи (keyword-only);
    @param file_content_base64 содержимое файла в base64 (keyword-only);
    @param moodle_transport транспорт для HTTP-вызовов Moodle (только тесты);
    @return PopulateCourseResult с modules[].cmid либо ToolFailure при ошибке.
    """
    if not name.strip():
        return _failure("name не может быть пустой строкой")
    try:
        section_num = int(section)
    except (TypeError, ValueError):
        return _failure("section должен быть целым числом")
    try:
        display_num = int(display)
    except (TypeError, ValueError):
        return _failure("display должен быть целым числом")
    if not 0 <= display_num <= 6:
        return _failure("display должен быть в диапазоне 0..6")

    # Проверки источника (локальный файл или удалённый base64) — до любого обращения к Moodle.
    prepared = _prepare_resource_source(
        file_path, filename, file_content_base64, settings.resource_root
    )
    if isinstance(prepared, dict):
        return prepared
    resource_name, content = prepared

    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc))

    try:
        # Менеджер контекста гарантирует закрытие httpx.Client даже при MoodleApiError.
        with build_client(settings, transport=moodle_transport, timeout=TIMEOUT_UPLOAD) as client:
            resolved = _resolve_course_id(client, course_id)
            uploaded: UploadDraftFileResult = client.upload_draft_file(resource_name, content)
            data: PopulateCourseResult = client.populate_course(
                resolved,
                [
                    {
                        "sectionnum": section_num,
                        "modules": [
                            {
                                "modname": "resource",
                                "name": name.strip(),
                                "intro": markdown_to_html(intro),
                                "content": "",
                                "visible": 1,
                                "draftitemid": int(uploaded["draftitemid"]),
                                "display": display_num,
                            }
                        ],
                    }
                ],
                mode="append",
            )
    except MoodleApiError as exc:
        result: ToolFailure = {"success": False, "error": str(exc)}
        if exc.errorcode:
            result["errorcode"] = exc.errorcode
        return result

    # client.populate_course бросает исключение при success=false; data["success"] уже True.
    # Мержим предупреждения обоих WS (upload + populate), не теряя populate-warnings.
    data["warnings"] = list(uploaded.get("warnings", [])) + list(data.get("warnings", []))
    return data


class UpdateModuleSchema(BaseModel):
    """Параметры точечного обновления одного существующего модуля курса.

    Тип модуля определяется на стороне Moodle по ``cmid`` (поддерживаются
    page/book/url/resource/label); поля, не относящиеся к типу модуля, PHP-сторона
    игнорирует.
    """

    cmid: int
    name: str | None = Field(default=None, min_length=1)
    intro: str | None = None
    content: str | None = None
    chapters: list[BookChapterSchema] = Field(default_factory=list)
    externalurl: str | None = None
    file_path: str = ""
    filename: str = ""
    file_content_base64: str = ""
    display: int | None = Field(default=None, ge=0, le=6)
    idnumber: str | None = Field(default=None, max_length=100)
    visible: int | None = Field(default=None, ge=0, le=1)
    content_format: ContentFormat = "markdown"

    @field_validator("externalurl")
    @classmethod
    def validate_external_url(cls, value: str | None) -> str | None:
        """Проверяет http/https-схему непустого externalurl (пустая строка → None)."""
        if value is None:
            return None
        stripped = value.strip()
        if not stripped:
            return None
        parsed = urlparse(stripped)
        if parsed.scheme not in ("http", "https") or not parsed.hostname:
            raise ValueError("externalurl must be a valid http(s) URL")
        return stripped


def _update_module_impl(
    settings: Settings,
    cmid: int,
    schema: UpdateModuleSchema,
    *,
    moodle_transport: httpx.BaseTransport | None = None,
) -> UpdateModuleResult | ToolFailure:
    """Точечно обновляет один существующий модуль курса по cmid (инструмент update_module).

    Для resource-модуля файл (локальный ``file_path`` либо удалённый
    ``filename`` + ``file_content_base64``) предварительно загружается в draft-зону
    через WS ``local_mcp_upload_draft_file``; полученный ``draftitemid`` уходит в
    ``local_mcp_update_module``. Остальные типы модулей обновляются без draft-загрузки.
    Валидация источника файла и конфигурации выполняется до сетевых вызовов.

    @param settings конфигурация приложения;
    @param cmid id обновляемого модуля курса (course_modules.id);
    @param schema валидированные параметры обновления (UpdateModuleSchema);
    @param moodle_transport транспорт для HTTP-вызовов Moodle (только тесты);
    @return UpdateModuleResult (cmid, action='updated', warnings) либо ToolFailure.
    """
    if cmid <= 0:
        return _failure("cmid должен быть положительным целым числом", errorcode="invalidcmid")

    has_source = any(
        value.strip() for value in (schema.file_path, schema.filename, schema.file_content_base64)
    )
    resource_name = ""
    content = b""
    if has_source:
        prepared = _prepare_resource_source(
            schema.file_path, schema.filename, schema.file_content_base64, settings.resource_root
        )
        if isinstance(prepared, dict):
            return prepared
        resource_name, content = prepared

    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc))

    # REST кодирует вложенные главы индексным синтаксисом: chapters[k][title] и т.д.
    # В payload попадают только явно заданные поля (#57/#61/#62): незаданное/None → PHP берёт из БД.
    payload: dict[str, object] = {"draftitemid": 0}
    if "name" in schema.model_fields_set and schema.name is not None:
        payload["name"] = schema.name
    if "intro" in schema.model_fields_set and schema.intro is not None:
        payload["intro"] = markdown_to_html(schema.intro)
    if "content" in schema.model_fields_set and schema.content is not None:
        payload["content"] = render_content(schema.content, schema.content_format)
    if "externalurl" in schema.model_fields_set and schema.externalurl is not None:
        payload["externalurl"] = schema.externalurl
    if "display" in schema.model_fields_set and schema.display is not None:
        payload["display"] = int(schema.display)
    if "visible" in schema.model_fields_set and schema.visible is not None:
        payload["visible"] = int(schema.visible)
    payload["idnumber"] = schema.idnumber or ""
    if "chapters" in schema.model_fields_set:
        for idx, chapter in enumerate(schema.chapters):
            base = f"chapters[{idx}]"
            payload[f"{base}[title]"] = chapter.title
            payload[f"{base}[content]"] = render_content(chapter.content, chapter.content_format)
            payload[f"{base}[subchapter]"] = int(chapter.subchapter)

    upload_warnings: list[object] = []
    try:
        # Менеджер контекста гарантирует закрытие httpx.Client даже при MoodleApiError.
        with build_client(settings, transport=moodle_transport, timeout=TIMEOUT_UPLOAD) as client:
            if resource_name:
                uploaded: UploadDraftFileResult = client.upload_draft_file(resource_name, content)
                payload["draftitemid"] = int(uploaded["draftitemid"])
                upload_warnings = list(uploaded.get("warnings") or [])
            data = client.update_module(cmid, payload)
    except MoodleApiError as exc:
        result: ToolFailure = {"success": False, "error": str(exc)}
        if exc.errorcode:
            result["errorcode"] = exc.errorcode
        return result

    if upload_warnings:
        data["warnings"] = upload_warnings + list(data.get("warnings") or [])
    return data


def _build_or_update_course_impl(
    settings: Settings,
    shortname: str,
    fullname: str,
    category_name: str,
    schema: CourseSchema,
    mode: Literal["replace", "append"] = "replace",
    allow_shrink: bool = False,
    visible_on_create: Literal[0, 1] = 0,
    *,
    moodle_transport: httpx.BaseTransport | None = None,
) -> BuildCourseResult | ToolFailure:
    """Оркестрация полного цикла наполнения курса (инструмент build_or_update_course).

    Порядок шагов: пред-полётная валидация XML и пустых quiz → find_or_create_category →
    ensure_course → (для каждого quiz-модуля со xmlcontent) import_quiz_xml →
    populate_course с подстановкой импортированных questionids. XML проверяется
    локально до сетевых вызовов (AGENTS.md: qformat-совместимость обязательна).
    Ошибки MoodleApiError преобразуются в ToolFailure.

    Args:
        settings: конфигурация Moodle из окружения / .env;
        shortname, fullname, category_name: реквизиты курса и категории;
        schema: валидированная схема курса;
        mode: ``replace`` — пересоздать модули секций, ``append`` — только добавить;
        allow_shrink: ``True`` — разрешить replace quiz-модуля с меньшим числом вопросов;
        visible_on_create: видимость курса при создании (0 — скрыт, 1 — виден);
        moodle_transport: транспорт httpx для мок-тестов.

    Returns:
        BuildCourseResult со сводкой либо ToolFailure с текстом ошибки.
    """
    if not shortname.strip():
        return _failure("shortname не может быть пустой строкой")
    if not fullname.strip():
        return _failure("fullname не может быть пустой строкой")
    if not category_name.strip():
        return _failure("category_name не может быть пустой строкой")

    if mode == "replace" and not schema.sections:
        return _failure(
            "режим replace с пустым списком секций запрещён",
            errorcode="emptyreplace",
        )

    warnings: list[object] = []

    # Пред-полётная валидация схемы: XML quiz-модулей проверяется локально до любых
    # сетевых вызовов (AGENTS.md), а quiz без источников вопросов помечается warning'ом.
    for schema_module in _iter_modules(schema):
        if not isinstance(schema_module, QuizModule):
            continue
        if schema_module.xmlcontent.strip():
            try:
                _validate_quiz_xml(schema_module.xmlcontent)
            except QuizXmlError as exc:
                return _failure(
                    f"XML quiz-модуля '{schema_module.name}' не прошёл валидацию: {exc}"
                )
        elif not schema_module.question_ids:
            warnings.append(
                {
                    "warningcode": "quizwithoutquestions",
                    "message": "У quiz-модуля нет ни question_ids, ни xmlcontent",
                    "item": schema_module.name,
                }
            )

    # Пред-полёт ресурсов: читаем все локальные файлы ДО любых сетевых вызовов и
    # upload_draft_file — при первой ошибке возвращаемся, не трогая Moodle.
    prepared_resources: list[tuple[str, bytes]] = []
    for schema_module in _iter_modules(schema):
        if not isinstance(schema_module, ResourceModule):
            continue
        prepared = _read_resource_file(schema_module.file_path, settings.resource_root)
        if isinstance(prepared, dict):
            return prepared
        prepared_resources.append(prepared)

    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc))

    courseid = -1
    categoryid = -1
    created = False
    sectionsprocessed = 0
    modulescreated = 0
    modulesupdated = 0
    modulesdeleted = 0
    sectionsdeleted = 0
    completed_stages: list[str] = []
    result_data: PopulateCourseResult | None = None

    try:
        # Менеджер контекста гарантирует закрытие httpx.Client даже при MoodleApiError.
        with build_client(settings, transport=moodle_transport, timeout=TIMEOUT_UPLOAD) as client:
            category = client.find_or_create_category(category_name)
            categoryid = int(category["categoryid"])
            completed_stages.append("category")
            warnings.extend(category.get("warnings") or [])

            course = client.ensure_course(
                shortname.strip(),
                fullname.strip(),
                categoryid,
                markdown_to_html(schema.summary),
                visible=visible_on_create,
            )
            courseid = int(course["courseid"])
            created = bool(course["created"])
            completed_stages.append("course")

            # Quiz-модули с inline-Moodle XML: импортируем вопросы ДО populate_course,
            # чтобы подставить полученные questionids в payload секций.
            sections_payload: list[dict[str, object]] = [
                section_to_payload(s) for s in schema.sections
            ]
            # Секции и модули обходим попарно по индексам: section_to_payload сохраняет
            # порядок модулей, поэтому payload-модуль сопоставим позиционно и подстановка
            # questionids не зависит от числа/типа quiz-модулей в схеме.
            quiz_index = 0
            for section_index, schema_section in enumerate(schema.sections):
                payload_modules = cast(
                    list[dict[str, object]],
                    sections_payload[section_index].get("modules") or [],
                )
                for module_index, schema_module in enumerate(schema_section.modules):
                    if not isinstance(schema_module, QuizModule):
                        continue
                    payload_module = payload_modules[module_index]
                    if schema_module.question_ids:
                        continue  # вопросы из банка уже в payload (section_to_payload)
                    if not schema_module.xmlcontent.strip():
                        continue  # пустой quiz отмечен warning'ом до сетевых вызовов
                    quiz_index += 1
                    safe_fullname = fullname.strip().replace("/", "-")[:80]
                    categoryname = f"{safe_fullname}/{_QUIZ_CATEGORY_PREFIX}{quiz_index}"
                    import_result: ImportResult = client.import_quiz_xml(
                        courseid, schema_module.xmlcontent, categoryname=categoryname
                    )
                    question_ids = [int(q) for q in (import_result.get("questionids") or [])]
                    warnings.extend(import_result.get("warnings") or [])
                    # section_to_payload отдаёт quiz-модуль с пустым списком questionids —
                    # подставляем импортированные id в соответствующий payload-модуль.
                    if question_ids:
                        payload_module["questionids"] = question_ids
            if any(
                isinstance(m, QuizModule) and m.xmlcontent.strip()
                for m in _iter_modules(schema)
            ):
                completed_stages.append("quiz_imports")

            # Resource-модули: файл грузим в draft-зону пользователя до populate_course,
            # полученный draftitemid подставляется позиционно (порядок payload = порядок схемы).
            # Файлы уже прочитаны в пред-полёте до сетевых вызовов (prepared_resources).
            resource_index = 0
            for section_index, schema_section in enumerate(schema.sections):
                payload_modules = cast(
                    list[dict[str, object]],
                    sections_payload[section_index].get("modules") or [],
                )
                for module_index, schema_module in enumerate(schema_section.modules):
                    if not isinstance(schema_module, ResourceModule):
                        continue
                    filename, content = prepared_resources[resource_index]
                    resource_index += 1
                    uploaded: UploadDraftFileResult = client.upload_draft_file(filename, content)
                    warnings.extend(uploaded.get("warnings") or [])
                    payload_modules[module_index]["draftitemid"] = int(uploaded["draftitemid"])
            if prepared_resources:
                completed_stages.append("draft_uploads")
            warnings.extend(course.get("warnings") or [])

            result_data = client.populate_course(
                courseid, sections_payload, mode=mode, allow_shrink=allow_shrink
            )
            completed_stages.append("populate")
            # Пробрасываем warnings WS populate_course: без этого предупреждения Moodle
            # (например, о неудачном обновлении quiz в режиме replace) терялись бы в ответе.
            warnings.extend(result_data.get("warnings") or [])
            # Флаг схемы: только после успешного populate (ошибка выше — без очистки секций).
            if schema.remove_empty_sections:
                cleanup_result = client.delete_empty_sections(courseid, dry_run=False)
                sectionsdeleted = int(cleanup_result["deletedcount"])
                warnings.extend(cleanup_result.get("warnings") or [])
                completed_stages.append("delete_empty_sections")
        # populate_course бросает исключение при success=false — здесь success=True.
        assert result_data is not None
        sectionsprocessed = int(result_data["sectionsprocessed"])
        modulescreated = int(result_data["modulescreated"])
        modulesupdated = int(result_data.get("modulesupdated") or 0)
        modulesdeleted = int(result_data["modulesdeleted"])
    except MoodleApiError as exc:
        stagetext = ", ".join(completed_stages) if completed_stages else "none"
        failure: ToolFailure = {
            "success": False,
            "error": f"{exc} (completed stages: {stagetext})",
            "completed_stages": list(completed_stages),
        }
        if exc.errorcode:
            failure["errorcode"] = exc.errorcode
        if categoryid > 0:
            failure["categoryid"] = categoryid
        if courseid > 0:
            failure["courseid"] = courseid
        return failure

    summary: BuildCourseResult = {
        "success": True,
        "courseid": courseid,
        "categoryid": categoryid,
        "created": created,
        "sectionsprocessed": sectionsprocessed,
        "modulescreated": modulescreated,
        "modulesupdated": modulesupdated,
        "modulesdeleted": modulesdeleted,
    }
    # Счётчик появляется в ответе только при включённом флаге схемы.
    if schema.remove_empty_sections:
        summary["sectionsdeleted"] = sectionsdeleted
    # Отчёт по каждому модулю (action: created|updated + итоговый cmid) — если WS его вернул.
    result_modules = result_data.get("modules") or []
    if isinstance(result_modules, list):
        summary["modules"] = cast(list[ModuleAction], result_modules)
    if warnings:
        summary["warnings"] = warnings
    return summary


def _iter_modules(schema: CourseSchema) -> list[CourseModule]:
    """Все модули курса в порядке объявления (обходит секции плоским списком)."""
    modules: list[CourseModule] = []
    for section in schema.sections:
        modules.extend(section.modules)
    return modules
