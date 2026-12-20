"""Детерминированная сборка Moodle XML из структурированных описаний вопросов.

Сервер не вызывает внешнюю LLM: содержание вопросов формирует агент-клиент,
а ``moodle-mcp`` только валидирует структуру и собирает корректный документ
``<quiz>`` для импорта через ``qformat_xml``. Доли (``fraction``) и feedback
выставляются по признаку ``correct``/``truefalse_answer``, поэтому инверсия
подписей вариантов структурно невозможна.

@package mcp-server
"""

from __future__ import annotations

import re
from collections.abc import Sequence
from typing import Literal

from pydantic import BaseModel, ConfigDict, Field, ValidationError

# Верхняя граница размера одного запроса (защита от раздутого контекста агента).
MAX_QUESTIONS_PER_REQUEST = 30

# Значения по умолчанию для полей вопроса Moodle XML.
DEFAULT_GRADE = "1.0000000"
DEFAULT_PENALTY = "0.3333333"

# Feedback по умолчанию: гарантирует непустые и непротиворечивые подписи вариантов.
CORRECT_FEEDBACK_DEFAULT = "Верно."
INCORRECT_FEEDBACK_DEFAULT = "Неверно."

# Длина авто-заголовка вопроса, если агент не передал ``name``.
NAME_PREVIEW_CHARS = 80

_TAG_PATTERN = re.compile(r"<[^>]+>")

# Разрешённые HTML-теги в текстах вопросов (формат html Moodle XML).
ALLOWED_HTML_TAGS: frozenset[str] = frozenset(
    {"b", "strong", "i", "em", "u", "code", "pre", "br", "p", "ul", "ol", "li", "sub", "sup"}
)

# Валидные HTML/XML-сущности: ``&`` внутри них не экранируется повторно.
_VALID_ENTITY_PATTERN = re.compile(r"&(?:amp|lt|gt|quot|apos|#\d+|#[xX][0-9a-fA-F]+);")

_ANGLE_BRACKET_PATTERN = re.compile(r"<[^>]*>")
# Только «голые» теги: атрибуты (onclick/style/href/...) не разрешены и экранируются вместе
# со скобками, иначе в банк вопросов Moodle попадал бы HTML с обработчиками событий.
_ALLOWED_OPENING_TAG_PATTERN = re.compile(r"<([a-zA-Z][a-zA-Z0-9]*)\s*/?>")
_ALLOWED_CLOSING_TAG_PATTERN = re.compile(r"</([a-zA-Z][a-zA-Z0-9]*)\s*>")


def _is_allowed_tag(raw: str) -> bool:
    """True, если ``raw`` — открывающий/закрывающий тег из ``ALLOWED_HTML_TAGS``."""
    for pattern in (_ALLOWED_OPENING_TAG_PATTERN, _ALLOWED_CLOSING_TAG_PATTERN):
        match = pattern.fullmatch(raw)
        if match and match.group(1).lower() in ALLOWED_HTML_TAGS:
            return True
    return False


def sanitize_html(text: str) -> str:
    """Экранирует «голые» ``&`` и теги вне ``ALLOWED_HTML_TAGS``.

    Открывающий/закрывающий тег из ``ALLOWED_HTML_TAGS`` остаётся реальным
    тегом только в «голом» виде (``<p>``, ``<b>``, ``<br/>``): тег с любыми
    атрибутами (``<p onclick="...">``, ``<b style=...>``) экранируется целиком.
    Любой другой ``<...>`` (включая плейсхолдеры вида ``<порт>``)
    заменяется на ``&lt;...&gt;``. Голый ``&`` (не входящий в валидную
    сущность) заменяется на ``&amp;``.

    Args:
        text: исходный текст вопроса/варианта/feedback.

    Returns:
        Текст, безопасный для вставки в CDATA Moodle XML.
    """
    # NUL bytes would collide with the entity placeholder sentinel below and are invalid in XML.
    text = text.replace("\x00", "")
    entities: list[str] = []

    def _protect(match: re.Match[str]) -> str:
        entities.append(match.group(0))
        return f"\x00{len(entities) - 1}\x00"

    result = _VALID_ENTITY_PATTERN.sub(_protect, text)
    result = result.replace("&", "&amp;")
    result = re.sub(r"\x00(\d+)\x00", lambda m: entities[int(m.group(1))], result)

    def _escape(match: re.Match[str]) -> str:
        raw = match.group(0)
        if _is_allowed_tag(raw):
            return raw
        return raw.replace("<", "&lt;").replace(">", "&gt;")

    return _ANGLE_BRACKET_PATTERN.sub(_escape, result)


class QuizBuildError(ValueError):
    """Ошибка сборки XML по переданной агентом структуре вопросов."""


class QuizAnswerSpec(BaseModel):
    """Вариант ответа вопроса ``multichoice``."""

    model_config = ConfigDict(extra="forbid")

    text: str = Field(min_length=1, description="Текст варианта ответа")
    correct: bool = Field(default=False, description="True — правильный вариант (ровно один)")
    feedback: str = Field(
        default="",
        description=(
            "Пояснение к варианту; пусто — 'Верно.' для правильного и 'Неверно.' для остальных"
        ),
    )


class ShortAnswerSpec(BaseModel):
    """Вариант ответа вопроса ``shortanswer``."""

    model_config = ConfigDict(extra="forbid")

    text: str = Field(min_length=1, description="Текст варианта ответа")
    fraction: int | float = Field(default=100, description="Доля (100 — правильный ответ)")
    feedback: str = Field(default="", description="Пояснение к варианту (необязательно)")


class QuizQuestionSpec(BaseModel):
    """Структурированное описание одного вопроса Moodle XML."""

    model_config = ConfigDict(extra="forbid")

    type: Literal["multichoice", "truefalse", "shortanswer"] = Field(
        default="multichoice", description="Тип вопроса"
    )
    usecase: bool = Field(
        default=False,
        description="Для shortanswer: False — регистронезависимый ответ, True — регистрозависимый",
    )
    name: str = Field(
        default="", description=f"Заголовок; пусто — первые {NAME_PREVIEW_CHARS} символов текста"
    )
    questiontext: str = Field(min_length=1, description="Текст вопроса или утверждения")
    answers: list[QuizAnswerSpec | ShortAnswerSpec | str] = Field(
        default_factory=list,
        description=(
            "Варианты multichoice (>= 2, ровно один correct); для shortanswer — "
            "список строк/ShortAnswerSpec (>= 1 с fraction=100); для truefalse не используется"
        ),
    )
    truefalse_answer: bool | None = Field(
        default=None, description="Для truefalse: True — утверждение верно, False — неверно"
    )
    correct_feedback: str = Field(
        default="", description="Для truefalse: feedback правильного варианта (пусто — 'Верно.')"
    )
    incorrect_feedback: str = Field(
        default="",
        description="Для truefalse: feedback неправильного варианта (пусто — 'Неверно.')",
    )


def _cdata(text: str) -> str:
    """Оборачивает текст в CDATA, безопасно разрывая последовательность ``]]>``."""
    # NUL is not allowed in XML 1.0; strip it before wrapping the text.
    text = text.replace("\x00", "")
    return "<![CDATA[" + text.replace("]]>", "]]]]><![CDATA[>") + "]]>"


def _question_name(questiontext: str) -> str:
    """Строит заголовок вопроса из текста: без тегов, в одну строку, с обрезкой."""
    plain = " ".join(_TAG_PATTERN.sub(" ", questiontext).split())
    if len(plain) <= NAME_PREVIEW_CHARS:
        return plain
    return plain[: NAME_PREVIEW_CHARS - 1].rstrip() + "…"


def _coerce(question: QuizQuestionSpec | dict[str, object]) -> QuizQuestionSpec:
    """Приводит dict/модель к :class:`QuizQuestionSpec` с понятной ошибкой."""
    try:
        return QuizQuestionSpec.model_validate(question)
    except ValidationError as exc:
        first = exc.errors()[0]
        location = ".".join(str(part) for part in first.get("loc", ())) or "вопрос"
        message = first.get("msg", "некорректное значение")
        raise QuizBuildError(f"поле '{location}': {message}") from exc


def _render_answers(spec: QuizQuestionSpec) -> list[str]:
    """Собирает блоки ``<answer>`` для multichoice с долями и feedback."""
    if len(spec.answers) < 2:
        raise QuizBuildError("multichoice требует минимум два варианта в answers")
    answers: list[QuizAnswerSpec] = []
    for answer in spec.answers:
        if not isinstance(answer, QuizAnswerSpec):
            raise QuizBuildError("вариант multichoice должен быть объектом QuizAnswerSpec")
        answers.append(answer)
    correct_count = sum(1 for answer in answers if answer.correct)
    if correct_count != 1:
        raise QuizBuildError(
            f"multichoice требует ровно один вариант с correct=true (получено {correct_count})"
        )

    lines: list[str] = [
        "    <single>true</single>",
        "    <shuffleanswers>false</shuffleanswers>",
        "    <answernumbering>abc</answernumbering>",
    ]
    for answer in answers:
        text = sanitize_html(answer.text.strip())
        if not text:
            raise QuizBuildError("текст варианта ответа не может быть пустым")
        fraction = "100" if answer.correct else "0"
        default_feedback = (
            CORRECT_FEEDBACK_DEFAULT if answer.correct else INCORRECT_FEEDBACK_DEFAULT
        )
        feedback = sanitize_html(answer.feedback.strip()) or default_feedback
        lines.extend(
            [
                f'    <answer fraction="{fraction}" format="html">',
                f"      <text>{_cdata(text)}</text>",
                f'      <feedback format="html"><text>{_cdata(feedback)}</text></feedback>',
                "    </answer>",
            ]
        )
    return lines


def _render_truefalse_answers(spec: QuizQuestionSpec) -> list[str]:
    """Собирает пару ``true``/``false``: fraction=100 всегда у верного варианта."""
    if spec.truefalse_answer is None:
        raise QuizBuildError("для truefalse укажите truefalse_answer (true или false)")
    if spec.answers:
        raise QuizBuildError("truefalse не принимает answers: используйте truefalse_answer")

    correct_text = "true" if spec.truefalse_answer else "false"
    wrong_text = "false" if spec.truefalse_answer else "true"
    correct_feedback = sanitize_html(spec.correct_feedback.strip()) or CORRECT_FEEDBACK_DEFAULT
    wrong_feedback = sanitize_html(spec.incorrect_feedback.strip()) or INCORRECT_FEEDBACK_DEFAULT

    return [
        '    <answer fraction="100" format="html">',
        f"      <text>{correct_text}</text>",
        f'      <feedback format="html"><text>{_cdata(correct_feedback)}</text></feedback>',
        "    </answer>",
        '    <answer fraction="0" format="html">',
        f"      <text>{wrong_text}</text>",
        f'      <feedback format="html"><text>{_cdata(wrong_feedback)}</text></feedback>',
        "    </answer>",
    ]


def _shortanswer_spec(answer: QuizAnswerSpec | ShortAnswerSpec | str) -> ShortAnswerSpec:
    """Приводит элемент ``answers`` shortanswer к :class:`ShortAnswerSpec`."""
    if isinstance(answer, str):
        return ShortAnswerSpec(text=answer, fraction=100)
    if isinstance(answer, ShortAnswerSpec):
        return answer
    if isinstance(answer, QuizAnswerSpec):
        return ShortAnswerSpec(
            text=answer.text,
            fraction=100 if answer.correct else 0,
            feedback=answer.feedback,
        )
    raise QuizBuildError("неподдерживаемый тип варианта ответа shortanswer")


def _render_shortanswer_answers(spec: QuizQuestionSpec) -> list[str]:
    """Собирает блоки ``<answer>`` для shortanswer с долями и feedback."""
    answers = [_shortanswer_spec(answer) for answer in spec.answers]
    if not answers:
        raise QuizBuildError("shortanswer требует минимум один вариант в answers")
    if not any(int(float(answer.fraction)) == 100 for answer in answers):
        raise QuizBuildError("shortanswer требует минимум один вариант с fraction=100")

    lines: list[str] = [f"    <usecase>{1 if spec.usecase else 0}</usecase>"]
    for answer in answers:
        text = sanitize_html(answer.text.strip())
        if not text:
            raise QuizBuildError("текст варианта ответа не может быть пустым")
        fraction = int(float(answer.fraction))
        feedback = sanitize_html(answer.feedback.strip())
        answer_lines = [
            f'    <answer fraction="{fraction}" format="html">',
            f"      <text>{_cdata(text)}</text>",
        ]
        if feedback:
            answer_lines.append(
                f'      <feedback format="html"><text>{_cdata(feedback)}</text></feedback>'
            )
        answer_lines.append("    </answer>")
        lines.extend(answer_lines)
    return lines


def _render_question(spec: QuizQuestionSpec) -> list[str]:
    """Собирает один элемент ``<question>`` по структуре агента."""
    questiontext = sanitize_html(spec.questiontext.strip())
    if not questiontext:
        raise QuizBuildError("questiontext не может быть пустым")
    name = spec.name.strip() or _question_name(questiontext)
    lines = [
        f'  <question type="{spec.type}">',
        f"    <name><text>{_cdata(name)}</text></name>",
        f'    <questiontext format="html"><text>{_cdata(questiontext)}</text></questiontext>',
        f"    <defaultgrade>{DEFAULT_GRADE}</defaultgrade>",
        f"    <penalty>{DEFAULT_PENALTY}</penalty>",
        "    <hidden>0</hidden>",
    ]
    if spec.type == "truefalse":
        lines.extend(_render_truefalse_answers(spec))
    elif spec.type == "shortanswer":
        lines.extend(_render_shortanswer_answers(spec))
    else:
        lines.extend(_render_answers(spec))
    lines.append("  </question>")
    return lines


def build_quiz_xml(questions: Sequence[QuizQuestionSpec | dict[str, object]]) -> str:
    """Собирает документ Moodle XML из структурированных описаний вопросов.

    Args:
        questions: описания вопросов (модели или dict в формате ``QuizQuestionSpec``).

    Returns:
        Строка документа с корневым тегом ``<quiz>``.

    Raises:
        QuizBuildError: если список пуст, превышен лимит или описание вопроса некорректно.
    """
    if not questions:
        raise QuizBuildError("нужен хотя бы один вопрос в questions")
    if len(questions) > MAX_QUESTIONS_PER_REQUEST:
        raise QuizBuildError(
            f"слишком много вопросов: {len(questions)} > {MAX_QUESTIONS_PER_REQUEST}"
        )

    lines = ["<quiz>"]
    for question in questions:
        lines.extend(_render_question(_coerce(question)))
    lines.append("</quiz>")
    return "\n".join(lines)
