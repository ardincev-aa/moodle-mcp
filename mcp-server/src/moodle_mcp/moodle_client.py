"""HTTP-клиент Moodle REST Web Service для импорта вопросов.

Использует WS-функцию ``local_mcp_import_xml`` локального плагина
``mcp`` (см. ``db/services.php``). Конфигурация берётся только из
окружения / файла ``.env`` через pydantic-settings; токены в коде не
захардкожены.

@package mcp-server
"""

from __future__ import annotations

from pathlib import Path
from typing import Literal, NotRequired, Self, TypedDict
from urllib.parse import urlparse

import httpx
from pydantic_settings import BaseSettings, SettingsConfigDict

WS_FUNCTION = "local_mcp_import_xml"
WS_FUNCTION_CREATE_QUIZ = "local_mcp_create_quiz"
WS_FUNCTION_GET_STRUCTURE = "local_mcp_get_course_structure"
WS_FUNCTION_GET_CONTENT = "local_mcp_get_module_content"

# Путь к .env разрешается от файла модуля (mcp-server/.env), а не от текущей
# рабочей директории — настройки находятся при запуске из любого места.
ENV_FILE = Path(__file__).resolve().parents[2] / ".env"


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
    """Moodl вернул HTTP-код вне диапазона 2xx."""

    def __init__(self, message: str, status_code: int) -> None:
        super().__init__(message)
        self.status_code = status_code


class Settings(BaseSettings):
    """Конфигурация из переменных окружения (и .env)."""

    model_config = SettingsConfigDict(env_file=ENV_FILE, env_file_encoding="utf-8", extra="ignore")

    moodle_url: str = ""  # например http://localhost:8080
    moodle_token: str = ""  # перманентный токен сервиса mcp
    moodle_service: str = "mcp"  # shortname сервиса (для справочных сообщений)

    lmstudio_url: str = "http://localhost:1234/v1"  # OpenAI-compatible endpoint LM Studio
    lmstudio_model: str = ""  # идентификатор загруженной модели в LM Studio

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
    visible: bool
    uservisible: bool
    supported: bool
    char_count_estimate: int


class Section(TypedDict):
    """Секция курса с метаданными входящих модулей."""

    sectionid: int
    section: int
    name: str
    summary: str
    visible: bool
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


def build_client(
    settings: Settings | None = None, transport: httpx.BaseTransport | None = None
) -> MoodleClient:
    """Создать клиент; ``transport`` нужен только для мок-тестов."""
    return MoodleClient(settings=settings, transport=transport)


class MoodleClient:
    """Тонкая обёртка над REST WS Moodle (синхронный httpx.Client)."""

    def __init__(
        self, settings: Settings | None = None, transport: httpx.BaseTransport | None = None
    ) -> None:
        self._settings = settings or Settings()
        kwargs: dict[str, object] = {"timeout": 60.0}
        if transport is not None:
            kwargs["transport"] = transport
        self._client = httpx.Client(**kwargs)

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
        return self._post_ws(WS_FUNCTION, payload, failure_detail="Импорт вопросов не выполнен")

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

        return self._post_ws(
            WS_FUNCTION_CREATE_QUIZ,
            payload,
            failure_detail="Создание теста не выполнено",
        )

    def get_course_structure(self, courseid: int) -> CourseStructureResult:
        """Прочитать метаданные курса и дерево секций с модулями.

        Args:
            courseid: ID курса.

        Returns:
            Dict от WS: ``{success, courseid, fullname, shortname, idnumber, sections, warnings}``.

        Raises:
            MoodleConfigError: конфигурация неполная или URL без схемы/хоста.
            MoodleConnectionError: не удалось соединиться с Moodle / таймаут.
            MoodleHTTPError: HTTP-код вне 2xx (без разбора JSON).
            MoodleApiError: Moodle вернул ``exception``/``errorcode``, либо
                чтение структуры курса завершилось с ``success=false``.
        """
        payload = {"courseid": courseid}
        return self._post_ws(
            WS_FUNCTION_GET_STRUCTURE,
            payload,
            failure_detail="Чтение структуры курса не выполнено",
        )

    def get_module_content(self, courseid: int, cmids: list[int]) -> ModuleContentResult:
        """Прочитать очищенный контент выбранных модулей курса.

        Args:
            courseid: ID курса.
            cmids: список ID модулей (page, book, label, resource).

        Returns:
            Dict от WS: ``{success, courseid, modules, warnings}``.

        Raises:
            MoodleConfigError: конфигурация неполная или URL без схемы/хоста.
            MoodleConnectionError: не удалось соединиться с Moodle / таймаут.
            MoodleHTTPError: HTTP-код вне 2xx (без разбора JSON).
            MoodleApiError: Moodle вернул ``exception``/``errorcode``, либо
                чтение материалов курса завершилось с ``success=false``.
        """
        payload: dict[str, object] = {"courseid": courseid}
        for idx, cmid in enumerate(cmids):
            payload[f"cmids[{idx}]"] = cmid

        return self._post_ws(
            WS_FUNCTION_GET_CONTENT,
            payload,
            failure_detail="Чтение материалов курса не выполнено",
        )

    def _post_ws(self, wsfunction: str, payload: dict[str, object], *, failure_detail: str) -> dict:
        """Отправить POST-запрос к Moodle REST WS и разобрать ответ.

        Общая обработка ошибок для всех WS-функций клиента: валидация
        конфигурации → POST → HTTP-check → JSON-парсинг → exception/errorcode
        → success.

        Args:
            wsfunction: имя WS-функции (для ``wsfunction`` и сообщений об ошибках).
            payload: параметры запроса без ``wstoken``/``moodlewsrestformat``.
            failure_detail: префикс сообщения при ответе ``success=false``.

        Returns:
            Распарсенный JSON-ответ WS (словарь с данными успеха).
        """
        settings = self._settings
        settings.validate_config()

        url = settings.moodle_url.rstrip("/") + "/webservice/rest/server.php"
        request_data = {
            "wstoken": settings.moodle_token,
            "wsfunction": wsfunction,
            "moodlewsrestformat": "json",
            **payload,
        }

        try:
            response = self._client.post(url, data=request_data)
        except httpx.HTTPError as exc:
            raise MoodleConnectionError(
                f"Не удалось выполнить запрос к {url}: {exc.__class__.__name__}"
            ) from exc

        if response.status_code >= 400:
            snippet = response.text[:300]
            raise MoodleHTTPError(
                f"Moodle вернул HTTP {response.status_code} для {wsfunction}: {snippet}",
                status_code=response.status_code,
            )

        try:
            data = response.json()
        except ValueError as exc:
            raise MoodleApiError(f"Ответ Moodle не является JSON: {response.text[:300]}") from exc

        if isinstance(data, dict) and ("exception" in data or "errorcode" in data):
            errorcode = data.get("errorcode") or None
            message = data.get("exception") or data.get("message") or "Неизвестная ошибка Moodle."
            raise MoodleApiError(
                f"Moodle API: {message}", errorcode=str(errorcode) if errorcode else None
            )

        if not isinstance(data, dict):
            raise MoodleApiError(f"Неожиданный формат ответа WS (не object): {str(data)[:300]}")

        if not data.get("success"):
            warnings = data.get("warnings") or []
            detail = "; ".join(str(w) for w in warnings[:5]) or "сервер не вернул success=true"
            raise MoodleApiError(f"{failure_detail}: {detail}")

        return data
