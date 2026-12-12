"""MCP-сервер для генерации и импорта вопросов в Moodle.

Пакет mcp-server: MCPServer-обвязка поверх готовых модулей ``moodle_client`` (web services),
``quiz_xml`` (валидация) и ``course_schema`` (структура курса). Инструменты сервера:

1. ``validate_quiz_xml(xmlcontent)`` — локальная проверка XML на `<quiz>` + синтаксис;
2. ``generate_quiz_xml(topic, ...)`` — генерация вопросов через LM Studio (OpenAI-compatible API);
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

import json
import re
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
    """Успешный результат генерации XML вопросов."""

    success: Literal[True]
    xmlcontent: str
    question_count: int
    types: dict[str, int]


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
    @param cmids список id модулей курса для чтения;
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

    materials, truncated, omitted_cmids = _build_materials_text(data["modules"], max_chars)

    # total_chars — длина полного текста всех полученных модулей до обрезки. Считается
    # тем же хелпером, что и в _build_materials_text, поэтому двойного учёта '\n\n' нет.
    total_chars = sum(len(_module_block(module)) for module in data["modules"])

    return {
        "success": True,
        "courseid": resolved,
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
    file_path: str,
    intro: str = "",
    display: int = 0,
    *,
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
    @param file_path путь к локальному файлу (≤ 15 МБ);
    @param intro необязательное описание модуля (Markdown → HTML);
    @param display режим отображения ресурса: 0=auto, 1=embed, 2=frame, 3=new,
        4=download, 5=open, 6=popup;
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

    # Локальные проверки файла — до любого обращения к Moodle.
    prepared = _read_resource_file(file_path)
    if isinstance(prepared, dict):
        return prepared
    filename, content = prepared

    try:
        settings.validate_config()  # MoodleConfigError при пустых MOODLE_URL/MOODLE_TOKEN
    except MoodleApiError as exc:
        return _failure(str(exc))

    try:
        # Менеджер контекста гарантирует закрытие httpx.Client даже при MoodleApiError.
        with build_client(settings, transport=moodle_transport, timeout=TIMEOUT_UPLOAD) as client:
            resolved = _resolve_course_id(client, course_id)
            uploaded: UploadDraftFileResult = client.upload_draft_file(filename, content)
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
            # Флаг схемы: после наполнения убираем пустые секции, оставшиеся в курсе.
            # Секция 0 (General) не удаляется никогда — гарантия на стороне WS.
            if schema.remove_empty_sections:
                cleanup_result = client.delete_empty_sections(courseid, dry_run=False)
                sectionsdeleted = int(cleanup_result["deletedcount"])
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
    file_path: str,
    intro: str = "",
    display: int = 0,
) -> PopulateCourseResult | ToolFailure:
    """Загружает локальный файл и создаёт модуль-ресурс (resource) в курсе Moodle.

    Два WS за один вызов: ``local_mcp_upload_draft_file`` (файл → draft-зона
    пользователя) и ``local_mcp_populate_course`` (draft → ``mod_resource``).

    @param course_id id курса Moodle либо его shortname (например ``my-course-2024``);
    @param section номер секции курса (-1 — новая секция в конце);
    @param name название модуля-ресурса;
    @param file_path путь к локальному файлу на машине MCP-сервера (лимит 15 МБ);
    @param intro необязательное описание модуля (Markdown → HTML);
    @param display режим отображения ресурса: 0=auto, 1=embed, 2=frame, 3=new,
        4=download, 5=open, 6=popup;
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


def main() -> None:
    """Точка входа: запускает MCP-сервер по транспорту stdio."""
    mcp.run(transport="stdio")


if __name__ == "__main__":
    main()

