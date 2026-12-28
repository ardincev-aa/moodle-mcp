# Общие фикстуры структуры Moodle XML (issue #79)

Каталог для кросс-проверки PHP (`local_mcp_import_xml`) и Python (`validate_quiz_xml`).
Семантические кейсы Python (truefalse/shortanswer/CJK) сюда не входят.

| Файл | Ожидание |
|------|----------|
| `valid_two_questions.xml` | accept |
| `valid_category_then_question.xml` | accept |
| `invalid_root_html.xml` | reject (`invalidxml` PHP / `valid: false` Python) |
| `invalid_root_Quiz.xml` | reject |
| `invalid_xmlns_default.xml` | reject |
| `invalid_prefixed_root.xml` | reject |
| `invalid_prefixed_question.xml` | reject |
| `invalid_nested_question.xml` | reject |
| `invalid_empty_quiz.xml` | reject (`noquestions` PHP) |
| `invalid_category_only.xml` | reject (`noquestions` PHP) |
| `invalid_broken.xml` | reject (`invalidxml` PHP) |

Источник контракта: `docs/API.md` §1.2, §2.1 (`local_mcp_import_xml`).