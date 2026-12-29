"""CourseSchema: Pydantic-модели структуры курса и конвертер Markdown -> HTML.

Подготовка данных для WS ``local_mcp_populate_course`` (PHP, Moodle 5.3):
тексты секций/модулей/глав приходят в схеме как Markdown и сериализуются
в очищенный HTML перед отправкой на сервер.
"""

from __future__ import annotations

import re
import textwrap
from typing import Annotated, Literal, Union
from urllib.parse import urlparse

import markdown
import nh3
from pydantic import BaseModel, Field, field_validator, model_validator

# Whitelist тегов/атрибутов для nh3: только то, что Moodle отображает корректно.
ALLOWED_TAGS = {
    "p",
    "br",
    "strong",
    "em",
    "b",
    "i",
    "ul",
    "ol",
    "li",
    "h1",
    "h2",
    "h3",
    "h4",
    "h5",
    "h6",
    "a",
    "code",
    "pre",
    "blockquote",
    "table",
    "thead",
    "tbody",
    "tr",
    "th",
    "td",
    "hr",
    "img",
    "div",
    "span",
    "figure",
    "figcaption",
    "sup",
    "sub",
    "s",
    "u",
    "small",
    "mark",
    "dl",
    "dt",
    "dd",
    "kbd",
    "samp",
}
ALLOWED_ATTRS: dict[str, set[str]] = {
    "img": {"src", "alt", "title", "width", "height", "class", "id", "loading"},
    "a": {"href", "title", "target", "class"},
    "div": {"class", "id"},
    "span": {"class", "id"},
    "figure": {"class", "id"},
    "figcaption": {"class", "id"},
    "table": {"class"},
    "th": {"scope", "colspan", "rowspan", "class"},
    "td": {"colspan", "rowspan", "class"},
}
# nh3 сам навешивает rel="noopener noreferrer" на <a> (link_rel по умолчанию);
# явный 'rel' в whitelist конфликтует с этим (ValueError) — поэтому 'rel' здесь нет.
ContentFormat = Literal["markdown", "html"]


def _normalize_markdown(md: str) -> str:
    """Нормализует Markdown, скопированный из Wiki.js (ведущие табуляции/¶).

    Внутри явных fenced-блоков (```` ``` ````) строки не трогаются, чтобы
    не разрушить отступы кода.
    """
    if not md.strip():
        return md

    text = textwrap.dedent(md)
    lines: list[str] = []
    in_fence = False
    for line in text.split("\n"):
        if line.lstrip().startswith("```"):
            in_fence = not in_fence
            lines.append(line)
            continue
        if in_fence:
            lines.append(line)
            continue
        line = re.sub(r"^\t+(?=[*\-+#]|\d+\.)", "", line)
        line = re.sub(r"\s*¶\s*$", "", line)
        lines.append(line)
    return "\n".join(lines)


def markdown_to_html(md: str) -> str:
    """Конвертирует Markdown в HTML с последующей очисткой через nh3."""
    normalized = _normalize_markdown(md)
    html = markdown.markdown(normalized, extensions=["extra", "sane_lists"])
    return nh3.clean(html, tags=ALLOWED_TAGS, attributes=ALLOWED_ATTRS)


def sanitize_html_fragment(text: str) -> str:
    """Очищает HTML-фрагмент по whitelist тегов/атрибутов (без Markdown-парсинга)."""
    return nh3.clean(text, tags=ALLOWED_TAGS, attributes=ALLOWED_ATTRS)


def render_content(text: str, content_format: ContentFormat = "markdown") -> str:
    """Рендерит текст контента модуля/главы с учётом формата.

    @param text исходный текст (Markdown или HTML);
    @param content_format 'markdown' — конвертация Markdown->HTML с очисткой;
        'html' — только очистка HTML-фрагмента (разметка сохраняется);
    @return очищенный HTML.
    """
    if content_format == "html":
        return sanitize_html_fragment(text)
    return markdown_to_html(text)


class BookChapterSchema(BaseModel):
    """Глава книги (book chapter)."""

    title: str
    content: str = ""
    subchapter: int = Field(0, ge=0, le=1)
    content_format: ContentFormat = "markdown"


class LabelModule(BaseModel):
    """Модуль-метка (label): только текст-приветствие в секции."""

    type: Literal["label"]
    content: str = ""
    visible: int = Field(1, ge=0, le=1)
    idnumber: str | None = Field(default=None, max_length=100)
    content_format: ContentFormat = "markdown"


class PageModule(BaseModel):
    """Модуль-страница (page)."""

    type: Literal["page"]
    name: str
    intro: str = ""
    content: str = ""
    visible: int = Field(1, ge=0, le=1)
    idnumber: str | None = Field(default=None, max_length=100)
    content_format: ContentFormat = "markdown"


class BookModule(BaseModel):
    """Книга (book) с главами."""

    type: Literal["book"]
    name: str
    intro: str = ""
    chapters: list[BookChapterSchema] = Field(default_factory=list)
    visible: int = Field(1, ge=0, le=1)
    idnumber: str | None = Field(default=None, max_length=100)


class ResourceModule(BaseModel):
    """Файловый ресурс (resource) с путём к локальному файлу.

    Файл загружается в draft-зону отдельным вызовом WS
    ``local_mcp_upload_draft_file`` (Шаг 6/7); ``draftitemid`` подставляется
    в payload на стороне сервера.
    """

    type: Literal["resource"]
    name: str = Field(min_length=1)
    intro: str = ""
    file_path: str
    display: int = Field(default=0, ge=0, le=6)
    visible: int = Field(1, ge=0, le=1)
    idnumber: str | None = Field(default=None, max_length=100)


class UrlModule(BaseModel):
    """Внешняя ссылка (url) с проверкой схемы http/https."""

    type: Literal["url"]
    name: str
    intro: str = ""
    externalurl: str = Field(min_length=1)
    display: int = Field(default=0, ge=0, le=6)
    visible: int = Field(1, ge=0, le=1)
    idnumber: str | None = Field(default=None, max_length=100)

    @field_validator("externalurl")
    @classmethod
    def validate_external_url(cls, value: str) -> str:
        """Проверяет, что externalurl — http/https-ссылка с непустым hostname."""
        parsed = urlparse(value.strip())
        if parsed.scheme not in ("http", "https") or not parsed.hostname:
            raise ValueError("externalurl must be a valid http(s) URL")
        return value.strip()


class QuizModule(BaseModel):
    """Тест (quiz) с вопросами из Bank или inline-Moodle XML."""

    type: Literal["quiz"]
    name: str
    intro: str = ""
    question_ids: list[int] = Field(default_factory=list)
    xmlcontent: str = ""
    maxgrade: float = Field(10.0, gt=0)
    visible: int = Field(1, ge=0, le=1)
    idnumber: str | None = Field(default=None, max_length=100)

    @model_validator(mode="after")
    def check_question_source(self) -> QuizModule:
        """Запрещено задавать оба источника вопросов одновременно.

        Пустые оба поля допустимы: инструмент ``build_or_update_course``
        (Шаг 7) в этом случае возвращает предупреждение, а не ошибку валидации.
        """
        if self.question_ids and self.xmlcontent.strip():
            raise ValueError("quiz module accepts either 'question_ids' or 'xmlcontent', not both")
        return self


class AssignModule(BaseModel):
    """Задание (assign) с типом сдачи и максимальным баллом."""

    type: Literal["assign"]
    name: str = Field(min_length=1)
    intro: str = ""
    idnumber: str | None = Field(default=None, max_length=100)
    duedate: int | None = Field(default=None, ge=0)
    allowsubmissionsfromdate: int = Field(0, ge=0)
    grade: float = Field(
        100.0,
        gt=0,
        description=(
            "Максимальный балл; на стороне Moodle округляется до целого "
            "(колонка assign.grade — bigint)"
        ),
    )
    submissiontypes: Literal["onlinetext", "file", "onlinetext,file"] = "onlinetext"
    visible: int = Field(1, ge=0, le=1)


CourseModule = Annotated[
    Union[LabelModule, PageModule, BookModule, ResourceModule, UrlModule, QuizModule, AssignModule],  # noqa: UP007 (3.11+: Union допустим)
    Field(discriminator="type"),
]


class CourseSectionSchema(BaseModel):
    """Секция курса с модулями."""

    sectionnum: int = Field(default=-1, ge=-1, le=200)
    name: str = ""
    summary: str = ""
    visible: int = Field(1, ge=0, le=1)
    modules: list[CourseModule] = Field(default_factory=list)


class CourseSchema(BaseModel):
    """Полная схема курса для создания/наполнения."""

    shortname: str = Field(min_length=1)
    fullname: str = Field(min_length=1)
    summary: str = ""
    sections: list[CourseSectionSchema] = Field(default_factory=list)
    remove_empty_sections: bool = False

    @field_validator("shortname", "fullname")
    @classmethod
    def strip_required_text(cls, value: str) -> str:
        """Убирает обрамляющие пробелы и отклоняет пустые значения."""
        stripped = value.strip()
        if not stripped:
            raise ValueError("must not be empty")
        return stripped

    @model_validator(mode="after")
    def check_unique_idnumbers(self) -> CourseSchema:
        """Отклоняет дубли непустых idnumber между модулями курса (#58).

        Путь A защиты от дублей ``idnumber`` для MCP ``build_or_update_course``:
        валидатор срабатывает до сетевых вызовов (ValidationError → ToolFailure).
        ``None`` и пустые/пробельные значения дублями не считаются.
        """
        seen: set[str] = set()
        for section in self.sections:
            for module in section.modules:
                idnumber = (module.idnumber or "").strip()
                if not idnumber:
                    continue
                if idnumber in seen:
                    raise ValueError(f"duplicate idnumber '{idnumber}'")
                seen.add(idnumber)
        return self


def course_summary_html(schema: CourseSchema) -> str:
    """Markdown summary курса -> очищенный HTML."""
    return markdown_to_html(schema.summary)


def section_to_payload(section: CourseSectionSchema) -> dict[str, object]:
    """Сериализация секции в payload WS ``local_mcp_populate_course``.

    Тексты (summary/intro/content/главы) конвертируются из Markdown в HTML.
    quiz-модуль отдаёт ``questionids`` / ``xmlcontent`` как есть — xmlcontent
    импортируется отдельно на Шаге 7 до вызова populate_course.
    """
    modules: list[dict[str, object]] = []
    for module in section.modules:
        if isinstance(module, LabelModule):
            text = render_content(module.content, module.content_format)
            name = _label_name(text)
            modules.append(
                {
                    "modname": "label",
                    "name": name,
                    "intro": text,
                    "content": text,
                    "visible": int(module.visible),
                    "idnumber": module.idnumber or "",
                }
            )
        elif isinstance(module, PageModule):
            modules.append(
                {
                    "modname": "page",
                    "name": module.name,
                    "intro": markdown_to_html(module.intro),
                    "content": render_content(module.content, module.content_format),
                    "visible": int(module.visible),
                    "idnumber": module.idnumber or "",
                }
            )
        elif isinstance(module, BookModule):
            chapters = [
                {
                    "title": ch.title,
                    "content": render_content(ch.content, ch.content_format),
                    "subchapter": int(ch.subchapter),
                }
                for ch in module.chapters
            ]
            modules.append(
                {
                    "modname": "book",
                    "name": module.name,
                    "intro": markdown_to_html(module.intro),
                    "content": "",
                    "visible": int(module.visible),
                    "idnumber": module.idnumber or "",
                    "chapters": chapters,
                }
            )
        elif isinstance(module, ResourceModule):
            modules.append(
                {
                    "modname": "resource",
                    "name": module.name,
                    "intro": markdown_to_html(module.intro),
                    "content": "",
                    "visible": int(module.visible),
                    "idnumber": module.idnumber or "",
                    "draftitemid": 0,
                    "display": int(module.display),
                }
            )
        elif isinstance(module, UrlModule):
            modules.append(
                {
                    "modname": "url",
                    "name": module.name,
                    "intro": markdown_to_html(module.intro),
                    "content": "",
                    "visible": int(module.visible),
                    "idnumber": module.idnumber or "",
                    "externalurl": module.externalurl,
                    "display": int(module.display),
                }
            )
        elif isinstance(module, QuizModule):
            quizpayload: dict[str, object] = {
                "modname": "quiz",
                "name": module.name,
                "content": "",
                "idnumber": module.idnumber or "",
                "questionids": list(module.question_ids),
            }
            # Omit unset fields so PHP keeps stored intro/visible/maxgrade on update.
            # Create path still applies PHP defaults when the keys are absent.
            if "intro" in module.model_fields_set:
                quizpayload["intro"] = markdown_to_html(module.intro)
            if "visible" in module.model_fields_set:
                quizpayload["visible"] = int(module.visible)
            if "maxgrade" in module.model_fields_set:
                quizpayload["maxgrade"] = float(module.maxgrade)
            modules.append(quizpayload)
        elif isinstance(module, AssignModule):
            modules.append(
                {
                    "modname": "assign",
                    "name": module.name,
                    "intro": markdown_to_html(module.intro),
                    "content": "",
                    "visible": int(module.visible),
                    "idnumber": module.idnumber or "",
                    "duedate": int(module.duedate or 0),
                    "allowsubmissionsfromdate": int(module.allowsubmissionsfromdate),
                    "grade": float(module.grade),
                    "submissiontypes": module.submissiontypes,
                }
            )
        else:  # pragma: no cover — защита исчерпывающего union на этапе валидации.
            raise ValueError(f"unsupported module type: {module}")

    return {
        "sectionnum": section.sectionnum,
        "name": section.name,
        "summary": markdown_to_html(section.summary),
        "visible": int(section.visible),
        "modules": modules,
    }


def _label_name(text: str) -> str:
    """Название метки по её тексту (без тегов), как в PHP-плагине."""
    stripped = nh3.clean(text, tags=set(), attributes={}).strip()
    return stripped or "Label"
