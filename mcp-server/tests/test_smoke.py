"""Каркас-тест: пакет устанавливается и импортируется (шаг 4).

Заменится реальными тестами в шаге 6.
"""

import moodle_mcp


def test_package_importable() -> None:
    assert isinstance(moodle_mcp.__version__, str)
    assert moodle_mcp.__version__