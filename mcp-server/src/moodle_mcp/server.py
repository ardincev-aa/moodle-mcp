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
import hmac
import os
from collections.abc import Awaitable, Callable, Sequence
from typing import Literal, NotRequired, TypedDict, cast

import anyio
import httpx
from pydantic import ValidationError

from moodle_mcp._compat import MCPServer
from moodle_mcp._shared import ToolFailure, _failure, _resolve_course_id
from moodle_mcp.course_schema import CourseSchema, sanitize_html_fragment
from moodle_mcp.course_tools import (
    BuildCourseResult,
    UpdateModuleSchema,
    _build_or_update_course_impl,
    _delete_empty_sections_impl,
    _update_module_impl,
    _upload_course_resource_impl,
)
from moodle_mcp.moodle_client import (
    CourseStructureResult,
    CreateQuizResult,
    DeleteEmptySectionsResult,
    FindCoursesResult,
    ImportResult,
    ModuleContent,
    MoodleApiError,
    PopulateCourseResult,
    Settings,
    UpdateModuleResult,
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

# Маркер частичной обрезки контента модуля (#56): модуль попал в ответ, но его контент
# урезан по остатку бюджета max_chars. Отличается от TRUNCATION_MARKER тем, что
# сообщает о потере внутри модуля, а не о пропущенных cm_ids.
PARTIAL_TRUNCATION_MARKER = (
    "\n\n[TRUNCATED: контент модуля '{name}' (cmid={cmid}) обрезан до {shown} символов]"
)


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


class QuizValidationResult(TypedDict):
    """Успешный результат локальной валидации XML вопросов перед импортом."""

    success: Literal[True]
    question_count: int
    types: dict[str, int]
    warnings: NotRequired[list[str]]


def _validate_quiz_xml_for_import(
    xmlcontent: str,
) -> QuizValidationResult | ToolFailure:
    """Локально валидирует XML вопросов перед импортом (с единым errorcode).

    @param xmlcontent полный документ Moodle XML с корневым тегом <quiz>;
    @return QuizValidationResult (question_count, types, warnings?) либо ToolFailure
        с errorcode='quizvalidationfailed'.
    """
    try:
        info = _validate_quiz_xml(xmlcontent)
    except QuizXmlError as exc:
        return _failure(f"XML не прошёл валидацию: {exc}", "quizvalidationfailed")

    result: QuizValidationResult = {
        "success": True,
        "question_count": info.question_count,
        "types": dict(info.types),
    }
    if info.warnings:
        result["warnings"] = list(info.warnings)
    return result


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
        return _failure("courseid должен быть целым числом", "invalidcourseid")
    if not xmlcontent.strip():
        return _failure("xmlcontent пуст — нечего импортировать", "emptyxml")

    # Предварительная локальная проверка: экономит сетевой вызов и даёт понятную ошибку до Moodle.
    validation = _validate_quiz_xml_for_import(xmlcontent)
    if validation.get("success") is False:
        return cast(ToolFailure, validation)

    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc), exc.errorcode or "moodleconfig")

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
    warnings = cast(list[dict[str, object]], module.get("warnings") or [])
    return any(warning.get("warningcode") == "cmnotfound" for warning in warnings)


def _build_materials_text(
    modules: list[ModuleContent], max_chars: int
) -> tuple[str, bool, list[int], dict[int, ModuleContent]]:
    """Склеивает блоки материалов в один текст с обрезкой по лимиту символов.

    @param modules модули в порядке чтения;
    @param max_chars суммарный лимит текста materials (без маркеров);
    @return кортеж (text, truncated, omitted_cmids, partial): text — собранный текст
        (с маркерами [TRUNCATED: ...] при обрезке), truncated — была ли обрезка
        (полная или частичная), omitted_cmids — cmid'ы модулей, не попавших в текст,
        partial — map cmid → модуль с обрезанным content и truncated=True (частично
        обрезанные модули; исходные модули не мутируются).
    """
    # Полный объём всех полученных модулей считается заранее: в маркере обрезки
    # нужно показать реальный total, а не только усечённый остаток.
    total_all_chars = sum(len(_module_block(module)) for module in modules)

    blocks: list[str] = []
    included_len = 0
    partial: dict[int, ModuleContent] = {}
    for module in modules:
        block = _module_block(module)
        if included_len + len(block) <= max_chars:
            blocks.append(block)
            included_len += len(block)
            continue
        # Блок не влезает целиком (#56): если остаток бюджета ещё есть — обрезаем
        # контент модуля по нему, иначе пропускаем модуль и всё последующее.
        # Для HTML-контента (format='html') частичная обрезка запрещена: рвать
        # разметку нельзя, поэтому модуль целиком уходит в omitted_cmids.
        remaining = max_chars - included_len
        if remaining <= 0 or module.get("format") == "html":
            break
        header = f"\n\n## [{module['modname']}] {module['name']} (cmid={module['cmid']})\n"
        keep = max(0, remaining - len(header))
        truncated_content = module["content"].strip()[:keep]
        blocks.append(
            header
            + truncated_content
            + PARTIAL_TRUNCATION_MARKER.format(
                name=module["name"], cmid=module["cmid"], shown=len(truncated_content)
            )
        )
        included_len += len(header) + len(truncated_content)
        partial[module["cmid"]] = {
            **module,
            "content": truncated_content,
            "truncated": True,
        }
        break  # Остаток исчерпан — все последующие модули пропускаются.

    if not blocks:
        if not modules:
            omitted: list[int] = []
            truncated = False
            text = ""
        else:
            # Модули есть, но ни один не влез целиком (например, первый — format='html'):
            # это полная обрезка — все cmid'ы уходят в omitted_cmids с маркером (#69).
            omitted = [m["cmid"] for m in modules]
            truncated = True
            text = TRUNCATION_MARKER.format(
                shown=0,
                total=total_all_chars,
                cmids=", ".join(str(c) for c in omitted),
            ).lstrip()
    else:
        kept_cmids = {m["cmid"] for m in modules[: len(blocks)]}
        omitted = [m["cmid"] for m in modules if m["cmid"] not in kept_cmids]
        truncated = bool(partial) or bool(omitted)
        text = "".join(blocks)
        if omitted:
            # Пропущенные модули перечисляем в маркере с реальным общим объёмом.
            text += TRUNCATION_MARKER.format(
                shown=included_len,
                total=total_all_chars,
                cmids=", ".join(str(c) for c in omitted),
            )

    return (text, truncated, omitted, partial)


def _list_course_materials_impl(
    settings: Settings,
    courseid: int | str,
    *,
    include_system: bool = False,
    moodle_transport: httpx.BaseTransport | None = None,
) -> CourseStructureResult | ToolFailure:
    """Читает структуру курса (реализация инструмента; тестируется через MockTransport).

    @param settings конфигурация приложения;
    @param courseid id курса Moodle либо его shortname (резолвится через find_courses);
    @param include_system включать системные модули (например, qbank);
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
            data = client.get_course_structure(resolved, include_system=include_system)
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
    offset: int = 0,
    limit: int = 50,
    *,
    moodle_transport: httpx.BaseTransport | None = None,
) -> FindCoursesResult | ToolFailure:
    """Ищет курсы Moodle по подстроке shortname/fullname (реализация инструмента).

    @param settings конфигурация приложения;
    @param query подстрока без учёта регистра; пустая строка — все курсы, кроме курса сайта;
    @param category_id id категории для фильтрации; 0 — без фильтра;
    @param offset смещение выдачи (количество пропускаемых записей; >= 0);
    @param limit максимум записей в выдаче (1..200);
    @param moodle_transport транспорт для HTTP-вызовов Moodle (только тесты);
    @return FindCoursesResult либо ToolFailure с описанием ошибки.
    """
    try:
        limit = int(limit)
        category_id = int(category_id)
        offset = int(offset)
    except (TypeError, ValueError):
        return _failure("limit, category_id и offset должны быть целыми числами")
    if offset < 0:
        return _failure("offset не может быть отрицательным")
    if limit < 1 or limit > 200:
        return _failure("limit должен быть в диапазоне 1..200")
    if category_id < 0:
        return _failure("category_id не может быть отрицательным")

    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc))

    try:
        with build_client(settings, transport=moodle_transport) as client:
            data = client.find_courses(query, category_id, offset, limit)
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
    raw_html: bool = False,
    *,
    moodle_transport: httpx.BaseTransport | None = None,
) -> CourseMaterialsResult | ToolFailure:
    """Читает материалы курса и обрезает их по лимиту max_chars (реализация инструмента).

    @param settings конфигурация приложения;
    @param courseid id курса Moodle либо его shortname (резолвится через find_courses);
    @param cmids список id модулей курса для чтения; модули, которых нет в курсе, в текст
        не попадают, а их предупреждения поднимаются в общий список warnings;
    @param max_chars суммарный лимит символов текста materials (> 0);
    @param raw_html вернуть HTML-вёрстку (page/label/book) вместо Markdown; при
        ``True`` частичная обрезка HTML-модулей отключена;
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
    if max_chars > 200000:
        return _failure("max_chars не должно превышать 200000")

    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc))

    try:
        with build_client(settings, transport=moodle_transport) as client:
            resolved = _resolve_course_id(client, courseid)
            data = client.get_module_content(resolved, normalized_cmids, raw_html=raw_html)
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

    materials, truncated, omitted_cmids, partial = _build_materials_text(
        resolved_modules, max_chars
    )

    # total_chars — длина полного текста всех полученных модулей ДО обрезки (#56).
    # Считается тем же хелпером, что и в _build_materials_text, поэтому двойного учёта '\n\n' нет.
    total_chars = sum(len(_module_block(module)) for module in resolved_modules)

    # Частично обрезанные модули (#56) отражаются в ответе: content заменяется на
    # обрезанный, truncated=True. Работаем с копиями, чтобы не мутировать данные клиента.
    for index, module in enumerate(resolved_modules):
        replacement = partial.get(module["cmid"])
        if replacement is not None:
            resolved_modules[index] = replacement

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
        "warnings": warnings,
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
    try:
        maxgrade = float(maxgrade)
    except (TypeError, ValueError):
        return _failure("maxgrade должен быть числом")
    if maxgrade <= 0:
        return _failure("maxgrade должен быть больше нуля")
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
                # intro приходит от агента: чистим по whitelist до отправки в Moodle.
                intro=sanitize_html_fragment(intro),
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
def list_course_materials(
    courseid: int | str, include_system: bool = False
) -> CourseStructureResult | ToolFailure:
    """Возвращает структуру курса Moodle: секции и модули без контента.

    Каждая секция и каждый модуль несут поле ``visible`` (int ``0|1``; ``0`` — скрыто
    от студентов) и ``idnumber`` (строка; ``''`` если не задан). Модули типа ``url``
    дополнительно несут поле ``url`` с внешней ссылкой (у остальных модулей — ``''``).
    При инспекции курса агент обязан явно сообщать пользователю о скрытых
    (``visible == 0``) элементах.

    @param courseid id курса Moodle либо его shortname (например ``my-course-2024``);
    @param include_system включить системные модули (например, банк вопросов ``qbank``),
        которые по умолчанию скрыты из структуры;
    @return CourseStructureResult с деревом sections[].modules[] (поддерживаемые
        модули помечены supported=true, объём контента — char_count_estimate) либо
        ToolFailure при ошибке.
    """
    return _list_course_materials_impl(Settings(), courseid, include_system=include_system)


@mcp.tool()
def get_course_materials(
    courseid: int | str,
    cmids: list[int],
    max_chars: int = DEFAULT_MAX_CHARS,
    raw_html: bool = False,
) -> CourseMaterialsResult | ToolFailure:
    """Читает очищенные материалы указанных модулей курса (page, book, label, resource, quiz).

    @param courseid id курса Moodle либо его shortname (например ``my-course-2024``);
    @param cmids список id модулей для чтения; cmid, которых нет в курсе, в materials и
        modules не попадают, а их предупреждения возвращаются в warnings (если не найден
        ни один — materials пустой при success=true);
    @param max_chars суммарный лимит символов materials (> 0); при превышении текст
        обрезается с маркером [TRUNCATED: ...], пропущенные cm_ids возвращаются в omitted_cmids;
    @param raw_html вернуть HTML-вёрстку (page/label/book) вместо Markdown; при ``True``
        HTML-модули не обрезаются частично, а целиком уходят в omitted_cmids;
    @return CourseMaterialsResult (materials, total_chars, returned_chars, truncated,
        omitted_cmids, modules) либо ToolFailure при ошибке.
    """
    return _get_course_materials_impl(
        Settings(), courseid, cmids, max_chars, raw_html=raw_html
    )


@mcp.tool()
def find_courses(
    query: str = "", category_id: int = 0, offset: int = 0, limit: int = 50
) -> FindCoursesResult | ToolFailure:
    """Ищет курсы Moodle по подстроке shortname/fullname.

    @param query подстрока без учёта регистра; пустая строка — все курсы, кроме курса сайта;
    @param category_id id категории Moodle для фильтрации; 0 — без фильтра;
    @param offset смещение выдачи (количество пропускаемых записей; >= 0);
    @param limit максимум записей в выдаче (1..200);
    @return FindCoursesResult со списком courses (id, shortname, fullname, categoryid,
        categoryname, visible), полями total и has_more либо ToolFailure при ошибке.
    """
    return _find_courses_impl(Settings(), query, category_id, offset, limit)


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
        ``type`` ('multichoice'|'truefalse'|'shortanswer'), ``questiontext``; для multichoice —
        ``answers`` (>= 2 варианта, ровно один ``correct=true``); для truefalse —
        ``truefalse_answer`` (true/false) и необязательные
        ``correct_feedback``/``incorrect_feedback``; для shortanswer —
        ``usecase`` (0/1) и ``answers`` (>= 1 ответ с fraction=100);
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
def update_module(schema: UpdateModuleSchema) -> UpdateModuleResult | ToolFailure:
    """Точечно обновляет ОДИН существующий модуль курса по его cmid (page/book/url/resource/label).

    Для правки ОДНОГО существующего модуля вызывайте этот инструмент (``update_module``
    с ``cmid``), а НЕ ``build_or_update_course``: ``build_or_update_course`` пересобирает
    секции курса целиком, тогда как ``update_module`` меняет только указанный модуль,
    сохраняя его ``cmid``, ``instance`` и соседние модули. Тип модуля определяется по
    ``cmid`` на стороне Moodle; поля, не относящиеся к типу модуля, игнорируются.
    Для resource файл (``file_path`` либо ``filename`` + ``file_content_base64``)
    предварительно загружается в draft-зону, затем передаётся ``draftitemid``.

    @param schema параметры обновления UpdateModuleSchema: cmid (обязателен), name,
        intro, content (Markdown → HTML), chapters (book: title/content/subchapter),
        externalurl + display (url; display 0..6), file_path или filename +
        file_content_base64 + display (resource), idnumber (≤100), visible (0|1);
    @return UpdateModuleResult (cmid, action='updated', warnings) либо ToolFailure.
    """
    # Совместимость со словарём: прямой вызов (тесты/скрипты) может передать dict.
    if isinstance(schema, dict):
        try:
            schema = UpdateModuleSchema.model_validate(schema)
        except ValidationError as exc:
            details = "; ".join(
                f"{'.'.join(str(loc) for loc in err['loc'])}: {err['msg']}" for err in exc.errors()
            )
            return _failure(f"Схема UpdateModuleSchema некорректна. {details}")

    return _update_module_impl(Settings(), schema.cmid, schema)


@mcp.tool()
def build_or_update_course(
    shortname: str,
    fullname: str,
    category_name: str,
    schema: CourseSchema,
    mode: Literal["replace", "append"] = "replace",
    allow_shrink: bool = False,
    visible_on_create: Literal[0, 1] = 0,
) -> BuildCourseResult | ToolFailure:
    """Создать (или обновить) курс и наполнить его из схемы CourseSchema.

    Полный цикл за один вызов: find_or_create_category → ensure_course → импорт
    inline-Moodle XML вопросов quiz-модулей в банк вопросов курса → populate_course.
    Для точечной правки ОДНОГО существующего модуля по cmid (page/book/url/resource/
    label) используйте инструмент ``update_module(cmid=...)``, а не этот инструмент.

    @param shortname уникальный короткий идентификатор курса;
    @param fullname полное название курса;
    @param category_name имя категории верхнего уровня (без родителя);
    @param schema схема CourseSchema: shortname, fullname, summary, sections[] с
        modules (label/page/book/resource/url/quiz); quiz принимает question_ids из банка или
        inline xmlcontent (Moodle XML с корневым тегом <quiz>); resource принимает
        локальный file_path (≤ 15 МБ) — файл загружается в draft-зону перед
        populate_course, и display (0=auto, 1=embed, 2=frame, 3=new, 4=download,
        5=open, 6=popup); url принимает externalurl (http/https) и display.
        Каждая секция и каждый модуль несут visible (0|1, дефолт 1) — видимость
        независимо от видимости секции.
        Пример структуры schema:
        {
          "sections": [
            {
              "sectionnum": -1,  # -1: создать секцию в конце; 0: обновить нулевую секцию
              "name": "Общее",
              "visible": 1,
              "modules": [
                {"type": "label", "content": "Markdown текст"},
                {"type": "page", "name": "Страница", "intro": "Intro", "content": "Markdown"},
                {"type": "book", "name": "Книга", "chapters": [
                    {"title": "Глава", "content": "...", "subchapter": 0}
                ]},
                {"type": "resource", "name": "Файл", "file_path": "/tmp/file.pdf"},
                {"type": "url", "name": "Ссылка", "externalurl": "https://example.com",
                 "display": 0, "visible": 1},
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
        удаляются только модули, отсутствующие в схеме, — не только из явно переданных
        секций, но и из существующих секций курса с ``section > 0``, не переданных
        в ``sections``; секция 0 остаётся нетронутой, если не передана явно.
        Ответ содержит счётчик ``modulesupdated`` и отчёт ``modules[]`` с полем
        ``action`` (``created`` | ``updated``).
        append — только добавлять;

    @param allow_shrink true — разрешить replace quiz-модуля с меньшим числом вопросов,
        чем сейчас в тесте (иначе запрос отклоняется ошибкой quizshrinkblocked);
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
                f"{'.'.join(str(loc) for loc in err['loc'])}: {err['msg']}" for err in exc.errors()
            )
            return _failure(f"Схема CourseSchema некорректна. {details}")

    settings = Settings()  # pydantic BaseSettings читает MOODLE_URL/MOODLE_TOKEN из .env
    return _build_or_update_course_impl(
        settings,
        shortname,
        fullname,
        category_name,
        schema,
        mode=mode,
        allow_shrink=allow_shrink,
        visible_on_create=visible_on_create,
    )


# 15 МиБ файла → ≈20 МиБ base64 + JSON-конверт; выравнивание с post_max_size=25M.
DEFAULT_STREAMABLE_HTTP_BODY_SIZE = 26_214_400

_TRANSPORTS = ("stdio", "streamable-http", "sse")

# Адреса loopback: только на них streamable-http разрешено поднимать без MCP_AUTH_TOKEN.
LOCAL_HOSTS = ("127.0.0.1", "localhost", "::1")

# Типы ASGI-приложения/сообщений для middleware-обёртки аутентификации.
ASGIMessage = dict[str, object]
ASGIReceive = Callable[[], Awaitable[ASGIMessage]]
ASGISend = Callable[[ASGIMessage], Awaitable[None]]
ASGIApp = Callable[[ASGIMessage, ASGIReceive, ASGISend], Awaitable[None]]


def _bearer_token_ok(authorization: str | None, expected_token: str) -> bool:
    """Проверить ``Authorization: Bearer <token>`` (сравнение тайм-безопасное)."""
    if not expected_token or not authorization:
        return False
    scheme, _, token = authorization.partition(" ")
    if scheme.lower() != "bearer":
        return False
    return hmac.compare_digest(token.strip(), expected_token)


class BearerAuthMiddleware:
    """ASGI-обёртка: пропускает HTTP-запросы только с ``Authorization: Bearer <token>``.

    Транспорт ``streamable-http`` даёт доступ ко всем MCP-инструментам (включая
    чтение файлов через ``RESOURCE_ROOT`` и запись курсов в Moodle), поэтому
    без аутентификации его нельзя выставлять за пределы loopback.
    """

    def __init__(self, app: ASGIApp, expected_token: str) -> None:
        """Обернуть ASGI-приложение, требуя указанный bearer-токен."""
        self._app = app
        self._expected_token = expected_token

    async def __call__(self, scope: ASGIMessage, receive: ASGIReceive, send: ASGISend) -> None:
        """Проверить заголовок Authorization; при отказе ответить 401 без вызова приложения."""
        if scope.get("type") != "http":
            await self._app(scope, receive, send)
            return
        raw_headers = cast(list[tuple[bytes, bytes]], scope.get("headers") or [])
        headers = {
            key.decode("latin-1").lower(): value.decode("latin-1") for key, value in raw_headers
        }
        if not _bearer_token_ok(headers.get("authorization"), self._expected_token):
            body = b'{"error":"unauthorized"}'
            await send(
                {
                    "type": "http.response.start",
                    "status": 401,
                    "headers": [
                        (b"content-type", b"application/json"),
                        (b"content-length", str(len(body)).encode("ascii")),
                        (b"www-authenticate", b"Bearer"),
                    ],
                }
            )
            await send({"type": "http.response.body", "body": body})
            return
        await self._app(scope, receive, send)


def resolve_auth_token(host: str) -> str:
    """Вернуть MCP_AUTH_TOKEN и запретить запуск streamable-http без него вне loopback."""
    token = os.environ.get("MCP_AUTH_TOKEN", "").strip()
    if not token and host not in LOCAL_HOSTS:
        raise ValueError(
            "MCP_AUTH_TOKEN обязателен для streamable-http на не-loopback адресе "
            f"({host}): задайте токен в окружении/.env или слушайте 127.0.0.1 "
            "за аутентифицирующим reverse-proxy."
        )
    return token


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


def _run_streamable_http(config: TransportConfig, auth_token: str) -> None:
    """Запустить streamable-http, обернув ASGI-приложение bearer-аутентификацией.

    @param config параметры транспорта (host/port/путь/лимит тела);
    @param auth_token ожидаемый bearer-токен (пустая строка — только loopback).
    """
    import uvicorn

    starlette_app = mcp.streamable_http_app(
        streamable_http_path=config["streamable_http_path"],
        max_request_body_size=config["max_request_body_size"],
        host=config["host"],
    )
    asgi_app: ASGIApp = cast(ASGIApp, starlette_app)
    if auth_token:
        asgi_app = BearerAuthMiddleware(asgi_app, auth_token)
    uvicorn_config = uvicorn.Config(
        asgi_app,
        host=config["host"],
        port=config["port"],
        log_level="info",
    )
    server = uvicorn.Server(uvicorn_config)
    anyio.run(server.serve)


def main() -> None:
    """Точка входа: запускает MCP-сервер на транспорте из CLI/env."""
    config = parse_transport_args()
    if config["transport"] == "streamable-http":
        # Вне loopback без bearer-токена сервер не поднимается (см. resolve_auth_token).
        auth_token = resolve_auth_token(config["host"])
        _run_streamable_http(config, auth_token)
    else:
        # stdio (и sse): без kwargs — обратная совместимость с прежним поведением.
        mcp.run(transport=config["transport"])


if __name__ == "__main__":
    main()
