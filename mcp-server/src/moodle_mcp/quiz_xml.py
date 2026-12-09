"""Валидация Moodle XML (формат банка вопросов) перед импортом.

Минимальный набор проверок для корректного импорта через ``qformat_xml``:
корневой тег должен быть ``<quiz>``, документ должен быть well-formed,
и в нём должно быть хотя бы одно дерево вопросов вида ``<question type="...">``.

Безопасность парсинга обеспечивается stdlib ``xml.etree.ElementTree``,
который по умолчанию не разрешает внешние сущности (XXE не выполняются).

@package mcp-server
"""

from __future__ import annotations

import xml.etree.ElementTree as ET
from collections import Counter
from dataclasses import dataclass, field

QUIZ_ROOT_TAG = "quiz"

# В Moodle XML узел <question type="category"> — служебный маркер размещения в банке
# вопросов, а не сам вопрос. qformat_xml такие узлы не импортирует как вопросы,
# поэтому исключаем их из подсчёта и валидации содержимого.
CATEGORY_QUESTION_TYPE = "category"


class QuizXmlError(ValueError):
    """Ошибка разбора/валидации Moodle XML."""


@dataclass(frozen=True)
class QuizInfo:
    """Сводка по валидному документу Moodle XML.

    Attributes:
        question_count: количество элементов ``<question>``.
        types: счётчики значений атрибута ``type`` у вопросов (например,
            ``{'multichoice': 3, 'truefalse': 1}``).
    """

    question_count: int = 0
    types: Counter[str] = field(default_factory=Counter)


def validate_quiz_xml(xmlcontent: str) -> QuizInfo:
    """Проверить Moodle XML и вернуть сводку по вопросам.

    Args:
        xmlcontent: текст документа в формате Moodle XML (корень ``<quiz>``).

    Returns:
        Заполненный :class:`QuizInfo` с количеством вопросов и их типами.

    Raises:
        QuizXmlError: если XML битый, корневой тег не ``<quiz>``,
            либо в документе нет ни одного ``<question type="...">``.
    """
    if not xmlcontent or not xmlcontent.strip():
        raise QuizXmlError("Пустая строка XML: ожидался документ с корневым тегом <quiz>.")

    try:
        root = ET.fromstring(xmlcontent)
    except ET.ParseError as exc:  # битый синтаксис — невалидный вход.
        raise QuizXmlError(f"Битый XML (ParseError): {exc}") from exc

    tag = root.tag.removeprefix("{").split("}", 1)[-1] if root.tag.startswith("{") else root.tag
    if tag != QUIZ_ROOT_TAG:
        raise QuizXmlError(
            f"Некорректный корневой тег <{tag}>: для Moodle XML ожидался <{QUIZ_ROOT_TAG}>."
        )

    questions = [
        q for q in root.iter("question") if q.get("type", "").strip() != CATEGORY_QUESTION_TYPE
    ]
    if not questions:
        raise QuizXmlError(
            "В документе нет ни одного вопроса (<question>): нечего импортировать в банк вопросов."
        )

    types: Counter[str] = Counter()
    for question in questions:
        qtype = question.get("type", "").strip()
        if not qtype:
            raise QuizXmlError(
                "Элемент <question> без атрибута type: qformat_xml не сможет "
                "определить тип вопроса."
            )
        types[qtype] += 1

    return QuizInfo(question_count=len(questions), types=types)
