"""Валидация Moodle XML (формат банка вопросов) перед импортом.

Минимальный набор проверок для корректного импорта через ``qformat_xml``:
корневой тег должен быть ``<quiz>``, документ должен быть well-formed,
и в нём должно быть хотя бы одно дерево вопросов вида ``<question type="...">``.

Безопасность парсинга обеспечивается stdlib ``xml.etree.ElementTree``,
который по умолчанию не разрешает внешние сущности (XXE не выполняются).

@package mcp-server
"""

from __future__ import annotations

import re
import xml.etree.ElementTree as ET
from collections import Counter
from dataclasses import dataclass, field

from moodle_mcp.quiz_builder import ALLOWED_HTML_TAGS

QUIZ_ROOT_TAG = "quiz"

# В Moodle XML узел <question type="category"> — служебный маркер размещения в банке
# вопросов, а не сам вопрос. qformat_xml такие узлы не импортирует как вопросы,
# поэтому исключаем их из подсчёта и валидации содержимого.
CATEGORY_QUESTION_TYPE = "category"

# Тип вопроса «верно/неверно»: для него проверяется связка fraction <-> feedback.
TRUEFALSE_TYPE = "truefalse"

# Доли (fraction) вариантов truefalse в Moodle XML.
TRUEFALSE_CORRECT_FRACTION = 100.0
TRUEFALSE_WRONG_FRACTION = 0.0

# Тип вопроса «краткий ответ»: проверяется <usecase> и правильный вариант.
SHORTANSWER_TYPE = "shortanswer"
SHORTANSWER_CORRECT_FRACTION = 100.0

# Тексты вариантов truefalse, которые Moodle распознаёт как «верно/неверно».
# Иной текст (например, локализованный «Да»/«Нет») не блокирует импорт, но
# Moodle угадывает правильный ответ по порядку, а не по fraction.
TRUEFALSE_ANSWER_TEXTS = frozenset({"true", "false"})

# Иероглифы CJK (хирагана/катакана, CJK Ext-A, CJK Unified, совместимые, хангыль).
_CJK_PATTERN = re.compile(
    r"[\u3005-\u3007\u3040-\u30ff\u3400-\u4dbf\u4e00-\u9fff\uac00-\ud7af\uf900-\ufaff]"
)
_CYRILLIC_PATTERN = re.compile(r"[\u0400-\u04ff]")
_LATIN_PATTERN = re.compile(r"[A-Za-z]")
_TOKEN_PATTERN = re.compile(r"[^\W\d_]+", re.UNICODE)
_HTML_TAG_PATTERN = re.compile(r"<[^>]+>")

# Имя тега из «сырого» ``<...>`` в тексте вопроса (для предупреждения о неэкранированных
# скобках). Имя может быть кириллическим плейсхолдером вроде ``<порт>`` — берём любую букву.
_RAW_TAG_NAME_PATTERN = re.compile(r"<\s*/?\s*([^\W\d_][\w-]*)")

# Признаки инвертированного feedback: подпись противоречит выбранному варианту.
_NEGATIVE_FEEDBACK = re.compile(
    r"^(неверн|неправильн|не\s+верн|ложн|ложь|false|incorrect|not\s+true)", re.IGNORECASE
)
_AFFIRMATIVE_FEEDBACK = re.compile(r"^(верн|правильн|истин|true|correct)", re.IGNORECASE)


class QuizXmlError(ValueError):
    """Ошибка разбора/валидации Moodle XML."""


@dataclass(frozen=True)
class QuizInfo:
    """Сводка по валидному документу Moodle XML.

    Attributes:
        question_count: количество элементов ``<question>``.
        types: счётчики значений атрибута ``type`` у вопросов (например,
            ``{'multichoice': 3, 'truefalse': 1}``).
        warnings: некритичные замечания (пустой feedback у truefalse, смешение
            кириллицы и латиницы внутри слова) — документ импортировать можно,
            но стоит показать их агенту.
    """

    question_count: int = 0
    types: Counter[str] = field(default_factory=Counter)
    warnings: tuple[str, ...] = ()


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

    _assert_quiz_document_structure(root)

    questions = [
        q
        for q in root
        if _is_acceptable_structure_tag(q, "question")
        and q.get("type", "").strip() != CATEGORY_QUESTION_TYPE
    ]
    if not questions:
        raise QuizXmlError(
            "В документе нет ни одного вопроса (<question>): нечего импортировать в банк вопросов."
        )

    types: Counter[str] = Counter()
    warnings: list[str] = []
    for question in questions:
        qtype = question.get("type", "").strip()
        if not qtype:
            raise QuizXmlError(
                "Элемент <question> без атрибута type: qformat_xml не сможет "
                "определить тип вопроса."
            )
        types[qtype] += 1
        # Некритично: неэкранированные угловые скобки вне разрешённых HTML-тегов
        # (Moodle вырежет их при импорте; санитайзер Шага 1 такого не допускает).
        _check_unescaped_tags(question, warnings)
        # Языковая проверка: в одном тексте не должно быть CJK вместе с
        # кириллицей/латиницей (дефект «иероглифы в русском вопросе»).
        _check_text_scripts(question, warnings)
        if qtype == TRUEFALSE_TYPE:
            # Семантика truefalse: fraction=100 обязан иметь подтверждающий feedback.
            _check_truefalse_feedback(question, warnings)
        if qtype == SHORTANSWER_TYPE:
            _check_shortanswer(question, warnings)

    return QuizInfo(question_count=len(questions), types=types, warnings=tuple(warnings))


def _plain_text(element: ET.Element | None) -> str:
    """Возвращает весь текст элемента (включая вложенные узлы) без внешних пробелов."""
    if element is None:
        return ""
    return "".join(element.itertext()).strip()


def _answer_fraction(answer: ET.Element) -> float | None:
    """Читает долю (``fraction``) варианта ответа; нечисловое значение — ``None``."""
    raw = (answer.get("fraction") or "").strip()
    if not raw:
        return None
    try:
        return float(raw)
    except ValueError:
        return None


def _answer_feedback(answer: ET.Element) -> str:
    """Возвращает текст ``<feedback>`` варианта ответа (пустая строка, если узла нет)."""
    return _plain_text(answer.find("feedback"))


def _feedback_head(feedback: str) -> str:
    """Нормализует подпись варианта: без HTML-тегов, лишних пробелов и переводов строк.

    Подписи в Moodle XML часто обёрнуты в ``<p>...</p>``; начало текста нужно
    проверять уже после снятия разметки, иначе регэкспы с ``^`` не срабатывают.
    """
    return " ".join(_HTML_TAG_PATTERN.sub(" ", feedback).split())


def _question_label(question: ET.Element) -> str:
    """Человекочитаемая метка вопроса для текстов ошибок и предупреждений."""
    return _plain_text(question.find("name")) or "<без названия>"


def _check_truefalse_feedback(question: ET.Element, warnings: list[str]) -> None:
    """Проверяет, что feedback вариантов truefalse не противоречит их долям.

    Args:
        question: элемент ``<question type="truefalse">``;
        warnings: накопитель некритичных замечаний (пустой feedback).

    Raises:
        QuizXmlError: если пара fraction=100/0 нарушена или feedback инвертирован.
    """
    label = _question_label(question)
    answers = question.findall("answer")
    correct = [a for a in answers if _answer_fraction(a) == TRUEFALSE_CORRECT_FRACTION]
    wrong = [a for a in answers if _answer_fraction(a) == TRUEFALSE_WRONG_FRACTION]
    if len(correct) != 1 or len(wrong) != 1:
        raise QuizXmlError(
            f"Вопрос truefalse '{label}' должен содержать ровно два варианта с "
            f'fraction="100" и fraction="0" (найдено {len(correct)} и {len(wrong)}).'
        )

    correct_feedback = _answer_feedback(correct[0])
    wrong_feedback = _answer_feedback(wrong[0])
    correct_head = _feedback_head(correct_feedback)
    wrong_head = _feedback_head(wrong_feedback)

    if correct_head and _NEGATIVE_FEEDBACK.match(correct_head):
        raise QuizXmlError(
            f"Вопрос truefalse '{label}': у правильного варианта (fraction=\"100\") "
            f"feedback '{correct_head[:80]}' противоречит ответу (обратная связь «неверно»)."
        )
    if wrong_head and _AFFIRMATIVE_FEEDBACK.match(wrong_head):
        raise QuizXmlError(
            f"Вопрос truefalse '{label}': у неправильного варианта (fraction=\"0\") "
            f"feedback '{wrong_head[:80]}' подтверждает неверный ответ."
        )
    if not correct_feedback and wrong_feedback:
        raise QuizXmlError(
            f"Вопрос truefalse '{label}': feedback задан только у неправильного варианта — "
            'у правильного (fraction="100") он пуст, подписи вариантов перепутаны.'
        )
    if not correct_feedback and not wrong_feedback:
        warnings.append(f"вопрос truefalse '{label}': у обоих вариантов пустой feedback")
    elif not wrong_feedback:
        warnings.append(f"вопрос truefalse '{label}': у неправильного варианта пустой feedback")

    # Тексты вариантов должны быть ровно 'true'/'false': иначе Moodle угадывает
    # правильный ответ по порядку, а не по fraction (импорт сторонних XML не блокируем).
    for answer in (correct[0], wrong[0]):
        answer_text = _plain_text(answer.find("text")).strip().lower()
        if answer_text not in TRUEFALSE_ANSWER_TEXTS:
            warnings.append(
                f"Вопрос truefalse '{label}': тексты ответов должны быть ровно "
                f"'true'/'false' (найдено '{answer_text}'), иначе Moodle угадывает "
                "правильный ответ по порядку, а не по fraction"
            )


def _check_shortanswer(question: ET.Element, warnings: list[str]) -> None:
    """Проверяет структуру вопроса shortanswer: ``<usecase>`` и правильный вариант.

    Args:
        question: элемент ``<question type="shortanswer">``;
        warnings: накопитель некритичных замечаний (пустой feedback вариантов).

    Raises:
        QuizXmlError: если ``<usecase>`` отсутствует или не 0/1, либо нет ни
            одного варианта с ``fraction="100"`` и непустым ``<text>``.
    """
    label = _question_label(question)
    usecase = _plain_text(question.find("usecase"))
    if usecase not in {"0", "1"}:
        raise QuizXmlError(
            f"Вопрос shortanswer '{label}': требуется <usecase> со значением 0 или 1 "
            f"(найдено '{usecase}')."
        )
    correct = [
        answer
        for answer in question.findall("answer")
        if _answer_fraction(answer) == SHORTANSWER_CORRECT_FRACTION
        and _plain_text(answer.find("text")).strip()
    ]
    if not correct:
        raise QuizXmlError(
            f"Вопрос shortanswer '{label}': нужен хотя бы один вариант "
            'с fraction="100" и непустым <text>.'
        )
    # Некритично (#60): пустой <feedback> у варианта — студент не получит
    # пояснения при разборе ответа; документ импортировать можно.
    for answer in question.findall("answer"):
        if not _answer_feedback(answer):
            text = _plain_text(answer.find("text"))[:40]
            warnings.append(
                f"вопрос shortanswer '{label}': у варианта ответа '{text}' пустой feedback"
            )


def _is_acceptable_structure_tag(element: ET.Element, expected: str) -> bool:
    """Тег без namespace/префикса; локальное имя совпадает с ``expected`` (регистр значим)."""
    tag = element.tag
    return isinstance(tag, str) and tag == expected


def _is_question_like_tag(tag: str) -> bool:
    """Узел похож на ``<question>`` с учётом namespace или префикса (для отказа структуры)."""
    if tag == "question":
        return True
    if tag.startswith("{"):
        return tag.rsplit("}", 1)[-1] == "question"
    if ":" in tag:
        return tag.split(":", 1)[-1] == "question"
    return False


def _tag_for_error_message(tag: str) -> str:
    """Краткая подпись тега для текста ошибки (без скобок)."""
    if tag.startswith("{"):
        return tag.rsplit("}", 1)[-1]
    if ":" in tag:
        return tag.split(":", 1)[-1]
    return tag


def _assert_quiz_document_structure(root: ET.Element) -> None:
    """Структурный контракт Moodle XML: корень ``quiz``, вопросы — только прямые дети."""
    if not _is_acceptable_structure_tag(root, QUIZ_ROOT_TAG):
        raw = root.tag if isinstance(root.tag, str) else str(root.tag)
        label = _tag_for_error_message(raw) if isinstance(raw, str) else raw
        raise QuizXmlError(
            f"Некорректный корневой тег <{label}>: для Moodle XML ожидался <{QUIZ_ROOT_TAG}>."
        )

    def walk(parent: ET.Element) -> None:
        for child in parent:
            if (
                isinstance(child.tag, str)
                and _is_question_like_tag(child.tag)
                and (parent is not root or not _is_acceptable_structure_tag(child, "question"))
            ):
                raise QuizXmlError(
                    "Некорректная структура Moodle XML: элемент <question> должен быть "
                    "прямым потомком <quiz> без пространства имён и префикса."
                )
            walk(child)

    walk(root)


def _local_tag_name(element: ET.Element) -> str:
    """Локальное имя тега элемента в нижнем регистре (без пространства имён)."""
    tag = element.tag if isinstance(element.tag, str) else ""
    return tag.rsplit("}", 1)[-1].lower()


def _check_unescaped_tags(question: ET.Element, warnings: list[str]) -> None:
    """Предупреждает о неэкранированных ``<...>`` вне разрешённых HTML-тегов.

    Обходит ``<text>``-узлы вопроса **вне** ``<name>`` (в названиях угловые скобки
    легитимны и не проверяются): и «сырые» ``<...>`` в тексте, и дочерние
    XML-элементы. Если имя тега отсутствует в ``ALLOWED_HTML_TAGS`` — добавляет
    некритичное предупреждение: Moodle вырежет такие скобки при импорте, документ
    импортировать можно.

    Args:
        question: элемент ``<question>``;
        warnings: накопитель некритичных замечаний.
    """
    label = _question_label(question)
    seen: set[str] = set()

    def _warn(tag: str) -> None:
        if not tag or tag in ALLOWED_HTML_TAGS or tag in seen:
            return
        seen.add(tag)
        warnings.append(
            f"вопрос '{label}': обнаружены неэкранированные угловые скобки "
            f"'<{tag}>' (будут вырезаны Moodle при импорте)"
        )

    # Обход стеком: stdlib ElementTree не имеет ``iterancestors()`` (это API lxml).
    stack: list[tuple[ET.Element, bool]] = [(question, False)]
    while stack:
        element, in_name = stack.pop()
        tag = _local_tag_name(element)
        inside_name = in_name or tag == "name"
        if tag == "text" and not inside_name:
            for match in _RAW_TAG_NAME_PATTERN.finditer("".join(element.itertext())):
                _warn(match.group(1).lower())
            for child in element:
                _warn(_local_tag_name(child))
        for child in element:
            stack.append((child, inside_name))


def _check_text_scripts(question: ET.Element, warnings: list[str]) -> None:
    """Ищет смешение алфавитов в человекочитаемых текстах вопроса.

    Ошибка: CJK-иероглифы вместе с кириллицей/латиницей в одном тексте.
    Предупреждение: кириллица и латиница внутри одного слова (гомоглифы).

    Args:
        question: элемент ``<question>`` (все ``<text>`` внутри него);
        warnings: накопитель некритичных замечаний.

    Raises:
        QuizXmlError: при смешении CJK с кириллицей/латиницей.
    """
    label = _question_label(question)
    for text_element in question.iter("text"):
        plain = _plain_text(text_element)
        if not plain:
            continue
        if _CJK_PATTERN.search(plain) and (
            _CYRILLIC_PATTERN.search(plain) or _LATIN_PATTERN.search(plain)
        ):
            raise QuizXmlError(
                f"Вопрос '{label}': в тексте смешаны иероглифы (CJK) с кириллицей/латиницей: "
                f"'{plain[:80]}'. Тексты вопроса, ответов и feedback должны быть на одном языке."
            )
        mixed_tokens = [
            token
            for token in _TOKEN_PATTERN.findall(plain)
            if _CYRILLIC_PATTERN.search(token) and _LATIN_PATTERN.search(token)
        ]
        if mixed_tokens:
            warnings.append(
                f"вопрос '{label}': кириллица и латиница внутри слова: {mixed_tokens[:3]}"
            )
