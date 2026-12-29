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
 * After validate_parameters(), omitted intro/content are null (VALUE_DEFAULT). A non-null empty
 * string is an explicit clear. array_key_exists() is not used: keys are always present after WS
 * validation.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class label_text {
    /**
     * Pick the label body text before create/update.
     *
     * @param array $module Schema fragment: content/intro are null when omitted.
     * @param string|null $current Stored intro when updating; null when creating.
     * @return string Resolved HTML/text for the label intro column.
     */
    public static function resolve(array $module, ?string $current): string {
        $contentraw = array_key_exists('content', $module) ? $module['content'] : null;
        $introraw = array_key_exists('intro', $module) ? $module['intro'] : null;

        if ($contentraw !== null && trim((string) $contentraw) !== '') {
            return trim((string) $contentraw);
        }
        if ($introraw !== null && trim((string) $introraw) !== '') {
            return trim((string) $introraw);
        }

        $explicitclear = ($contentraw !== null && trim((string) $contentraw) === '')
            || ($introraw !== null && trim((string) $introraw) === '');
        if ($explicitclear) {
            return '';
        }

        if ($current !== null) {
            return $current;
        }

        return trim((string) ($module['name'] ?? ''));
    }
}
