"""MCP-сервер для генерации и импорта вопросов в Moodle.

Пакет mcp-server: FastMCP-обвязка поверх готовых модулей ``moodle_client`` (web services) и
``quiz_xml`` (валидация). Инструменты сервера:

1. ``validate_quiz_xml(xmlcontent)`` — локальная проверка XML на `<quiz>` + синтаксис;
2. ``generate_quiz_xml(topic, ...)`` — генерация вопросов через LM Studio (OpenAI-compatible API);
3. ``import_quiz_xml(courseid, xmlcontent, categoryname?)`` —
   импорт в Moodle через WS `local_mcp_import_xml`.

Все ошибки конфигурации и сетевые сбои возвращаются структурированным ответом с ``success: false``
и человекочитаемым сообщением — сервер не падает при пустом .env или недоступном сервисе.

@package mcp-server
"""

from __future__ import annotations

import json
import re
from typing import Literal, NotRequired, TypedDict

import httpx
from mcp.server.mcpserver import MCPServer  # в SDK mcp 2.x FastMCP переименован в MCPServer

from moodle_mcp.moodle_client import (
    CourseStructureResult,
    CreateQuizResult,
    ImportResult,
    ModuleContent,
    MoodleApiError,
    Settings,
    build_client,
)
from moodle_mcp.quiz_xml import QuizXmlError

# Алиас: имя validate_quiz_xml ниже занята MCP-инструментом с тем же именем,
# поэтому внутренняя проверка вызывает исходный валидатор через явный псевдоним.
from moodle_mcp.quiz_xml import validate_quiz_xml as _validate_quiz_xml

# Имя сервера, которое видят MCP-клиенты.
SERVER_NAME = "moodle-mcp"

# Поддерживаемые типы вопросов в промпте (расширяется добавлением примеров в _QUESTION_EXAMPLES).
ALLOWED_QUESTION_TYPES: tuple[str, ...] = ("multichoice", "truefalse")

# Максимальное число вопросов за один запрос — защита локальной модели от раздутого контекста.
MAX_QUESTIONS_PER_REQUEST = 30

# Лимит символов materials в ответе get_course_materials (бюджет контекста LLM ~65536 токенов).
DEFAULT_MAX_CHARS = 60000

# Маркер обрезки: сообщает модели, какие cm_ids не попали в ответ и как их дочитать.
TRUNCATION_MARKER = (
    "\n\n[TRUNCATED: показано {shown} из {total} символов."
    " Оставшиеся cm_ids: {cmids} — запросите их отдельным батчем"
    " через get_course_materials(courseid, cmids=[...]).]"
)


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
    """Успешный результат генерации XML вопросов."""

    success: Literal[True]
    xmlcontent: str
    question_count: int
    types: dict[str, int]

# Примеры структуры Moodle XML, которые выдаются модели в промпте (соответствуют qformat_xml).
_QUESTION_EXAMPLES: dict[str, str] = {
    "multichoice": """<quiz>
  <question type="multichoice">
    <name><text>Заголовок вопроса</text></name>
    <questiontext format="html"><text><![CDATA[Текст вопроса.]]></text></questiontext>
    <defaultgrade>1.0000000</defaultgrade>
    <penalty>0.3333333</penalty>
    <hidden>0</hidden>
    <single>true</single>
    <shuffleanswers>false</shuffleanswers>
    <answernumbering>abc</answernumbering>
    <answer fraction="100" format="html">
      <text><![CDATA[Правильный ответ.]]></text>
      <feedback format="html"><text></text></feedback>
    </answer>
    <answer fraction="0" format="html">
      <text><![CDATA[Неверный вариант 1.]]></text>
      <feedback format="html"><text></text></feedback>
    </answer>
    <answer fraction="0" format="html">
      <text><![CDATA[Неверный вариант 2.]]></text>
      <feedback format="html"><text></text></feedback>
    </answer>
    <answer fraction="0" format="html">
      <text><![CDATA[Неверный вариант 3.]]></text>
      <feedback format="html"><text></text></feedback>
    </answer>
  </question>
</quiz>""",
    "truefalse": """<quiz>
  <question type="truefalse">
    <name><text>Заголовок вопроса</text></name>
    <questiontext format="html"><text><![CDATA[Текст утверждения.]]></text></questiontext>
    <defaultgrade>1.0000000</defaultgrade>
    <penalty>0.3333333</penalty>
    <hidden>0</hidden>
    <answer fraction="100" format="html">
      <text>true</text>
      <feedback format="html"><text></text></feedback>
    </answer>
    <answer fraction="0" format="html">
      <text>false</text>
      <feedback format="html"><text></text></feedback>
    </answer>
  </question>
</quiz>""",
}

# Инструкции для модели: строгий формат вывода и пример структуры.
PROMPT_TEMPLATE = """Ты — генератор тестовых вопросов в формате Moodle XML (импорт qformat_xml).
Создай {num_questions} вопрос(а) типа "{question_type}" на тему: «{topic}».

Требования к ответу:
1. Выведи ТОЛЬКО XML от <quiz> до </quiz>: без markdown-блоков и пояснений.
2. Вопрос оформляй точно по примеру (теги name/questiontext/defaultgrade обязательны).
3. Текст вопроса — на русском языке, без HTML-разметки кроме базовых тегов <p>, <strong>.

Пример структуры ({question_type}):
{example}
"""


class LLMError(Exception):
    """Ошибка обращения к LM Studio или разбора его ответа."""


def _build_prompt(topic: str, num_questions: int, question_type: str) -> str:
    """Собирает промпт для LM Studio по теме, числу и типу вопросов.

    @param topic тема генерации;
    @param num_questions сколько вопросов запросить;
    @param question_type тип вопроса (ALLOWED_QUESTION_TYPES);
    @return текст промпта.
    """
    return PROMPT_TEMPLATE.format(
        num_questions=num_questions,
        question_type=question_type,
        topic=topic.strip(),
        example=_QUESTION_EXAMPLES[question_type],
    )


def _extract_quiz_xml(text: str) -> str:
    """Вырезает корневой блок <quiz>...</quiz> из ответа модели.

    Демонтирует markdown-обёртки и любой текст до/после XML.

    @param text ответ модели (может содержать ```xml-блоки);
    @return строка с корневым тегом <quiz>;
    @raises LLMError если блок <quiz> не найден.
    """
    match = re.search(r"<quiz\b[^>]*>.*?</quiz>", text, flags=re.DOTALL | re.IGNORECASE)
    if not match:
        snippet = text.strip()[:200]
        raise LLMError(f"Модель не вернула XML с корневым тегом <quiz>. Получено: {snippet!r}")
    return match.group(0).strip()


def _llm_chat_completion(
    settings: Settings, prompt: str, transport: httpx.BaseTransport | None = None
) -> str:
    """Отправляет промпт в LM Studio (/chat/completions), возвращает текст ответа.

    @param settings конфигурация с lmstudio_url/lmstudio_model;
    @param prompt текст запроса;
    @param transport необязательный httpx-транспорт (для тестов через MockTransport);
    @return content первого сообщения choices[0];
    @raises LLMError при сетевых ошибках, HTTP-статусе != 2xx или пустом ответе.
    """
    if not settings.lmstudio_url.strip():
        raise LLMError("LLM Studio недоступен: не задан LMSTUDIO_URL")
    if not settings.lmstudio_model.strip():
        raise LLMError(
            "LLM Studio недоступен: не задан LMSTUDIO_MODEL (загрузите модель и укажите её id)"
        )

    url = f"{settings.lmstudio_url.rstrip('/')}/chat/completions"
    payload = {
        "model": settings.lmstudio_model.strip(),
        # temperature 0.4 — компромисс между разнообразием вопросов и следованием формату XML.
        "temperature": 0.4,
        "messages": [{"role": "user", "content": prompt}],
    }
    try:
        # Локальная генерация может быть медленной, поэтому таймаут увеличенный.
        client_kwargs: dict[str, object] = {"timeout": 300.0}
        if transport is not None:
            client_kwargs["transport"] = transport
        with httpx.Client(**client_kwargs) as client:
            response = client.post(url, json=payload)
    except httpx.HTTPError as exc:
        raise LLMError(f"Ошибка сети при обращении к LM Studio ({url}): {exc}") from exc

    if response.status_code != 200:
        body = response.text[:300]
        raise LLMError(f"LM Studio вернул HTTP {response.status_code}: {body}")

    try:
        data = response.json()
    except json.JSONDecodeError as exc:
        raise LLMError(f"LM Studio вернул некорректный JSON: {exc}") from exc

    try:
        content = str(data["choices"][0]["message"]["content"])
    except (KeyError, IndexError, TypeError) as exc:
        snippet = json.dumps(data, ensure_ascii=False)[:300]
        raise LLMError(f"Структура ответа LM Studio неожиданна: {snippet}") from exc

    if not content.strip():
        raise LLMError("Модель вернула пустой ответ")
    return content


def _failure(message: str) -> ToolFailure:
    """Строит стандартный результат ошибки инструмента."""
    return {"success": False, "error": message}


def _generate_quiz_xml_impl(
    settings: Settings,
    topic: str,
    num_questions: int = 5,
    question_type: str = "multichoice",
    *,
    llm_transport: httpx.BaseTransport | None = None,
) -> QuizXmlResult | ToolFailure:
    """Генерирует XML вопросов (реализация инструмента; тестируется через MockTransport).

    @param settings конфигурация приложения;
    @param topic тема генерации;
    @param num_questions число вопросов (1..MAX_QUESTIONS_PER_REQUEST);
    @param question_type тип вопроса;
    @param llm_transport транспорт для HTTP-вызовов LLM (только тесты);
    @return QuizXmlResult либо ToolFailure с описанием ошибки.
    """
    if not topic.strip():
        return _failure("Тема не может быть пустой")
    if question_type not in ALLOWED_QUESTION_TYPES:
        allowed = ", ".join(ALLOWED_QUESTION_TYPES)
        return _failure(f"Неизвестный тип вопроса '{question_type}'. Допустимые типы: {allowed}")
    try:
        num_questions = int(num_questions)
    except (TypeError, ValueError):
        return _failure("num_questions должен быть целым числом")
    if not 1 <= num_questions <= MAX_QUESTIONS_PER_REQUEST:
        return _failure(f"num_questions должно быть в диапазоне 1..{MAX_QUESTIONS_PER_REQUEST}")

    prompt = _build_prompt(topic, num_questions, question_type)
    try:
        raw_answer = _llm_chat_completion(settings, prompt, transport=llm_transport)
        xmlcontent = _extract_quiz_xml(raw_answer)
    except LLMError as exc:
        return {"success": False, "error": str(exc)}

    # Валидация сгенерированного XML до возврата результата (защита от «мусора» от модели).
    try:
        info = _validate_quiz_xml(xmlcontent)
    except QuizXmlError as exc:
        return {"success": False, "error": f"Сгенерированный XML не прошёл валидацию: {exc}"}

    return {
        "success": True,
        "xmlcontent": xmlcontent,
        "question_count": info.question_count,
        "types": dict(info.types),
    }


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
    settings: Settings, courseid: int, *, moodle_transport: httpx.BaseTransport | None = None
) -> CourseStructureResult | ToolFailure:
    """Читает структуру курса (реализация инструмента; тестируется через MockTransport).

    @param settings конфигурация приложения;
    @param courseid id курса Moodle;
    @param moodle_transport транспорт для HTTP-вызовов Moodle (только тесты);
    @return CourseStructureResult либо ToolFailure с описанием ошибки.
    """
    try:
        courseid = int(courseid)
    except (TypeError, ValueError):
        return _failure("courseid должен быть целым числом")

    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc))

    try:
        # Менеджер контекста гарантирует закрытие httpx.Client даже при MoodleApiError.
        with build_client(settings, transport=moodle_transport) as client:
            data = client.get_course_structure(courseid)
    except MoodleApiError as exc:
        result: ToolFailure = {"success": False, "error": str(exc)}
        if exc.errorcode:
            result["errorcode"] = exc.errorcode
        return result

    # client.get_course_structure бросает исключение при success=false, поэтому здесь success=True.
    data["success"] = True
    return data


def _get_course_materials_impl(
    settings: Settings,
    courseid: int,
    cmids: list[int],
    max_chars: int = DEFAULT_MAX_CHARS,
    *,
    moodle_transport: httpx.BaseTransport | None = None,
) -> CourseMaterialsResult | ToolFailure:
    """Читает материалы курса и обрезает их по лимиту max_chars (реализация инструмента).

    @param settings конфигурация приложения;
    @param courseid id курса Moodle;
    @param cmids список id модулей курса для чтения;
    @param max_chars суммарный лимит символов текста materials (> 0);
    @param moodle_transport транспорт для HTTP-вызовов Moodle (только тесты);
    @return CourseMaterialsResult либо {"success": False, "error", "errorcode"?}.
    """
    try:
        courseid = int(courseid)
    except (TypeError, ValueError):
        return _failure("courseid должен быть целым числом")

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
            data = client.get_module_content(courseid, normalized_cmids)
    except MoodleApiError as exc:
        result: ToolFailure = {"success": False, "error": str(exc)}
        if exc.errorcode:
            result["errorcode"] = exc.errorcode
        return result

    materials, truncated, omitted_cmids = _build_materials_text(data["modules"], max_chars)

    # total_chars — длина полного текста всех полученных модулей до обрезки. Считается
    # тем же хелпером, что и в _build_materials_text, поэтому двойного учёта '\n\n' нет.
    total_chars = sum(len(_module_block(module)) for module in data["modules"])

    return {
        "success": True,
        "courseid": courseid,
        "materials": materials,
        "total_chars": total_chars,
        "returned_chars": len(materials),
        "truncated": truncated,
        "omitted_cmids": omitted_cmids,
        "modules": data["modules"],
        "warnings": data.get("warnings", []),  # type: ignore[typeddict-item]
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


# === Инструменты MCP =========================================================

mcp = MCPServer(SERVER_NAME)


@mcp.tool()
def validate_quiz_xml(xmlcontent: str) -> dict[str, object]:
    """Проверяет документ Moodle XML вопросов перед импортом.

    @param xmlcontent полный XML-документ с корневым тегом <quiz>;
    @return {"valid": True, "question_count", "types"} либо {"valid": False, "error"}.
    """
    try:
        info = _validate_quiz_xml(xmlcontent)
    except QuizXmlError as exc:
        return {"valid": False, "error": str(exc)}

    return {
        "valid": True,
        "question_count": info.question_count,
        "types": dict(info.types),
    }


@mcp.tool()
def list_course_materials(courseid: int) -> CourseStructureResult | ToolFailure:
    """Возвращает структуру курса Moodle: секции и модули без контента.

    @param courseid id курса Moodle;
    @return CourseStructureResult с деревом sections[].modules[] (поддерживаемые
        модули помечены supported=true, объём контента — char_count_estimate) либо
        ToolFailure при ошибке.
    """
    return _list_course_materials_impl(Settings(), courseid)


@mcp.tool()
def get_course_materials(
    courseid: int, cmids: list[int], max_chars: int = DEFAULT_MAX_CHARS
) -> CourseMaterialsResult | ToolFailure:
    """Читает очищенные материалы указанных модулей курса (page, book, label, resource).

    @param courseid id курса Moodle;
    @param cmids список id модулей для чтения;
    @param max_chars суммарный лимит символов materials (> 0); при превышении текст
        обрезается с маркером [TRUNCATED: ...], пропущенные cm_ids возвращаются в omitted_cmids;
    @return CourseMaterialsResult (materials, total_chars, returned_chars, truncated,
        omitted_cmids, modules) либо ToolFailure при ошибке.
    """
    return _get_course_materials_impl(
        Settings(), courseid, cmids, max_chars
    )


@mcp.tool()
def generate_quiz_xml(
    topic: str, num_questions: int = 5, question_type: str = "multichoice"
) -> QuizXmlResult | ToolFailure:
    """Генерирует вопросы в формате Moodle XML через локальную LLM (LM Studio).

    @param topic тема генерации;
    @param num_questions число вопросов (1..30);
    @param question_type тип вопроса: 'multichoice' или 'truefalse';
    @return QuizXmlResult либо ToolFailure с описанием ошибки.
    """
    return _generate_quiz_xml_impl(Settings(), topic, num_questions, question_type)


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


def main() -> None:
    """Точка входа: запускает MCP-сервер по транспорту stdio."""
    mcp.run(transport="stdio")


if __name__ == "__main__":
    main()

