"""Совместимость импорта ``MCPServer`` между версиями SDK ``mcp`` 2.x.

В mcp 2.x класс FastMCP переименован в MCPServer; модуль изолирует try/except-импорт,
чтобы остальной код импортировал единый символ без условных конструкций.

@package mcp-server
"""

from __future__ import annotations

try:  # в SDK mcp 2.x FastMCP переименован в MCPServer
    from mcp.server.mcpserver import MCPServer
except ImportError:  # pragma: no cover - совместимость с более ранними/поздними версиями 2.x
    from mcp.server.fastmcp import FastMCP as MCPServer  # type: ignore[attr-defined,no-redef]

__all__ = ["MCPServer"]
