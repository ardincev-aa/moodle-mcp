"""MCP-сервер для генерации и импорта вопросов в Moodle.

Пакет mcp-server: MCPServer-обвязка поверх готовых модулей ``moodle_client`` (web services),
``quiz_xml`` (валидация) и ``course_schema`` (структура курса). Инструменты сервера:

1. ``validate_quiz_xml(xmlcontent)`` — локальная проверка XML: синтаксис, `<quiz>`,
   связка ``fraction`` ↔ feedback у ``truefalse``, отсутствие CJK в кириллице/латинице;
2. ``generate_quiz_xml(questions)`` — детерминированная сборка Moodle XML из структуры вопросов,
   переданной агентом (без обращения к внешней LLM);
3. ``import_quiz_xml(courseid, xmlcontent, categoryname?)`` —
   импорт в Moodle через WS `local_mcp_import_xml`;
4. ``build_or_update_course(shortname, fullname, category_name, schema, ...)`` —
   полный цикл наполнения курса: категория → курс → inline-импорт XML вопросов →
   populate_course (WS `local_mcp_*`).

Все ошибки конфигурации и сетевые сбои возвращаются структурированным ответом с ``success: false``
и человекочитаемым сообщением — сервер не падает при пустом .env или недоступном сервисе.

@package mcp-server
"""

from __future__ import annotations

import argparse
import base64
import binascii
import os
from collections.abc import Sequence
from pathlib import Path
from typing import Literal, NotRequired, TypedDict, cast

import httpx
from mcp.server.mcpserver import MCPServer  # в SDK mcp 2.x FastMCP переименован в MCPServer
from pydantic import ValidationError

from moodle_mcp.course_schema import (
    CourseModule,
    CourseSchema,
    QuizModule,
    ResourceModule,
    markdown_to_html,
    section_to_payload,
)
from moodle_mcp.moodle_client import (
    MAX_DRAFT_FILE_SIZE,
    TIMEOUT_UPLOAD,
    CourseStructureResult,
    CreateQuizResult,
    DeleteEmptySectionsResult,
    FindCoursesResult,
    ImportResult,
    ModuleAction,
    ModuleContent,
    MoodleApiError,
    MoodleClient,
    PopulateCourseResult,
    Settings,
    UploadDraftFileResult,
    build_client,
)
from moodle_mcp.quiz_builder import QuizBuildError, QuizQuestionSpec, build_quiz_xml
from moodle_mcp.quiz_xml import QuizXmlError

# Алиас: имя validate_quiz_xml ниже занята MCP-инструментом с тем же именем,
# поэтому внутренняя проверка вызывает исходный валидатор через явный псевдоним.
from moodle_mcp.quiz_xml import validate_quiz_xml as _validate_quiz_xml

# Имя сервера, которое видят MCP-клиенты.
SERVER_NAME = "moodle-mcp"

# Лимит символов materials в ответе get_course_materials (бюджет контекста LLM ~65536 токенов).
DEFAULT_MAX_CHARS = 60000

# Маркер обрезки: сообщает модели, какие cm_ids не попали в ответ и как их дочитать.
TRUNCATION_MARKER = (
    "\n\n[TRUNCATED: показано {shown} из {total} символов."
    " Оставшиеся cm_ids: {cmids} — запросите их отдельным батчем"
    " через get_course_materials(courseid, cmids=[...]).]"
)

# Сколько курсов запрашивать при резолве courseid по shortname (запас на одноимённые курсы).
COURSE_ID_LOOKUP_LIMIT = 50


class ToolFailure(TypedDict):
    """Структурированный результат инструмента при ошибке (success=false)."""

    success: Literal[False]
    error: str
    errorcode: NotRequired[str]


class CourseMaterialsResult(TypedDict):
    """Успешный результат инструмента get_course_materials (текст с учётом обрезки)."""

    success: Literal[True]
    courseid: int
    materials: str
    total_chars: int
    returned_chars: int
    truncated: bool
    omitted_cmids: list[int]
    modules: list[ModuleContent]
    warnings: NotRequired[list[object]]


class QuizXmlResult(TypedDict):
    """Успешный результат сборки XML вопросов."""

    success: Literal[True]
    xmlcontent: str
    question_count: int
    types: dict[str, int]
    warnings: NotRequired[list[str]]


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

# Инструкции больше не нужны: содержание вопросов формирует агент-клиент.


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
        return course_id

    raw = str(course_id).strip()
    if not raw:
        raise MoodleApiError("courseid не может быть пустым")
    if raw.isdigit():
        return int(raw)

    # Один запрос: WS фильтрует по подстроке, точное совпадение проверяем здесь —
    # иначе 'math' совпадёт с 'math-advanced' и резолв станет неоднозначным.
    found = client.find_courses(query=raw, limit=COURSE_ID_LOOKUP_LIMIT)
    matches = [
        entry
        for entry in found.get("courses", [])
        if str(entry.get("shortname", "")).strip().lower() == raw.lower()
    ]
    if not matches:
        raise MoodleApiError(f"Курс с shortname '{raw}' не найден")
    if len(matches) > 1:
        raise MoodleApiError(
            f"Найдено {len(matches)} курсов с shortname '{raw}', уточните идентификатор"
        )
    return int(matches[0]["id"])


def _read_resource_file(file_path: str) -> tuple[str, bytes] | ToolFailure:
    """Читает локальный файл ресурса с проверкой существования и лимита 15 МБ.

    Проверки выполняются до любых сетевых вызовов: несуществующий или слишком
    крупный файл не должен создавать/обновлять курс в Moodle.

    @param file_path путь к локальному файлу на машине, где запущен MCP-сервер;
    @return ``(имя файла, содержимое)`` либо ToolFailure с текстом ошибки.
    """
    path = Path(file_path)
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
        return _failure(
            "filename не может содержать NUL-байты", errorcode="invalidfilename"
        )
    if "/" in trimmed or "\\" in trimmed:
        return _failure(
            "filename не может содержать разделители пути (/ или \\)",
            errorcode="invalidfilename",
        )
    if ".." in Path(trimmed).parts:
        return _failure(
            "filename не может содержать сегменты '..'", errorcode="invalidfilename"
        )
    if Path(trimmed).is_absolute():
        return _failure(
            "filename не может быть абсолютным путём", errorcode="invalidfilename"
        )
    if Path(trimmed).name != trimmed:
        return _failure(
            "filename должен быть «голым» именем файла", errorcode="invalidfilename"
        )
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
) -> tuple[str, bytes] | ToolFailure:
    """Определяет ровно один источник ресурса: file_path XOR (filename + base64).

    @param file_path путь к локальному файлу на машине MCP-сервера (опционально);
    @param filename имя файла для удалённой передачи (опционально);
    @param file_content_base64 содержимое файла в base64 (опционально);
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
        return _read_resource_file(file_path)
    return _decode_resource_content(filename, file_content_base64)


def _generate_quiz_xml_impl(
    questions: Sequence[QuizQuestionSpec | dict[str, object]],
) -> QuizXmlResult | ToolFailure:
    """Собирает Moodle XML из структурированных вопросов (внешняя LLM не вызывается).

    @param questions описания вопросов: тип, текст, варианты/truefalse_answer, feedback;
    @return QuizXmlResult с готовым XML либо ToolFailure с описанием ошибки.
    """
    try:
        xmlcontent = build_quiz_xml(questions)
    except QuizBuildError as exc:
        return _failure(f"Некорректное описание вопросов: {exc}")

    # Контрольная проверка собранного документа: структура + семантика truefalse + язык текстов.
    try:
        info = _validate_quiz_xml(xmlcontent)
    except QuizXmlError as exc:
        return _failure(f"Собранный XML не прошёл валидацию: {exc}")

    result: QuizXmlResult = {
        "success": True,
        "xmlcontent": xmlcontent,
        "question_count": info.question_count,
        "types": dict(info.types),
    }
    if info.warnings:
        result["warnings"] = list(info.warnings)
    return result


def _import_quiz_xml_impl(
    settings: Settings,
    courseid: int,
    xmlcontent: str,
    categoryname: str = "",
    *,
    moodle_transport: httpx.BaseTransport | None = None,
) -> ImportResult | ToolFailure:
    """Импортирует XML вопросов в Moodle (реализация инструмента; тестируется через MockTransport).

    @param settings конфигурация приложения;
    @param courseid id курса;
    @param xmlcontent полный документ Moodle XML с корневым тегом <quiz>;
    @param categoryname необязательное имя категории вопросов;
    @param moodle_transport транспорт для HTTP-вызовов Moodle (только тесты);
    @return данные успешного импорта либо {"success": False, "error", "errorcode"?}.
    """
    try:
        courseid = int(courseid)
    except (TypeError, ValueError):
        return _failure("courseid должен быть целым числом")
    if not xmlcontent.strip():
        return _failure("xmlcontent пуст — нечего импортировать")

    # Предварительная локальная проверка: экономит сетевой вызов и даёт понятную ошибку до Moodle.
    try:
        _validate_quiz_xml(xmlcontent)
    except QuizXmlError as exc:
        return {"success": False, "error": f"XML не прошёл валидацию: {exc}"}

    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc))

    try:
        # Менеджер контекста гарантирует закрытие httpx.Client даже при MoodleApiError.
        with build_client(settings, transport=moodle_transport) as client:
            data = client.import_quiz_xml(courseid, xmlcontent, categoryname=categoryname)
    except MoodleApiError as exc:
        result: ToolFailure = {"success": False, "error": str(exc)}
        if exc.errorcode:
            result["errorcode"] = exc.errorcode
        return result

    # client.import_quiz_xml бросает исключение при success=false, поэтому здесь success=True.
    data["success"] = True
    return data


def _module_block(module: ModuleContent) -> str:
    """Собирает текстовый блок одного модуля (заголовок-ориентир + очищенный контент).

    Блок начинается с '\\n\\n', поэтому склейка блоков через ''.join() уже даёт
    ровно один разделитель между ними — отдельный учёт разделителя не нужен.

    @param module модуль в порядке чтения;
    @return блок текста для вставки в материалы.
    """
    return (
        f"\n\n## [{module['modname']}] {module['name']} (cmid={module['cmid']})\n"
        + module["content"].strip()
    )


def _is_unresolved_module(module: ModuleContent) -> bool:
    """Сообщает, что PHP не нашёл модуль в курсе и вернул заглушку вместо контента.

    @param module модуль из ответа WS local_mcp_get_module_content;
    @return True, если у модуля нет имени типа и есть warning с кодом 'cmnotfound'.
    """
    if module.get("modname"):
        return False
    return any(
        (warning.get("warningcode") == "cmnotfound")
        for warning in (module.get("warnings") or [])
    )


def _build_materials_text(
    modules: list[ModuleContent], max_chars: int
) -> tuple[str, bool, list[int]]:
    """Склеивает блоки материалов в один текст с обрезкой по лимиту символов.

    @param modules модули в порядке чтения;
    @param max_chars суммарный лимит текста materials (без маркера);
    @return кортеж (text, truncated, omitted_cmids): text — собранный текст
        (с маркером [TRUNCATED: ...] при обрезке), truncated — был ли обрезан,
        omitted_cmids — cmid'ы модулей, не попавших в текст.
    """
    # Полный объём всех полученных модулей считается заранее: в маркере обрезки
    # нужно показать реальный total, а не только усечённый остаток.
    total_all_chars = sum(len(_module_block(module)) for module in modules)

    blocks: list[str] = []
    included_len = 0
    for module in modules:
        block = _module_block(module)
        # Первый блок включается всегда: иначе при крошечном max_chars ответ будет пустым.
        if blocks and included_len + len(block) > max_chars:
            break  # Блок не влезает — начинаем и дальше пропускаем всё.
        blocks.append(block)
        included_len += len(block)

    if not blocks or len(blocks) == len(modules):
        omitted: list[int] = []
        truncated = False
        text = "".join(blocks) if blocks else ""
    else:
        # Текущий и все последующие модули пропущены — перечисляем их в маркере.
        kept_cmids = {m["cmid"] for m in modules[: len(blocks)]}
        omitted = [m["cmid"] for m in modules if m["cmid"] not in kept_cmids]
        truncated = True
        text = "".join(blocks) + TRUNCATION_MARKER.format(
            shown=included_len, total=total_all_chars, cmids=", ".join(str(c) for c in omitted)
        )

    return (text, truncated, omitted)


def _list_course_materials_impl(
    settings: Settings, courseid: int | str, *, moodle_transport: httpx.BaseTransport | None = None
) -> CourseStructureResult | ToolFailure:
    """Читает структуру курса (реализация инструмента; тестируется через MockTransport).

    @param settings конфигурация приложения;
    @param courseid id курса Moodle либо его shortname (резолвится через find_courses);
    @param moodle_transport транспорт для HTTP-вызовов Moodle (только тесты);
    @return CourseStructureResult либо ToolFailure с описанием ошибки.
    """
    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc))

    try:
        # Менеджер контекста гарантирует закрытие httpx.Client даже при MoodleApiError.
        with build_client(settings, transport=moodle_transport) as client:
            resolved = _resolve_course_id(client, courseid)
            data = client.get_course_structure(resolved)
    except MoodleApiError as exc:
        result: ToolFailure = {"success": False, "error": str(exc)}
        if exc.errorcode:
            result["errorcode"] = exc.errorcode
        return result

    # client.get_course_structure бросает исключение при success=false, поэтому здесь success=True.
    data["success"] = True
    return data


def _find_courses_impl(
    settings: Settings,
    query: str = "",
    category_id: int = 0,
    limit: int = 20,
    *,
    moodle_transport: httpx.BaseTransport | None = None,
) -> FindCoursesResult | ToolFailure:
    """Ищет курсы Moodle по подстроке shortname/fullname (реализация инструмента).

    @param settings конфигурация приложения;
    @param query подстрока без учёта регистра; пустая строка — все курсы, кроме курса сайта;
    @param category_id id категории для фильтрации; 0 — без фильтра;
    @param limit максимум записей в выдаче (1..100);
    @param moodle_transport транспорт для HTTP-вызовов Moodle (только тесты);
    @return FindCoursesResult либо ToolFailure с описанием ошибки.
    """
    try:
        limit = int(limit)
        category_id = int(category_id)
    except (TypeError, ValueError):
        return _failure("limit и category_id должны быть целыми числами")
    if limit < 1 or limit > 100:
        return _failure("limit должен быть в диапазоне 1..100")
    if category_id < 0:
        return _failure("category_id не может быть отрицательным")

    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc))

    try:
        with build_client(settings, transport=moodle_transport) as client:
            data = client.find_courses(query, category_id, limit)
    except MoodleApiError as exc:
        result: ToolFailure = {"success": False, "error": str(exc)}
        if exc.errorcode:
            result["errorcode"] = exc.errorcode
        return result

    # client.find_courses бросает исключение при success=false, поэтому здесь success=True.
    data["success"] = True
    return data


def _get_course_materials_impl(
    settings: Settings,
    courseid: int | str,
    cmids: list[int],
    max_chars: int = DEFAULT_MAX_CHARS,
    *,
    moodle_transport: httpx.BaseTransport | None = None,
) -> CourseMaterialsResult | ToolFailure:
    """Читает материалы курса и обрезает их по лимиту max_chars (реализация инструмента).

    @param settings конфигурация приложения;
    @param courseid id курса Moodle либо его shortname (резолвится через find_courses);
    @param cmids список id модулей курса для чтения; модули, которых нет в курсе, в текст
        не попадают, а их предупреждения поднимаются в общий список warnings;
    @param max_chars суммарный лимит символов текста materials (> 0);
    @param moodle_transport транспорт для HTTP-вызовов Moodle (только тесты);
    @return CourseMaterialsResult либо {"success": False, "error", "errorcode"?}.
    """
    # Нормализуем cmids до списка целых чисел: LLM/клиент могли прислать строки.
    normalized_cmids: list[int] = []
    for raw in cmids or []:
        try:
            normalized_cmids.append(int(raw))
        except (TypeError, ValueError):
            return _failure("cmids должен содержать только целые числа")

    try:
        max_chars = int(max_chars)
    except (TypeError, ValueError):
        return _failure("max_chars должно быть целым числом")
    if max_chars <= 0:
        return _failure("max_chars должно быть больше нуля")

    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc))

    try:
        with build_client(settings, transport=moodle_transport) as client:
            resolved = _resolve_course_id(client, courseid)
            data = client.get_module_content(resolved, normalized_cmids)
    except MoodleApiError as exc:
        result: ToolFailure = {"success": False, "error": str(exc)}
        if exc.errorcode:
            result["errorcode"] = exc.errorcode
        return result

    # PHP отвечает заглушкой (modname='', warningcode='cmnotfound') на cmid, которого нет в
    # курсе. Такие модули не дают контента: в materials они превратились бы в пустые блоки
    # вида '## []  (cmid=...)' и выглядели бы как сбой чтения, поэтому в текст они не попадают,
    # а их предупреждения поднимаются в общий список warnings. Если не найден ни один cmid,
    # инструмент возвращает success=true с пустыми materials и предупреждениями.
    resolved_modules: list[ModuleContent] = []
    unresolved_modules: list[ModuleContent] = []
    for module in data["modules"]:
        if _is_unresolved_module(module):
            unresolved_modules.append(module)
        else:
            resolved_modules.append(module)

    materials, truncated, omitted_cmids = _build_materials_text(resolved_modules, max_chars)

    # total_chars — длина полного текста всех полученных модулей до обрезки. Считается
    # тем же хелпером, что и в _build_materials_text, поэтому двойного учёта '\n\n' нет.
    total_chars = sum(len(_module_block(module)) for module in resolved_modules)

    warnings = list(data.get("warnings") or [])
    for module in unresolved_modules:
        warnings.extend(module.get("warnings") or [])

    return {
        "success": True,
        "courseid": resolved,
        "materials": materials,
        "total_chars": total_chars,
        "returned_chars": len(materials),
        "truncated": truncated,
        "omitted_cmids": omitted_cmids,
        "modules": resolved_modules,
        "warnings": warnings,  # type: ignore[typeddict-item]
    }


def _create_quiz_impl(
    settings: Settings,
    courseid: int,
    name: str,
    intro: str = "",
    section: int = 1,
    questionids: list[int] | None = None,
    maxgrade: float = 10.0,
    *,
    moodle_transport: httpx.BaseTransport | None = None,
) -> CreateQuizResult | ToolFailure:
    """Создаёт тест (mod_quiz) в Moodle и добавляет в него вопросы (реализация инструмента).

    Тестируется через MockTransport без сети. Валидация аргументов выполняется до
    создания клиента — при ошибке не расходуется ни одного HTTP-вызова.

    @param settings конфигурация приложения;
    @param courseid id курса Moodle;
    @param name название теста;
    @param intro необязательное описание (HTML);
    @param section номер секции курса для размещения теста;
    @param questionids список id вопросов банка вопросов (может быть пустым/None);
    @param maxgrade максимальный балл за тест;
    @param moodle_transport транспорт для HTTP-вызовов Moodle (только тесты);
    @return CreateQuizResult либо {"success": False, "error", "errorcode"?}.
    """
    try:
        courseid = int(courseid)
    except (TypeError, ValueError):
        return _failure("courseid должен быть целым числом")
    if not name.strip():
        return _failure("name не может быть пустой строкой")
    # Нормализуем questionids до списка целых чисел: LLM/клиент могли прислать строки.
    normalized_ids: list[int] = []
    for qid in questionids or []:
        try:
            normalized_ids.append(int(qid))
        except (TypeError, ValueError):
            return _failure("questionids должен содержать только целые числа")

    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc))

    try:
        # Менеджер контекста гарантирует закрытие httpx.Client даже при MoodleApiError.
        with build_client(settings, transport=moodle_transport) as client:
            data = client.create_quiz(
                courseid,
                name,
                intro=intro,
                section=section,
                questionids=normalized_ids or None,
                maxgrade=maxgrade,
            )
    except MoodleApiError as exc:
        result: ToolFailure = {"success": False, "error": str(exc)}
        if exc.errorcode:
            result["errorcode"] = exc.errorcode
        return result

    # client.create_quiz бросает исключение при success=false, поэтому здесь success=True.
    data["success"] = True
    return data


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
    @return DeleteEmptySectionsResult либо {"success": False, "error", "errorcode"?}.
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
    """Загружает локальный файл в draft-зону и создаёт/обновляет resource-модуль курса.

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
    prepared = _prepare_resource_source(file_path, filename, file_content_base64)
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


def _build_or_update_course_impl(
    settings: Settings,
    shortname: str,
    fullname: str,
    category_name: str,
    schema: CourseSchema,
    mode: Literal["replace", "append"] = "replace",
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
            warnings.append({
                "warningcode": "quizwithoutquestions",
                "message": "У quiz-модуля нет ни question_ids, ни xmlcontent",
                "item": schema_module.name,
            })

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

    try:
        # Менеджер контекста гарантирует закрытие httpx.Client даже при MoodleApiError.
        with build_client(settings, transport=moodle_transport, timeout=120.0) as client:
            category = client.find_or_create_category(category_name)
            categoryid = int(category["categoryid"])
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
                    categoryname = f"{fullname.strip()[:80]}/{_QUIZ_CATEGORY_PREFIX}{quiz_index}"
                    import_result: ImportResult = client.import_quiz_xml(
                        courseid, schema_module.xmlcontent, categoryname=categoryname
                    )
                    question_ids = [int(q) for q in (import_result.get("questionids") or [])]
                    warnings.extend(import_result.get("warnings") or [])
                    # section_to_payload отдаёт quiz-модуль с пустым списком questionids —
                    # подставляем импортированные id в соответствующий payload-модуль.
                    if question_ids:
                        payload_module["questionids"] = question_ids

            # Resource-модули: файл грузим в draft-зону пользователя до populate_course,
            # полученный draftitemid подставляется позиционно (порядок payload = порядок схемы).
            # Ошибки файла (нет файла, > 15 МБ) возвращаются до create/update модулей.
            for section_index, schema_section in enumerate(schema.sections):
                payload_modules = cast(
                    list[dict[str, object]],
                    sections_payload[section_index].get("modules") or [],
                )
                for module_index, schema_module in enumerate(schema_section.modules):
                    if not isinstance(schema_module, ResourceModule):
                        continue
                    prepared = _read_resource_file(schema_module.file_path)
                    if isinstance(prepared, dict):
                        return prepared
                    filename, content = prepared
                    uploaded: UploadDraftFileResult = client.upload_draft_file(
                        filename, content
                    )
                    warnings.extend(uploaded.get("warnings") or [])
                    payload_modules[module_index]["draftitemid"] = int(
                        uploaded["draftitemid"]
                    )
            warnings.extend(course.get("warnings") or [])

            result_data: dict[str, object] = client.populate_course(
                courseid, sections_payload, mode=mode
            )
            # Пробрасываем warnings WS populate_course: без этого предупреждения Moodle
            # (например, о неудачном обновлении quiz в режиме replace) терялись бы в ответе.
            warnings.extend(result_data.get("warnings") or [])
            # Флаг схемы: после наполнения убираем пустые секции, оставшиеся в курсе.
            # Секция 0 (General) не удаляется никогда — гарантия на стороне WS.
            if schema.remove_empty_sections:
                cleanup_result = client.delete_empty_sections(courseid, dry_run=False)
                sectionsdeleted = int(cleanup_result["deletedcount"])
                warnings.extend(cleanup_result.get("warnings") or [])
        # populate_course бросает исключение при success=false — здесь success=True.
        sectionsprocessed = int(result_data["sectionsprocessed"])
        modulescreated = int(result_data["modulescreated"])
        modulesupdated = int(result_data.get("modulesupdated") or 0)
        modulesdeleted = int(result_data["modulesdeleted"])
    except MoodleApiError as exc:
        failure: ToolFailure = {"success": False, "error": str(exc)}
        if exc.errorcode:
            failure["errorcode"] = exc.errorcode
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


# === Инструменты MCP =========================================================

mcp = MCPServer(SERVER_NAME)


@mcp.tool()
def validate_quiz_xml(xmlcontent: str) -> dict[str, object]:
    """Проверяет документ Moodle XML вопросов перед импортом.

    Кроме структуры проверяются: связка ``fraction`` и ``feedback`` у ``truefalse``
    (пустой/инвертированный feedback), тексты вариантов ``truefalse`` (должны быть
    ровно ``true``/``false``, иначе Moodle угадывает правильный ответ по порядку,
    а не по fraction — некритичное предупреждение) и смешение CJK-иероглифов
    с кириллицей/латиницей в одном текстовом поле.

    @param xmlcontent полный XML-документ с корневым тегом <quiz>;
    @return {"valid": True, "question_count", "types", "warnings"?} либо
        {"valid": False, "error"}.
    """
    try:
        info = _validate_quiz_xml(xmlcontent)
    except QuizXmlError as exc:
        return {"valid": False, "error": str(exc)}

    result: dict[str, object] = {
        "valid": True,
        "question_count": info.question_count,
        "types": dict(info.types),
    }
    if info.warnings:
        result["warnings"] = list(info.warnings)
    return result


@mcp.tool()
def list_course_materials(courseid: int | str) -> CourseStructureResult | ToolFailure:
    """Возвращает структуру курса Moodle: секции и модули без контента.

    @param courseid id курса Moodle либо его shortname (например ``my-course-2024``);
    @return CourseStructureResult с деревом sections[].modules[] (поддерживаемые
        модули помечены supported=true, объём контента — char_count_estimate) либо
        ToolFailure при ошибке.
    """
    return _list_course_materials_impl(Settings(), courseid)


@mcp.tool()
def get_course_materials(
    courseid: int | str, cmids: list[int], max_chars: int = DEFAULT_MAX_CHARS
) -> CourseMaterialsResult | ToolFailure:
    """Читает очищенные материалы указанных модулей курса (page, book, label, resource, quiz).

    @param courseid id курса Moodle либо его shortname (например ``my-course-2024``);
    @param cmids список id модулей для чтения; cmid, которых нет в курсе, в materials и
        modules не попадают, а их предупреждения возвращаются в warnings (если не найден
        ни один — materials пустой при success=true);
    @param max_chars суммарный лимит символов materials (> 0); при превышении текст
        обрезается с маркером [TRUNCATED: ...], пропущенные cm_ids возвращаются в omitted_cmids;
    @return CourseMaterialsResult (materials, total_chars, returned_chars, truncated,
        omitted_cmids, modules) либо ToolFailure при ошибке.
    """
    return _get_course_materials_impl(
        Settings(), courseid, cmids, max_chars
    )


@mcp.tool()
def find_courses(
    query: str = "", category_id: int = 0, limit: int = 20
) -> FindCoursesResult | ToolFailure:
    """Ищет курсы Moodle по подстроке shortname/fullname.

    @param query подстрока без учёта регистра; пустая строка — все курсы, кроме курса сайта;
    @param category_id id категории Moodle для фильтрации; 0 — без фильтра;
    @param limit максимум записей в выдаче (1..100);
    @return FindCoursesResult со списком courses (id, shortname, fullname, categoryid,
        categoryname, visible) либо ToolFailure при ошибке.
    """
    return _find_courses_impl(Settings(), query, category_id, limit)


@mcp.tool()
def generate_quiz_xml(
    questions: list[QuizQuestionSpec],
) -> QuizXmlResult | ToolFailure:
    """Собирает Moodle XML из структурированных вопросов, присланных агентом.

    Внешняя LLM не вызывается: содержание (темы, варианты, feedback) формирует
    агент-клиент, сервер детерминированно выставляет ``fraction`` и feedback
    (правильный вариант всегда ``fraction="100"`` с подтверждающим feedback),
    затем валидирует результат.

    @param questions список вопросов (1..30); каждый вопрос задаётся полями
        ``type`` ('multichoice'|'truefalse'), ``questiontext``; для multichoice —
        ``answers`` (>= 2 варианта, ровно один ``correct=true``); для truefalse —
        ``truefalse_answer`` (true/false) и необязательные
        ``correct_feedback``/``incorrect_feedback``;
    @return QuizXmlResult (xmlcontent, question_count, types, warnings?) либо
        ToolFailure с описанием ошибки.
    """
    return _generate_quiz_xml_impl(questions)


@mcp.tool()
def import_quiz_xml(
    courseid: int, xmlcontent: str, categoryname: str = ""
) -> ImportResult | ToolFailure:
    """Импортирует вопросы из Moodle XML в банк вопросов указанного курса.

    @param courseid id курса Moodle;
    @param xmlcontent полный документ Moodle XML с корневым тегом <quiz>;
    @param categoryname необязательное имя категории вопросов внутри курса;
    @return данные успешного импорта (включая questionids — id импортированных/найденных
    вопросов) либо ToolFailure при ошибке.
    """
    return _import_quiz_xml_impl(Settings(), courseid, xmlcontent, categoryname)


@mcp.tool()
def create_quiz(
    courseid: int,
    name: str,
    intro: str = "",
    section: int = 1,
    questionids: list[int] | None = None,
    maxgrade: float = 10.0,
) -> CreateQuizResult | ToolFailure:
    """Создаёт тест (quiz/mod_quiz) в курсе Moodle и добавляет в него существующие вопросы.

    @param courseid id курса Moodle;
    @param name название теста;
    @param intro необязательное описание теста (HTML);
    @param section номер секции курса для размещения теста (по умолчанию 1);
    @param questionids список id вопросов банка вопросов курса (может быть пустым);
    @param maxgrade максимальный балл за тест;
    @return CreateQuizResult с quizid/cmid/url/addedcount либо ToolFailure при ошибке.
    """
    return _create_quiz_impl(
        Settings(),
        courseid,
        name,
        intro=intro,
        section=section,
        questionids=questionids,
        maxgrade=maxgrade,
    )


@mcp.tool()
def cleanup_empty_sections(
    course_id: int | str, dry_run: bool = False
) -> DeleteEmptySectionsResult | ToolFailure:
    """Удаляет пустые секции курса Moodle (без модулей и с пустым summary), кроме секции 0.

    @param course_id id курса Moodle либо его shortname (например ``my-course-2024``);
    @param dry_run True — только найти пустые секции-кандидаты, ничего не удаляя;
    @return DeleteEmptySectionsResult (deletedcount и sections[{section, name}])
        либо ToolFailure при ошибке.
    """
    return _delete_empty_sections_impl(Settings(), course_id, dry_run)


@mcp.tool()
def upload_course_resource(
    course_id: int | str,
    section: int | str,
    name: str,
    file_path: str = "",
    intro: str = "",
    display: int = 0,
    filename: str = "",
    file_content_base64: str = "",
) -> PopulateCourseResult | ToolFailure:
    """Загружает файл и создаёт модуль-ресурс (resource) в курсе Moodle.

    Два WS за один вызов: ``local_mcp_upload_draft_file`` (файл → draft-зона
    пользователя) и ``local_mcp_populate_course`` (draft → ``mod_resource``).
    Источник — ровно один: локальный ``file_path`` либо удалённый
    ``filename`` + ``file_content_base64`` (base64 декодируется в памяти).

    @param course_id id курса Moodle либо его shortname (например ``my-course-2024``);
    @param section номер секции курса (-1 — новая секция в конце);
    @param name название модуля-ресурса;
    @param file_path путь к локального файлу на машине MCP-сервера (лимит 15 МБ;
        опционален, взаимоисключен с filename + file_content_base64);
    @param intro необязательное описание модуля (Markdown → HTML);
    @param display режим отображения ресурса: 0=auto, 1=embed, 2=frame, 3=new,
        4=download, 5=open, 6=popup;
    @param filename имя файла для удалённой передачи (с расширением);
    @param file_content_base64 содержимое файла в base64 (лимит 15 МБ после декодирования);
    @return PopulateCourseResult (modules[].cmid созданного ресурса) либо ToolFailure.
    """
    return _upload_course_resource_impl(
        Settings(),
        course_id,
        section,
        name,
        file_path,
        intro=intro,
        display=display,
        filename=filename,
        file_content_base64=file_content_base64,
    )


@mcp.tool()
def build_or_update_course(
    shortname: str,
    fullname: str,
    category_name: str,
    schema: CourseSchema,
    mode: Literal["replace", "append"] = "replace",
    visible_on_create: Literal[0, 1] = 0,
) -> BuildCourseResult | ToolFailure:
    """Создать (или обновить) курс и наполнить его из схемы CourseSchema.

    Полный цикл за один вызов: find_or_create_category → ensure_course → импорт
    inline-Moodle XML вопросов quiz-модулей в банк вопросов курса → populate_course.

    @param shortname уникальный короткий идентификатор курса;
    @param fullname полное название курса;
    @param category_name имя категории (родительской категории в Moodle 4.x нет);
    @param schema схема CourseSchema: shortname, fullname, summary, sections[] с
        modules (label/page/book/resource/quiz); quiz принимает question_ids из банка или
        inline xmlcontent (Moodle XML с корневым тегом <quiz>); resource принимает
        локальный file_path (≤ 15 МБ) — файл загружается в draft-зону перед
        populate_course, и display (0=auto, 1=embed, 2=frame, 3=new, 4=download,
        5=open, 6=popup).
        Пример структуры schema:
        {
          "sections": [
            {
              "sectionnum": -1,  # -1: создать секцию в конце; 0: обновить нулевую секцию
              "name": "Общее",
              "modules": [
                {"type": "label", "content": "Markdown текст"},
                {"type": "page", "name": "Страница", "intro": "Intro", "content": "Markdown"},
                {"type": "book", "name": "Книга", "chapters": [
                    {"title": "Глава", "content": "...", "subchapter": 0}
                ]},
                {"type": "resource", "name": "Файл", "file_path": "/tmp/file.pdf"},
                {"type": "quiz", "name": "Тест", "xmlcontent": "<quiz>...</quiz>"}
              ]
            }
          ]
        }
        Подсказки: subchapter=1 — вложенная подглава, 0 — глава верхнего уровня;
        флаг ``remove_empty_sections=true`` удаляет пустые секции курса после наполнения
        (их число возвращается в ``sectionsdeleted``);
    @param mode replace — обновлять существующие модули целевых секций на месте,
        сохраняя их ``cmid`` и ``instance`` (матчинг по ``(modname, name)`` внутри секции);
        удаляются только модули, отсутствующие в схеме. Ответ содержит счётчик
        ``modulesupdated`` и отчёт ``modules[]`` с полем ``action`` (``created`` | ``updated``).
        append — только добавлять;

    @param visible_on_create видимость курса при создании (0 — скрыт, 1 — виден);
    @return сводка BuildCourseResult либо ToolFailure {"success": False, "error"}.
    """
    # Совместимость со словарём: MCP-клиент получает CourseSchema по JSON Schema,
    # но прямой вызов (тесты/скрипты) может передать dict — валидируем его здесь.
    if isinstance(schema, dict):
        try:
            schema = CourseSchema.model_validate(schema)
        except ValidationError as exc:
            details = "; ".join(
                f"{'.'.join(str(loc) for loc in err['loc'])}: {err['msg']}"
                for err in exc.errors()
            )
            return _failure(f"Схема CourseSchema некорректна. {details}")

    settings = Settings()  # pydantic BaseSettings читает MOODLE_URL/MOODLE_TOKEN из .env
    return _build_or_update_course_impl(
        settings, shortname, fullname, category_name, schema, mode=mode,
        visible_on_create=visible_on_create,
    )


# 15 МиБ файла → ≈20 МиБ base64 + JSON-конверт; выравнивание с post_max_size=25M.
DEFAULT_STREAMABLE_HTTP_BODY_SIZE = 26_214_400

_TRANSPORTS = ("stdio", "streamable-http", "sse")


class TransportConfig(TypedDict):
    """Конфигурация транспорта MCP-сервера (CLI-флаги + env-фолбэк)."""

    transport: Literal["stdio", "streamable-http", "sse"]
    host: str
    port: int
    streamable_http_path: str
    max_request_body_size: int


def parse_transport_args(argv: Sequence[str] | None = None) -> TransportConfig:
    """Разбирает параметры транспорта: CLI-флаги приоритетнее переменных окружения.

    Env-фолбэки: ``MCP_TRANSPORT``, ``MCP_HOST``, ``MCP_PORT``, ``MCP_PATH``,
    ``MCP_MAX_REQUEST_BODY_SIZE``. Дефолты: ``stdio``, ``127.0.0.1:8000``,
    путь ``/mcp``, размер тела запроса 25 МиБ.
    """
    parser = argparse.ArgumentParser(
        prog="moodle-mcp",
        description="Параметры транспорта MCP-сервера",
    )
    parser.add_argument(
        "--transport",
        default=None,
        help="Тип транспорта: stdio | streamable-http | sse",
    )
    parser.add_argument("--host", default=None, help="Адрес привязки (streamable-http/sse)")
    parser.add_argument("--port", type=int, default=None, help="Порт привязки")
    parser.add_argument("--path", default=None, help="Путь streamable-http (по умолчанию /mcp)")
    parser.add_argument(
        "--max-request-body-size",
        type=int,
        default=None,
        help="Максимальный размер тела запроса в байтах",
    )
    args = parser.parse_args(argv)

    env = os.environ
    transport = args.transport or env.get("MCP_TRANSPORT", "stdio")
    if transport not in _TRANSPORTS:
        expected = ", ".join(_TRANSPORTS)
        raise ValueError(f"Неизвестный транспорт: {transport!r}; ожидается один из: {expected}")

    host = args.host or env.get("MCP_HOST", "127.0.0.1")
    port = args.port if args.port is not None else int(env.get("MCP_PORT", "8000"))
    path = args.path or env.get("MCP_PATH", "/mcp")
    max_body = (
        args.max_request_body_size
        if args.max_request_body_size is not None
        else int(env.get("MCP_MAX_REQUEST_BODY_SIZE", str(DEFAULT_STREAMABLE_HTTP_BODY_SIZE)))
    )
    return TransportConfig(
        transport=cast("Literal['stdio', 'streamable-http', 'sse']", transport),
        host=host,
        port=port,
        streamable_http_path=path,
        max_request_body_size=max_body,
    )


def main() -> None:
    """Точка входа: запускает MCP-сервер на транспорте из CLI/env."""
    config = parse_transport_args()
    if config["transport"] == "streamable-http":
        mcp.run(
            transport=config["transport"],
            host=config["host"],
            port=config["port"],
            streamable_http_path=config["streamable_http_path"],
            max_request_body_size=config["max_request_body_size"],
        )
    else:
        # stdio (и sse): без kwargs — обратная совместимость с прежним поведением.
        mcp.run(transport=config["transport"])


if __name__ == "__main__":
    main()

