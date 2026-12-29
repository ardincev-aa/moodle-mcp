"""HTTP-клиент Moodle REST Web Service для импорта вопросов.

Использует WS-функцию ``local_mcp_import_xml`` локального плагина
``mcp`` (см. ``db/services.php``). Конфигурация берётся только из
окружения / файла ``.env`` через pydantic-settings; токены в коде не
захардкожены.

@package mcp-server
"""

from __future__ import annotations

import base64
import re
from pathlib import Path
from typing import Literal, NotRequired, Self, TypedDict, cast
from urllib.parse import urlparse

import httpx
from pydantic_settings import BaseSettings, SettingsConfigDict

WS_FUNCTION = "local_mcp_import_xml"
WS_FUNCTION_CREATE_QUIZ = "local_mcp_create_quiz"
WS_FUNCTION_GET_STRUCTURE = "local_mcp_get_course_structure"
WS_FUNCTION_GET_CONTENT = "local_mcp_get_module_content"
WS_FUNCTION_FIND_CATEGORY = "local_mcp_find_or_create_category"
WS_FUNCTION_ENSURE_COURSE = "local_mcp_ensure_course"
WS_FUNCTION_POPULATE_COURSE = "local_mcp_populate_course"
WS_FUNCTION_FIND_COURSES = "local_mcp_find_courses"
WS_FUNCTION_DELETE_EMPTY_SECTIONS = "local_mcp_delete_empty_sections"
WS_FUNCTION_UPLOAD_DRAFT_FILE = "local_mcp_upload_draft_file"
WS_FUNCTION_UPDATE_MODULE = "local_mcp_update_module"

# Предельный размер файла ресурса: совпадает с лимитом WS local_mcp_upload_draft_file
# (payload REST-запроса кодируется base64, крупные файлы отклоняются до сети).
MAX_DRAFT_FILE_SIZE = 15 * 1024 * 1024

# Таймаут сетевого запроса для upload/populate: файл до 15 МБ уходит в теле POST,
# поэтому стандартного таймаута мало — держим единую константу для обоих вызовов.
TIMEOUT_UPLOAD = 120.0

# Путь к .env разрешается от файла модуля (mcp-server/.env), а не от текущей
# рабочей директории — настройки находятся при запуске из любого места.
ENV_FILE = Path(__file__).resolve().parents[2] / ".env"


def normalize_ws_bool(value: object) -> object:
    """Привести ``bool`` к ``1``/``0`` рекурсивно (вложенные dict/list/tuple).

    httpx кодирует ``True``/``False`` в form-data как ``'true'``/``'false'``.
    Ядро Moodle (``core_external\\external_api::validate_parameters()``) для
    ``PARAM_BOOL`` принимает только ``bool``/``0``/``1``/``'0'``/``'1'``, а на
    строке ``'false'`` уходит в ``validate_param()`` и бросает
    ``invalid_parameter_exception`` (``invalidparameter``). Остальные типы
    возвращаются без изменений.
    """
    if isinstance(value, bool):
        return int(value)
    if isinstance(value, dict):
        return {key: normalize_ws_bool(item) for key, item in value.items()}
    if isinstance(value, (list, tuple)):
        return [normalize_ws_bool(item) for item in value]
    return value


def _sanitize_error_body(text: str, limit: int = 200, token: str = "") -> str:
    """Сократить тело HTTP-ответа до безопасного сниппета (HTML → текст, ≤ limit симв.).

    Теги HTML заменяются пробелами, повторы пробелов сворачиваются, а значения
    ``wstoken``/``token``/``password`` маскируются (``token=***``), чтобы секреты
    не попадали в сообщения об ошибках и логи. Если передан ``token``, его
    значение маскируется дополнительно и **до** обрезки по ``limit``: токен не
    утёчет ни в виде ``wstoken=...``, ни как отдельная подстрока тела ответа,
    ни обрезанным фрагментом на границе ``limit``.
    """
    cleaned = re.sub(r"<[^>]+>", " ", text)
    cleaned = re.sub(r"\s+", " ", cleaned).strip()
    cleaned = re.sub(r"(?i)\b(wstoken|token|password)=[^\s&;]+", r"\1=***", cleaned)
    if token and token in cleaned:
        cleaned = cleaned.replace(token, "***")
    return cleaned[:limit]


class MoodleApiError(Exception):
    """Базовая ошибка взаимодействия с Moodle API."""

    def __init__(self, message: str, errorcode: str | None = None) -> None:
        super().__init__(message)
        self.errorcode = errorcode


class MoodleConfigError(MoodleApiError):
    """Некорректная или неполная конфигурация (нет URL/токена)."""


class MoodleConnectionError(MoodleApiError):
    """Сетевая ошибка: Moodle недоступен или запрос не уложился в таймаут."""


class MoodleHTTPError(MoodleApiError):
    """Moodle вернул HTTP-код вне диапазона 2xx."""

    def __init__(self, message: str, status_code: int) -> None:
        super().__init__(message)
        self.status_code = status_code


def _failure_from_warnings(warnings: list[object], failure_detail: str) -> MoodleApiError:
    """Собрать ``MoodleApiError`` из ``warnings`` ответа WS (``success=false``).

    Если первый warning — словарь с ``message``/``warningcode``, человекочитаемый
    текст и код ошибки пробрасываются в исключение (``errorcode`` виден вызывающему,
    например в ``ToolFailure``); иначе fallback — первые пять warnings склеиваются
    как есть.
    """
    if warnings and isinstance(warnings[0], dict):
        first = cast("dict[str, object]", warnings[0])
        message = str(first.get("message") or "")
        warningcode = first.get("warningcode")
        return MoodleApiError(
            f"{failure_detail}: {message}",
            errorcode=str(warningcode) if warningcode else None,
        )
    detail = "; ".join(str(w) for w in warnings[:5]) or "сервер не вернул success=true"
    return MoodleApiError(f"{failure_detail}: {detail}")


class Settings(BaseSettings):
    """Конфигурация из переменных окружения (и .env)."""

    model_config = SettingsConfigDict(env_file=ENV_FILE, env_file_encoding="utf-8", extra="ignore")

    moodle_url: str = ""  # например http://localhost:8080
    moodle_token: str = ""  # перманентный токен сервиса mcp
    moodle_service: str = "mcp"  # shortname сервиса (для справочных сообщений)
    # Корневой каталог для локальных файлов ресурсов (file_path). Пусто — чтение с диска
    # отключено: файл можно передать только через filename + file_content_base64.
    resource_root: str = ""

    def validate_config(self) -> None:
        """Проверить обязательные поля и понятным образом сообщить о проблеме."""
        if not self.moodle_url.strip():
            raise MoodleConfigError(
                "Не задан MOODLE_URL: укажите базовый URL Moodle (например http://localhost:8080) "
                "в окружении или в .env."
            )
        if not self.moodle_token.strip() or self.moodle_token == "replace-with-permanent-token":
            raise MoodleConfigError(
                f"Не задан MOODLE_TOKEN (сервис '{self.moodle_service}'): выдайте "
                "перманентный токен и пропишите его в .env."
            )
        parsed = urlparse(self.moodle_url.strip())
        if parsed.scheme not in ("http", "https") or not parsed.hostname:
            raise MoodleConfigError(
                f"MOODLE_URL '{self.moodle_url}' некорректен: ожидается полный URL вида "
                "'http://localhost:8080' со схемой http/https и хостом."
            )


class ImportResult(TypedDict):
    """Успешный ответ WS ``local_mcp_import_xml`` (данные с success=true)."""

    success: Literal[True]
    imported: NotRequired[int]
    skipped: NotRequired[int]
    categoryid: NotRequired[int]
    questionids: NotRequired[list[int]]
    warnings: NotRequired[list[object]]


class CreateQuizResult(TypedDict):
    """Успешный ответ WS ``local_mcp_create_quiz`` (данные с success=true)."""

    success: Literal[True]
    quizid: int
    cmid: int
    url: str
    addedcount: int
    warnings: NotRequired[list[object]]


class ModuleMeta(TypedDict):
    """Метаданные модуля курса без содержимого."""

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


class Section(TypedDict):
    """Секция курса с метаданными входящих модулей."""

    sectionid: int
    section: int
    name: str
    summary: str
    visible: int
    available: bool
    modules: list[ModuleMeta]


class CourseStructureResult(TypedDict):
    """Успешный ответ WS ``local_mcp_get_course_structure``."""

    success: Literal[True]
    courseid: int
    fullname: str
    shortname: str
    idnumber: str
    sections: list[Section]
    warnings: NotRequired[list[object]]


class ModuleContent(TypedDict):
    """Очищенный контент одного модуля курса."""

    cmid: int
    modname: str
    name: str
    content: str
    format: str
    truncated: bool
    warnings: NotRequired[list[object]]


class ModuleContentResult(TypedDict):
    """Успешный ответ WS ``local_mcp_get_module_content``."""

    success: Literal[True]
    courseid: int
    modules: list[ModuleContent]
    warnings: NotRequired[list[object]]


class FindCategoryResult(TypedDict):
    """Успешный ответ WS ``local_mcp_find_or_create_category`` (данные с success=true)."""

    success: Literal[True]
    categoryid: int
    created: bool
    warnings: NotRequired[list[object]]


class EnsureCourseResult(TypedDict):
    """Успешный ответ WS ``local_mcp_ensure_course`` (данные с success=true)."""

    success: Literal[True]
    courseid: int
    created: bool
    visible: int
    warnings: NotRequired[list[object]]


class CourseSearchEntry(TypedDict):
    """Запись курса в выдаче поиска ``local_mcp_find_courses``."""

    id: int
    shortname: str
    fullname: str
    categoryid: int
    categoryname: str
    visible: bool


class FindCoursesResult(TypedDict):
    """Успешный ответ WS ``local_mcp_find_courses`` (данные с success=true)."""

    success: Literal[True]
    courses: list[CourseSearchEntry]
    total: int
    has_more: bool
    warnings: NotRequired[list[object]]


class ModuleAction(TypedDict):
    """Действие, выполненное с модулем курса при наполнении (populate_course)."""

    modname: str
    name: str
    action: str  # "created" | "updated"
    cmid: int


class PopulateCourseResult(TypedDict):
    """Успешный ответ WS ``local_mcp_populate_course`` (данные с success=true)."""

    success: Literal[True]
    courseid: int
    sectionsprocessed: int
    modulescreated: int
    # Поле опционально: старые сборки WS-функции отвечают без него (обратная совместимость).
    modulesupdated: NotRequired[int]
    modulesdeleted: int
    modules: NotRequired[list[ModuleAction]]
    warnings: NotRequired[list[object]]


class UploadDraftFileResult(TypedDict):
    """Успешный ответ WS ``local_mcp_upload_draft_file`` (данные с success=true)."""

    success: Literal[True]
    draftitemid: int
    filename: str
    filesize: int
    warnings: NotRequired[list[dict[str, object]]]


class DeleteEmptySectionsSection(TypedDict):
    """Запись секции, обработанной WS ``local_mcp_delete_empty_sections``."""

    section: int
    name: str


class DeleteEmptySectionsResult(TypedDict):
    """Успешный ответ WS ``local_mcp_delete_empty_sections`` (данные с success=true)."""

    success: Literal[True]
    courseid: int
    deletedcount: int
    sections: list[DeleteEmptySectionsSection]
    warnings: NotRequired[list[object]]


class UpdateModuleResult(TypedDict):
    """Успешный ответ WS ``local_mcp_update_module`` (данные с success=true)."""

    success: Literal[True]
    cmid: int
    action: str
    warnings: NotRequired[list[object]]


def build_client(
    settings: Settings | None = None,
    transport: httpx.BaseTransport | None = None,
    timeout: float = 60.0,
) -> MoodleClient:
    """Создать клиент; ``transport`` нужен только для мок-тестов."""
    return MoodleClient(settings=settings, transport=transport, timeout=timeout)


class MoodleClient:
    """Тонкая обёртка над REST WS Moodle (синхронный httpx.Client)."""

    def __init__(
        self,
        settings: Settings | None = None,
        transport: httpx.BaseTransport | None = None,
        timeout: float = 60.0,
    ) -> None:
        self._settings = settings or Settings()
        if transport is not None:
            self._client = httpx.Client(timeout=timeout, transport=transport)
        else:
            self._client = httpx.Client(timeout=timeout)

    def close(self) -> None:
        self._client.close()

    def __enter__(self) -> Self:
        return self

    def __exit__(self, *exc_info: object) -> None:
        self.close()

    @property
    def settings(self) -> Settings:
        return self._settings

    def import_quiz_xml(
        self,
        courseid: int,
        xmlcontent: str,
        categoryname: str = "",
    ) -> ImportResult:
        """Импортировать вопросы Moodle XML в банк вопросов курса.

        Args:
            courseid: ID курса-приёмника.
            xmlcontent: текст Moodle XML с корневым тегом ``<quiz>``.
            categoryname: необязательная категория внутри банка курса.

        Returns:
            Dict от WS: ``{success, imported, categoryid, questionids, warnings}``.

        Raises:
            MoodleConfigError: конфигурация неполная или URL без схемы/хоста.
            MoodleConnectionError: не удалось соединиться с Moodle / таймаут.
            MoodleHTTPError: HTTP-код вне 2xx (без разбора JSON).
            MoodleApiError: Moodle вернул ``exception``/``errorcode``, либо
                импорт завершился с ``success=false``.
        """
        payload = {
            "courseid": courseid,
            "xmlcontent": xmlcontent,
            "categoryname": categoryname,
        }
        return cast(
            ImportResult,
            self._post_ws(WS_FUNCTION, payload, failure_detail="Импорт вопросов не выполнен"),
        )

    def create_quiz(
        self,
        courseid: int,
        name: str,
        intro: str = "",
        section: int = 1,
        questionids: list[int] | None = None,
        maxgrade: float = 10.0,
    ) -> CreateQuizResult:
        """Создать тест (mod_quiz) в курсе и добавить к нему вопросы.

        Args:
            courseid: ID курса-приёмника.
            name: название теста.
            intro: необязательное описание (HTML).
            section: номер секции курса для размещения activity.
            questionids: список ID вопросов банка вопросов курса.
            maxgrade: максимальный балл теста.

        Returns:
            Dict от WS: ``{success, quizid, cmid, url, addedcount, warnings}``.

        Raises:
            MoodleConfigError: конфигурация неполная или URL без схемы/хоста.
            MoodleConnectionError: не удалось соединиться с Moodle / таймаут.
            MoodleHTTPError: HTTP-код вне 2xx (без разбора JSON).
            MoodleApiError: Moodle вернул ``exception``/``errorcode``, либо
                создание теста завершилось с ``success=false``.
        """
        # REST-сервис кодирует массив элементов формы индексным синтаксисом.
        payload: dict[str, object] = {
            "courseid": courseid,
            "name": name,
            "intro": intro,
            "section": section,
            "maxgrade": maxgrade,
        }
        for idx, qid in enumerate(questionids or []):
            payload[f"questionids[{idx}]"] = qid

        return cast(
            CreateQuizResult,
            self._post_ws(
                WS_FUNCTION_CREATE_QUIZ,
                payload,
                failure_detail="Создание теста не выполнено",
            ),
        )

    def get_course_structure(
        self, courseid: int, include_system: bool = False
    ) -> CourseStructureResult:
        """Прочитать метаданные курса и дерево секций с модулями.

        Args:
            courseid: ID курса.
            include_system: ``True`` — включить системные модули (например, ``qbank``).

        Returns:
            Dict от WS: ``{success, courseid, fullname, shortname, idnumber, sections, warnings}``.

        Raises:
            MoodleConfigError: конфигурация неполная или URL без схемы/хоста.
            MoodleConnectionError: не удалось соединиться с Moodle / таймаут.
            MoodleHTTPError: HTTP-код вне 2xx (без разбора JSON).
            MoodleApiError: Moodle вернул ``exception``/``errorcode``, либо
                чтение структуры курса завершилось с ``success=false``.
        """
        payload: dict[str, object] = {
            "courseid": courseid,
            "include_system": 1 if include_system else 0,
        }
        return cast(
            CourseStructureResult,
            self._post_ws(
                WS_FUNCTION_GET_STRUCTURE,
                payload,
                failure_detail="Чтение структуры курса не выполнено",
            ),
        )

    def get_module_content(
        self, courseid: int, cmids: list[int], raw_html: bool = False
    ) -> ModuleContentResult:
        """Прочитать очищенный контент выбранных модулей курса.

        Args:
            courseid: ID курса.
            cmids: список ID модулей (page, book, label, resource).
            raw_html: вернуть HTML-вёрстку (page/label/book) вместо Markdown;
                при ``True`` PHP отдаёт ``format='html'`` и сохраняет разметку
                (в т.ч. ``@@PLUGINFILE@@`` в ``img``/``a``).

        Returns:
            Dict от WS: ``{success, courseid, modules, warnings}``.

        Raises:
            MoodleConfigError: конфигурация неполная или URL без схемы/хоста.
            MoodleConnectionError: не удалось соединиться с Moodle / таймаут.
            MoodleHTTPError: HTTP-код вне 2xx (без разбора JSON).
            MoodleApiError: Moodle вернул ``exception``/``errorcode``, либо
                чтение материалов курса завершилось с ``success=false``.
        """
        payload: dict[str, object] = {"courseid": courseid, "raw_html": raw_html}
        for idx, cmid in enumerate(cmids):
            payload[f"cmids[{idx}]"] = cmid

        return cast(
            ModuleContentResult,
            self._post_ws(
                WS_FUNCTION_GET_CONTENT,
                payload,
                failure_detail="Чтение материалов курса не выполнено",
            ),
        )

    def find_courses(
        self,
        query: str = "",
        category_id: int = 0,
        offset: int = 0,
        limit: int = 50,
    ) -> FindCoursesResult:
        """Найти курсы по подстроке shortname/fullname.

        Args:
            query: фильтр по подстроке (без учёта регистра); пустая строка —
                без фильтра (вернуть все курсы, кроме курса сайта).
            category_id: ID категории для фильтрации; 0 — без фильтра.
            offset: смещение выдачи (количество пропускаемых записей; >= 0).
            limit: максимум записей в выдаче (на стороне WS ограничивается
                диапазоном 1..200).

        Returns:
            Dict от WS: ``{success, courses, total, has_more, warnings}``.

        Raises:
            MoodleConfigError: конфигурация неполная или URL без схемы/хоста.
            MoodleConnectionError: не удалось соединиться с Moodle / таймаут.
            MoodleHTTPError: HTTP-код вне 2xx (без разбора JSON).
            MoodleApiError: Moodle вернул ``exception``/``errorcode``, либо
                поиск курсов завершился с ``success=false``.
        """
        payload = {
            "query": query,
            "categoryid": category_id,
            "offset": offset,
            "limit": limit,
        }
        return cast(
            FindCoursesResult,
            self._post_ws(
                WS_FUNCTION_FIND_COURSES,
                payload,
                failure_detail="Поиск курсов не выполнен",
            ),
        )

    def find_or_create_category(self, name: str, parentname: str = "") -> FindCategoryResult:
        """Найти категорию по имени (опционально — у родителя) или создать её.

        Args:
            name: имя категории; при пустой строке Moodle вернёт ошибку
                ``categoryemptyname`` (валидация на стороне плагина).
            parentname: имя родительской категории (пустая строка — корень,
                категория уровня 0).

        Returns:
            Dict от WS: ``{success, categoryid, created, warnings}``.

        Raises:
            MoodleConfigError: конфигурация неполная или URL без схемы/хоста.
            MoodleConnectionError: не удалось соединиться с Moodle / таймаут.
            MoodleHTTPError: HTTP-код вне 2xx (без разбора JSON).
            MoodleApiError: Moodle вернул ``exception``/``errorcode``, либо
                поиск/создание категории завершилось с ``success=false``.
        """
        payload: dict[str, object] = {"name": name, "parentname": parentname}
        return cast(
            FindCategoryResult,
            self._post_ws(
                WS_FUNCTION_FIND_CATEGORY,
                payload,
                failure_detail="Поиск/создание категории не выполнено",
            ),
        )

    def ensure_course(
        self,
        shortname: str,
        fullname: str,
        categoryid: int,
        summary: str = "",
        visible: int = 0,
    ) -> EnsureCourseResult:
        """Гарантировать наличие курса (создать или обновить метаданные).

        Args:
            shortname: короткий идентификатор курса (должен быть уникальным).
            fullname: полное название курса.
            categoryid: ID категории-владельца курса.
            summary: описание курса в HTML.
            visible: видимость курса при создании (0 — скрыт); при обновлении
                существующего курса значение ``visible`` не меняется.

        Returns:
            Dict от WS: ``{success, courseid, created, visible, warnings}``.

        Raises:
            MoodleConfigError: конфигурация неполная или URL без схемы/хоста.
            MoodleConnectionError: не удалось соединиться с Moodle / таймаут.
            MoodleHTTPError: HTTP-код вне 2xx (без разбора JSON).
            MoodleApiError: Moodle вернул ``exception``/``errorcode``, либо
                создание/обновление курса завершилось с ``success=false``.
        """
        payload: dict[str, object] = {
            "shortname": shortname,
            "fullname": fullname,
            "categoryid": categoryid,
            "summary": summary,
            "visible": visible,
        }
        return cast(
            EnsureCourseResult,
            self._post_ws(
                WS_FUNCTION_ENSURE_COURSE,
                payload,
                failure_detail="Создание/обновление курса не выполнено",
            ),
        )

    def populate_course(
        self,
        courseid: int,
        sections: list[dict[str, object]],
        mode: Literal["replace", "append"] = "replace",
        allow_shrink: bool = False,
    ) -> PopulateCourseResult:
        """Наполнить курс секциями и модулями (label/page/book/quiz/resource/url).

        Args:
            courseid: ID курса-приёмника.
            sections: список словарей-секций в формате ``section_to_payload``;
                вложенные списки сериализуются индексным синтаксисом REST
                (``sections[{i}][modules][{j}][chapters][{k}][title]`` и т.д.).
            mode: ``replace`` — обновлять существующие модули целевых секций на месте
                (сохраняя ``cmid`` и ``instance``), удалять только те, которых нет в схеме;
                ``append`` — только добавлять.
            allow_shrink: ``True`` — разрешить замену quiz-модуля с меньшим числом
                вопросов, чем сейчас в тесте (иначе PHP-сторона отклоняет запрос
                ошибкой ``quizshrinkblocked``).

        Returns:
            Dict от WS: ``{success, courseid, sectionsprocessed, modulescreated,
            modulesupdated, modulesdeleted, modules[].action, warnings}``.

        Raises:
            MoodleConfigError: конфигурация неполная или URL без схемы/хоста.
            MoodleConnectionError: не удалось соединиться с Moodle / таймаут.
            MoodleHTTPError: HTTP-код вне 2xx (без разбора JSON).
            MoodleApiError: Moodle вернул ``exception``/``errorcode``, либо
                наполнение курса завершилось с ``success=false``.
        """
        # REST кодирует вложенные массивы индексным синтаксисом.
        payload: dict[str, object] = {
            "courseid": courseid,
            "mode": mode,
            "allow_shrink": allow_shrink,
        }
        for i, section in enumerate(sections):
            base_s = f"sections[{i}]"
            payload[f"{base_s}[sectionnum]"] = section.get("sectionnum", -1)
            payload[f"{base_s}[name]"] = section.get("name", "")
            # Отсутствующий/None summary не отправляем: PHP-сторона сохранит текущее значение
            # секции. Явная пустая строка "" уходит в payload и очищает summary (#63/#64).
            summary = section.get("summary")
            if summary is not None:
                payload[f"{base_s}[summary]"] = summary
            payload[f"{base_s}[visible]"] = section.get("visible", 1)
            modules = cast(list[dict[str, object]], section.get("modules") or [])
            for j, module in enumerate(modules):
                base_m = f"{base_s}[modules][{j}]"
                payload[f"{base_m}[modname]"] = module["modname"]
                payload[f"{base_m}[name]"] = module.get("name", "")
                # Quiz omit: missing intro/visible must not become write defaults on update.
                if module.get("modname") == "quiz":
                    if "intro" in module:
                        payload[f"{base_m}[intro]"] = module["intro"]
                    if "visible" in module:
                        payload[f"{base_m}[visible]"] = module["visible"]
                else:
                    payload[f"{base_m}[intro]"] = module.get("intro", "")
                    payload[f"{base_m}[visible]"] = module.get("visible", 1)
                payload[f"{base_m}[content]"] = module.get("content", "")
                payload[f"{base_m}[idnumber]"] = module.get("idnumber", "")
                # draftitemid/display актуальны только для resource: PHP читает поля
                # в ветке modname=resource (populate_course.php), остальные типы их игнорируют.
                if module.get("modname") == "resource":
                    payload[f"{base_m}[draftitemid]"] = module.get("draftitemid", 0)
                    payload[f"{base_m}[display]"] = module.get("display", 0)
                # externalurl/display актуальны только для url: PHP читает поля
                # в ветке modname=url (populate_course.php), остальные типы их игнорируют.
                if module.get("modname") == "url":
                    payload[f"{base_m}[externalurl]"] = module.get("externalurl", "")
                    payload[f"{base_m}[display]"] = module.get("display", 0)
                # maxgrade актуален только для quiz: PHP читает поле в ветке modname=quiz
                # (populate_course.php), для остальных типов модулей оно игнорируется.
                if module.get("modname") == "quiz" and "maxgrade" in module:
                    payload[f"{base_m}[maxgrade]"] = module["maxgrade"]
                # Поля задания (mod_assign): PHP читает их в ветке modname=assign
                # (populate_course.php), для остальных типов модулей игнорируются.
                if module.get("modname") == "assign":
                    payload[f"{base_m}[duedate]"] = module.get("duedate", 0)
                    payload[f"{base_m}[allowsubmissionsfromdate]"] = module.get(
                        "allowsubmissionsfromdate", 0
                    )
                    payload[f"{base_m}[grade]"] = module.get("grade", 100.0)
                    payload[f"{base_m}[submissiontypes]"] = module.get(
                        "submissiontypes", "onlinetext"
                    )
                chapters = cast(list[dict[str, object]], module.get("chapters") or [])
                for k, chapter in enumerate(chapters):
                    base_c = f"{base_m}[chapters][{k}]"
                    payload[f"{base_c}[title]"] = chapter["title"]
                    payload[f"{base_c}[content]"] = chapter.get("content", "")
                    payload[f"{base_c}[subchapter]"] = chapter.get("subchapter", 0)
                questionids = cast(list[int], module.get("questionids") or [])
                for k, qid in enumerate(questionids):
                    payload[f"{base_m}[questionids][{k}]"] = qid

        # Наполнение курса может занять продолжительное время (много модулей).
        return cast(
            PopulateCourseResult,
            self._post_ws(
                WS_FUNCTION_POPULATE_COURSE,
                payload,
                failure_detail="Наполнение курса не выполнено",
                timeout=TIMEOUT_UPLOAD,
            ),
        )

    def upload_draft_file(
        self, filename: str, content: bytes, draft_item_id: int = 0
    ) -> UploadDraftFileResult:
        """Загрузить файл в draft-зону пользователя (WS ``local_mcp_upload_draft_file``).

        Полученный ``draftitemid`` передаётся в ``populate_course`` для
        resource-модуля: ядро Moodle само перенесёт файл из draft в
        ``mod_resource``/``content``.

        Args:
            filename: имя файла с расширением (используется в ``file_save_draft_area_files``).
            content: бинарное содержимое файла (кодируется в base64 перед отправкой).
            draft_item_id: id существующей draft-зоны для перезаписи; 0 — создать новую.

        Returns:
            Dict от WS: ``{success, draftitemid, filename, filesize, warnings}``.

        Raises:
            MoodleApiError: файл больше 15 МБ (без сетевого вызова), либо Moodle
                вернул ``exception``/``errorcode``/``success=false``.
            MoodleConfigError: конфигурация неполная или URL без схемы/хоста.
            MoodleConnectionError: не удалось соединиться с Moodle / таймаут.
            MoodleHTTPError: HTTP-код вне 2xx (без разбора JSON).
        """
        if len(content) > MAX_DRAFT_FILE_SIZE:
            raise MoodleApiError(
                f"Файл '{filename}' больше 15 МБ ({len(content)} байт) — "
                "загрузка в черновик отменена до отправки в Moodle."
            )
        payload: dict[str, object] = {
            "filename": filename,
            "contentbase64": base64.b64encode(content).decode("ascii"),
            "draftitemid": draft_item_id,
        }
        return cast(
            UploadDraftFileResult,
            self._post_ws(
                WS_FUNCTION_UPLOAD_DRAFT_FILE,
                payload,
                failure_detail="Загрузка файла в черновик не выполнена",
                # Файл до 15 МБ уходит в теле POST-запроса — даём больше времени на передачу.
                timeout=TIMEOUT_UPLOAD,
            ),
        )

    def delete_empty_sections(
        self, courseid: int, dry_run: bool = False
    ) -> DeleteEmptySectionsResult:
        """Удалить пустые секции курса (WS ``local_mcp_delete_empty_sections``).

        Пустой секцией считается секция без модулей и без непустого summary;
        секция 0 (General) никогда не удаляется. Обход идёт по убыванию
        номера секции.

        Args:
            courseid: идентификатор курса.
            dry_run: если True — ничего не удалять, только вернуть список
                пустых секций-кандидатов.

        Returns:
            Dict от WS: ``{success, courseid, deletedcount,
            sections[{section, name}], warnings}``.

        Raises:
            MoodleConfigError: конфигурация неполная или URL без схемы/хоста.
            MoodleConnectionError: не удалось соединиться с Moodle / таймаут.
            MoodleHTTPError: HTTP-код вне 2xx (без разбора JSON).
            MoodleApiError: Moodle вернул ``exception``/``errorcode``, либо
                удаление завершилось с ``success=false``.
        """
        return cast(
            DeleteEmptySectionsResult,
            self._post_ws(
                WS_FUNCTION_DELETE_EMPTY_SECTIONS,
                {"courseid": courseid, "dryrun": dry_run},
                failure_detail="Удаление пустых секций не выполнено",
            ),
        )

    def update_module(self, cmid: int, payload: dict[str, object]) -> UpdateModuleResult:
        """Обновить один существующий модуль курса по cmid (WS ``local_mcp_update_module``).

        Args:
            cmid: id обновляемого модуля курса (course_modules.id).
            payload: плоские параметры обновления (name/intro/content/
                chapters[0][title]/externalurl/draftitemid/display/idnumber/visible);
                вложенные списки заранее сериализуются индексным синтаксисом REST.

        Returns:
            Dict от WS: ``{success, cmid, action, warnings}``.

        Raises:
            MoodleConfigError: конфигурация неполная или URL без схемы/хоста.
            MoodleConnectionError: не удалось соединиться с Moodle / таймаут.
            MoodleHTTPError: HTTP-код вне 2xx (без разбора JSON).
            MoodleApiError: Moodle вернул ``exception``/``errorcode``, либо
                обновление вернуло ``success=false`` (например ``updatemodnotfound``).
        """
        request_payload: dict[str, object] = {"cmid": cmid, **payload}
        return cast(
            UpdateModuleResult,
            self._post_ws(
                WS_FUNCTION_UPDATE_MODULE,
                request_payload,
                failure_detail="Обновление модуля не выполнено",
            ),
        )

    def _post_ws(
        self,
        wsfunction: str,
        payload: dict[str, object],
        *,
        failure_detail: str,
        timeout: float | None = None,
    ) -> dict[str, object]:
        """Отправить POST-запрос к Moodle REST WS и разобрать ответ.

        Общая обработка ошибок для всех WS-функций клиента: валидация
        конфигурации → POST → HTTP-check (redirect 3xx, 401/403/404/5xx
        диагностируются отдельно) → JSON-парсинг → exception/errorcode → success.

        Args:
            wsfunction: имя WS-функции (для ``wsfunction`` и сообщений об ошибках).
            payload: параметры запроса без ``wstoken``/``moodlewsrestformat``;
                значения ``bool`` рекурсивно приводятся к ``1``/``0``
                (Moodle ``PARAM_BOOL`` не принимает ``'true'``/``'false'``).
            failure_detail: префикс сообщения при ответе ``success=false``.
            timeout: необязательный таймаут запроса в секундах; если задан,
                переопределяет значение по умолчанию на уровне клиента.

        Returns:
            Распарсенный JSON-ответ WS (словарь с данными успеха).
        """
        settings = self._settings
        settings.validate_config()

        url = settings.moodle_url.rstrip("/") + "/webservice/rest/server.php"
        request_data: dict[str, object] = {
            "wstoken": settings.moodle_token,
            "wsfunction": wsfunction,
            "moodlewsrestformat": "json",
        }
        # bool → 1/0: Moodle PARAM_BOOL отклоняет строки 'true'/'false' от httpx.
        request_data.update({key: normalize_ws_bool(value) for key, value in payload.items()})

        try:
            response = self._client.post(
                url,
                data=request_data,
                timeout=timeout if timeout is not None else httpx.USE_CLIENT_DEFAULT,
            )
        except httpx.HTTPError as exc:
            raise MoodleConnectionError(
                f"Не удалось выполнить запрос к {url}: {exc.__class__.__name__}"
            ) from exc

        if response.status_code in (301, 302, 303, 307, 308):
            location = response.headers.get("Location", "")
            raise MoodleHTTPError(
                f"Moodle вернул HTTP {response.status_code} (Location: {location}) вместо JSON — "
                "MOODLE_URL не совпадает с $CFG->wwwroot; проверьте http/https, www и слэш.",
                status_code=response.status_code,
            )

        if response.status_code >= 400:
            snippet = _sanitize_error_body(response.text, token=settings.moodle_token)
            hint = ""
            if response.status_code == 401:
                hint = (
                    " Токен недействителен или истёк: проверьте MOODLE_TOKEN"
                    " и срок действия токена."
                )
            elif response.status_code == 403:
                hint = (
                    " Токен валиден, но доступ запрещён: проверьте capability"
                    " пользователя, $CFG->enablewebservices и ограничения по IP."
                )
                if not snippet.lstrip().startswith(("{", "[")):
                    hint += (
                        " Вероятно, $CFG->enablewebservices = 0: включите веб-сервисы,"
                        " разрешите протокол REST (webservice/rest:use)"
                        " и привяжите токен к сервису."
                    )
            elif response.status_code == 404:
                hint = (
                    " Эндпоинт не найден: проверьте MOODLE_URL"
                    " (сайт может не существовать или путь указан неверно)."
                )
            elif response.status_code >= 500:
                hint = " Ошибка сервера Moodle: проверьте логи Moodle."
            raise MoodleHTTPError(
                f"Moodle вернул HTTP {response.status_code} для {wsfunction}: {snippet}{hint}",
                status_code=response.status_code,
            )

        try:
            data = response.json()
        except ValueError as exc:
            # Тело 2xx-ответа без JSON тоже может содержать токен — маскируем до лога.
            snippet = _sanitize_error_body(response.text, limit=300, token=settings.moodle_token)
            raise MoodleApiError(f"Ответ Moodle не является JSON: {snippet}") from exc

        if isinstance(data, dict) and ("exception" in data or "errorcode" in data):
            errorcode = data.get("errorcode") or None
            # message содержит человекочитаемый текст moodle_exception (например, данные
            # lang-строки), тогда как exception — лишь имя PHP-класса. Предпочитаем message,
            # сохраняя exception как fallback для ответов без message.
            message = data.get("message") or data.get("exception") or "Неизвестная ошибка Moodle."
            raise MoodleApiError(
                f"Moodle API: {message}", errorcode=str(errorcode) if errorcode else None
            )

        if not isinstance(data, dict):
            snippet = _sanitize_error_body(str(data), limit=300, token=settings.moodle_token)
            raise MoodleApiError(f"Неожиданный формат ответа WS (не object): {snippet}")

        if not data.get("success"):
            warnings = data.get("warnings") or []
            raise _failure_from_warnings(warnings, failure_detail)

        return data
