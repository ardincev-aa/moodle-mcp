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
 * External function to delete empty course sections.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\external;

use context_course;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use core_external\external_warnings;
use dml_exception;

/**
 * External function to delete empty course sections.
 *
 * Sections are read from modinfo (no raw SQL, so PostgreSQL and MySQL behave the
 * same) and are processed strictly in descending section order: the core
 * course_delete_section() moves the target section to the end of the course
 * before deleting it, which renumbers all following sections. Walking top-down
 * keeps the prepared section numbers valid.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class delete_empty_sections extends external_api {
    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'The id of the course whose empty sections are handled'),
            'dryrun' => new external_value(
                PARAM_BOOL,
                'Report the empty sections without deleting anything',
                VALUE_DEFAULT,
                false
            ),
        ]);
    }

    /**
     * Returns description of method result value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(
                PARAM_BOOL,
                'Whether the run completed (per-section problems are reported in warnings)'
            ),
            'courseid' => new external_value(PARAM_INT, 'The id of the course that was processed'),
            'deletedcount' => new external_value(
                PARAM_INT,
                'Number of sections actually deleted (always 0 for a dry run)'
            ),
            'sections' => new external_multiple_structure(
                new external_single_structure([
                    'section' => new external_value(PARAM_INT, 'The section number'),
                    'name' => new external_value(PARAM_TEXT, 'Display name resolved by the course format'),
                ]),
                'Empty sections found (dry run) or deleted (real run), in descending section order'
            ),
            'warnings' => new external_warnings(),
        ]);
    }

    /**
     * Delete (or report, when $dryrun is set) all empty sections of a course.
     *
     * @param int $courseid The id of the course whose empty sections are handled.
     * @param bool $dryrun When true nothing is deleted, the candidates are only reported.
     * @return array The result structure as defined by execute_returns().
     */
    public static function execute(int $courseid, bool $dryrun = false): array {
        global $CFG;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'dryrun' => $dryrun,
        ]);
        $courseid = (int) $params['courseid'];
        $dryrun = (bool) $params['dryrun'];

        require_once($CFG->dirroot . '/course/lib.php');

        // Verify the caller's token before the course lookup so an invalid token never learns
        // whether a course id exists.
        self::validate_context(\context_system::instance());

        try {
            $course = get_course($courseid);
        } catch (dml_exception $e) {
            // An unknown course id must not escape the web service as a raw DB exception.
            debugging('local_mcp_delete_empty_sections course lookup failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('deletecourseinvalid', 0);
        }

        $context = context_course::instance($courseid);
        // Validating the course context proves that the caller holds a token that
        // reaches this course. A capability denial is intentionally not translated
        // into a warning payload: required_capability_exception has to propagate.
        self::validate_context($context);
        require_capability('moodle/course:update', $context);

        try {
            $modinfo = get_fast_modinfo($course);
            $sectionmodules = $modinfo->get_sections();
            $sections = array_values($modinfo->get_section_info_all());
        } catch (dml_exception $e) {
            debugging('local_mcp_delete_empty_sections modinfo failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('deletedb', $courseid);
        }

        // Strictly descending order, see the class docblock: deletion renumbers sections.
        usort($sections, static function ($a, $b): int {
            return (int) $b->section <=> (int) $a->section;
        });

        $found = [];
        $warnings = [];
        $deletedcount = 0;

        foreach ($sections as $section) {
            $sectionnum = (int) $section->section;
            // The general section is never removed.
            if ($sectionnum <= 0) {
                continue;
            }
            // Hidden sections are never removed: a teacher may keep an inactive
            // (empty) placeholder, including its custom name, hidden on purpose.
            if (!$section->visible) {
                continue;
            }
            // Empty means: no course module in the section and no textual summary.
            if (!empty($sectionmodules[$sectionnum])) {
                continue;
            }
            if (trim(strip_tags((string) $section->summary)) !== '') {
                continue;
            }

            // Resolve the name before deleting: deletion rebuilds the section cache.
            $name = ($section->name !== null && trim($section->name) !== '')
                ? format_string($section->name, true, ['context' => $context])
                : get_section_name($course, $section);
            $name = (string) $name;

            if ($dryrun) {
                // A dry run reports candidates only and never counts them as deleted.
                $found[] = ['section' => $sectionnum, 'name' => $name];
                continue;
            }

            // The course format may forbid section deletion; that is a per-section
            // problem and must not abort the whole run.
            if (!course_can_delete_section($course, $section)) {
                $warnings[] = self::warning('deletesectionfailed', (string) $sectionnum);
                continue;
            }

            try {
                $deletedflag = course_delete_section($course, $section, false);
            } catch (\Throwable $e) {
                debugging('local_mcp_delete_empty_sections section ' . $sectionnum . ' failure: '
                    . get_class($e) . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
                $warnings[] = self::warning('deletesectionfailed', (string) $sectionnum);
                continue;
            }
            if ($deletedflag === false) {
                // False means "not found, not empty or not deletable"; the run goes on.
                $warnings[] = self::warning('deletesectionfailed', (string) $sectionnum);
                continue;
            }

            $deletedcount++;
            $found[] = ['section' => $sectionnum, 'name' => $name];
        }

        return [
            'success' => true,
            'courseid' => $courseid,
            'deletedcount' => $deletedcount,
            'sections' => $found,
            'warnings' => $warnings,
        ];
    }

    /**
     * Build a fatal failure payload for empty section deletion.
     *
     * @param string $code The warning code, which is also the lang string key (alphanumeric only).
     * @param int $courseid The processed course id, or 0 when it is unknown.
     * @return array Failure result matching execute_returns().
     */
    protected static function failure(string $code, int $courseid): array {
        return [
            'success' => false,
            'courseid' => $courseid,
            'deletedcount' => 0,
            'sections' => [],
            'warnings' => [self::warning($code, '')],
        ];
    }

    /**
     * Build a single warning entry whose message is the translated warning code.
     *
     * @param string $code The warning code, which is also the lang string key (alphanumeric only).
     * @param string $item Free-form item reference, e.g. the section number.
     * @return array Warning entry matching external_warnings().
     */
    protected static function warning(string $code, string $item): array {
        return [
            'warningcode' => $code,
            'item' => $item,
            'message' => get_string($code, 'local_mcp'),
        ];
    }
}
