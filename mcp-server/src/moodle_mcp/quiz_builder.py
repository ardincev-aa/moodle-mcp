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


class QuizQuestionSpec(BaseModel):
    """Структурированное описание одного вопроса Moodle XML."""

    model_config = ConfigDict(extra="forbid")

    type: Literal["multichoice", "truefalse"] = Field(
        default="multichoice", description="Тип вопроса"
    )
    name: str = Field(
        default="", description=f"Заголовок; пусто — первые {NAME_PREVIEW_CHARS} символов текста"
    )
    questiontext: str = Field(min_length=1, description="Текст вопроса или утверждения")
    answers: list[QuizAnswerSpec] = Field(
        default_factory=list,
        description=(
            "Варианты multichoice (>= 2, ровно один correct); для truefalse не используется"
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
    correct_count = sum(1 for answer in spec.answers if answer.correct)
    if correct_count != 1:
        raise QuizBuildError(
            f"multichoice требует ровно один вариант с correct=true (получено {correct_count})"
        )

    lines: list[str] = [
        "    <single>true</single>",
        "    <shuffleanswers>false</shuffleanswers>",
        "    <answernumbering>abc</answernumbering>",
    ]
    for answer in spec.answers:
        text = answer.text.strip()
        if not text:
            raise QuizBuildError("текст варианта ответа не может быть пустым")
        fraction = "100" if answer.correct else "0"
        default_feedback = (
            CORRECT_FEEDBACK_DEFAULT if answer.correct else INCORRECT_FEEDBACK_DEFAULT
        )
        feedback = answer.feedback.strip() or default_feedback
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
    correct_feedback = spec.correct_feedback.strip() or CORRECT_FEEDBACK_DEFAULT
    wrong_feedback = spec.incorrect_feedback.strip() or INCORRECT_FEEDBACK_DEFAULT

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


def _render_question(spec: QuizQuestionSpec) -> list[str]:
    """Собирает один элемент ``<question>`` по структуре агента."""
    questiontext = spec.questiontext.strip()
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

