<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_mcp\external\populate;

/**
 * Resolve effective label text from a populate schema module entry.
 *
 * Labels store all visible text in the intro column. Clients may send canonical {@see content}
 * and/or legacy {@see intro}; empty WS defaults must not be treated as an explicit clear.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class label_text {
    /**
     * Pick the label body text before create/update.
     *
     * @param array $module Schema fragment with optional content, intro, name keys (null = omitted).
     * @param string|null $current Stored intro when updating; null when creating.
     * @return string Resolved HTML/text for the label intro column.
     */
    public static function resolve(array $module, ?string $current): string {
        $contentkey = array_key_exists('content', $module);
        $introkey = array_key_exists('intro', $module);
        $contentraw = $contentkey ? $module['content'] : null;
        $introraw = $introkey ? $module['intro'] : null;

        if ($contentraw !== null) {
            $content = trim((string) $contentraw);
            if ($content !== '') {
                return $content;
            }
        }

        if ($introraw !== null) {
            $intro = trim((string) $introraw);
            if ($intro !== '') {
                return $intro;
            }
        }

        if (!$contentkey && !$introkey && $current !== null) {
            return $current;
        }

        $contentempty = $contentkey && $contentraw !== null && trim((string) $contentraw) === '';
        $introempty = $introkey && $introraw !== null && trim((string) $introraw) === '';

        if ($current !== null && $current !== '') {
            if ($contentempty && $introempty) {
                // Populated WS defaults for both fields: keep stored text (#77 / F-01).
                return $current;
            }
            if (($contentempty && !$introkey) || ($introempty && !$contentkey)) {
                return '';
            }
            return $current;
        }

        return trim((string) ($module['name'] ?? ''));
    }
}
