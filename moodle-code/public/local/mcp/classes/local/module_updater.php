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

/**
 * Targeted single-module update helper for the local_mcp plugin.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\local;

use context_module;
use local_mcp\external\populate\module_processor;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/modlib.php');

/**
 * Updates a single existing course module in place by its cmid.
 *
 * The heavy lifting is delegated to module_processor::update_module() so the update
 * logic lives in one place; this class only resolves the module records, enforces
 * permissions, restricts the supported module types and applies the optional idnumber.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class module_updater {
    /**
     * Module types that can be updated through this helper.
     *
     * @var string[]
     */
    private const SUPPORTED_MODS = ['page', 'book', 'url', 'resource', 'label'];

    /**
     * Update a single course module in place.
     *
     * @param int $cmid Course module id to update.
     * @param array $params Validated parameters from the web service payload.
     * @param array &$warnings Warning list, appended on recoverable failures.
     * @return array|false ['action' => 'updated', 'cmid' => int] on success, false on a recoverable failure.
     */
    public static function update(int $cmid, array $params, array &$warnings): array|false {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/modlib.php');

        $cm = get_coursemodule_from_id('', $cmid, 0, false, MUST_EXIST);
        $course = get_course((int) $cm->course);

        $context = context_module::instance($cmid);
        require_capability('moodle/course:manageactivities', $context);

        $section = $DB->get_record('course_sections', ['id' => (int) $cm->section], '*', MUST_EXIST);

        $modtype = mb_strtolower(trim((string) $cm->modname));
        if (!in_array($modtype, self::SUPPORTED_MODS, true)) {
            $warnings[] = ['warningcode' => 'updatemodunsupported', 'item' => (string) ($params['name'] ?? ''),
                'message' => get_string('updatemoderror_unsupported', 'local_mcp')];
            return false;
        }

        // Keys are always present: the web service declares a default for every optional field.
        $module = [
            'modname' => $modtype,
            'name' => (string) ($params['name'] ?? ''),
            'intro' => (string) ($params['intro'] ?? ''),
            'content' => (string) ($params['content'] ?? ''),
            'chapters' => (array) ($params['chapters'] ?? []),
            'externalurl' => (string) ($params['externalurl'] ?? ''),
            'draftitemid' => (int) ($params['draftitemid'] ?? 0),
            'display' => (int) ($params['display'] ?? 0),
            'visible' => (int) ($params['visible'] ?? 1),
        ];

        // Quiz modules are not supported by this web service, so shrinking is never allowed here.
        $result = module_processor::update_module($course, $section, $cm, $module, $warnings, false);
        if ($result === false) {
            return false;
        }

        self::apply_idnumber($cmid, (string) ($params['idnumber'] ?? ''), $warnings);

        rebuild_course_cache((int) $cm->course, true);

        return $result;
    }

    /**
     * Apply the optional idnumber to the course module.
     *
     * @param int $cmid Course module id.
     * @param string $idnumber Idnumber value; empty values are ignored.
     * @param array &$warnings Warning list, appended when the value is too long.
     * @return void
     */
    private static function apply_idnumber(int $cmid, string $idnumber, array &$warnings): void {
        if ($idnumber === '') {
            return;
        }
        if (\core_text::strlen($idnumber) > 100) {
            $warnings[] = ['warningcode' => 'updatemodidnumbertoolong', 'item' => '',
                'message' => get_string('populateerror_idnumbertoolong', 'local_mcp')];
            return;
        }
        set_coursemodule_idnumber($cmid, $idnumber);
    }
}
