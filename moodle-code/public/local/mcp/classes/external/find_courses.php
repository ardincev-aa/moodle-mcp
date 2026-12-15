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
 * External function to search courses by shortname or full name.
 *
 * @package    local_mcp
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\external;

use context_course;
use context_system;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use core_external\external_warnings;
use dml_exception;

defined('MOODLE_INTERNAL') || die();

/**
 * External function to search courses by shortname or full name.
 *
 * Filtering happens in PHP (case-insensitive substring match) so the query
 * is safe on both PostgreSQL and MySQL, which disagree on case-sensitive
 * text comparisons and LIKE semantics.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class find_courses extends external_api {
    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'query' => new external_value(
                PARAM_TEXT,
                'Case-insensitive substring to match against course shortname and fullname',
                VALUE_DEFAULT,
                ''
            ),
            'categoryid' => new external_value(
                PARAM_INT,
                'Limit the search to courses of this category id (0 for all categories)',
                VALUE_DEFAULT,
                0
            ),
            'limit' => new external_value(
                PARAM_INT,
                'Maximum number of course entries returned (clamped to 1..100)',
                VALUE_DEFAULT,
                20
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
            'success' => new external_value(PARAM_BOOL, 'Whether the search completed successfully'),
            'courses' => new external_multiple_structure(
                self::course_structure(),
                'List of matching courses, truncated to the requested limit'
            ),
            'warnings' => new external_warnings(),
        ]);
    }

    /**
     * Field structure describing a single matching course.
     *
     * @return external_single_structure
     */
    protected static function course_structure(): external_single_structure {
        return new external_single_structure([
            'id' => new external_value(PARAM_INT, 'The id of the courses record'),
            'shortname' => new external_value(
                PARAM_TEXT,
                'The raw short name (unformatted), for exact case-insensitive matching downstream'
            ),
            'fullname' => new external_value(PARAM_TEXT, 'The formatted full name of the course'),
            'categoryid' => new external_value(PARAM_INT, 'The id of the parent course category'),
            'categoryname' => new external_value(PARAM_TEXT, 'The raw name of the parent course category'),
            'visible' => new external_value(PARAM_BOOL, 'Whether this course is visible to the current user'),
        ]);
    }

    /**
     * Search courses by shortname or full name.
     *
     * @param string $query Case-insensitive substring to match (empty for no filtering).
     * @param int $categoryid Restrict to this category id (0 for all categories).
     * @param int $limit Maximum entries to return, clamped to 1..100.
     * @return array The result structure as defined by execute_returns().
     */
    public static function execute(string $query = '', int $categoryid = 0, int $limit = 20): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'query' => $query,
            'categoryid' => $categoryid,
            'limit' => $limit,
        ]);

        // The service carries no capability gate (see db/services.php), so access is
        // established here: validating the system context proves that the caller holds a
        // valid token for this site before any course row is read.
        self::validate_context(context_system::instance());

        $search = trim($params['query']);
        $limit = max(1, min(100, (int) $params['limit']));

        try {
            // Read only the columns needed; ordering by fullname keeps the result order
            // deterministic without any PHP-side sorting.
            $fields = 'id, shortname, fullname, category, visible';
            if ($params['categoryid'] > 0) {
                $records = $DB->get_records(
                    'course',
                    ['category' => (int) $params['categoryid']],
                    'fullname ASC',
                    $fields
                );
            } else {
                $records = $DB->get_records('course', null, 'fullname ASC', $fields);
            }

            // One lookup for all category names keeps the per-row work free of extra queries.
            $categorynames = $DB->get_records_menu('course_categories', null, '', 'id, name');
        } catch (dml_exception $e) {
            // mtrace() writes to the response stream, which would corrupt the JSON payload of
            // a web service call (and pollute PHPUnit output), so debugging() is used instead.
            debugging('local_mcp_find_courses database error: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure(
                'findcoursesdb',
                get_string('findcourseserror_db', 'local_mcp')
            );
        }

        // The query above already returns the records ordered by full name.
        $courses = [];
        foreach ($records as $row) {
            // The site course is never reported: it has no meaningful shortname or category.
            // An explicit int cast of SITEID guards against string/loose comparison quirks.
            if ((int) $row->id === (int) SITEID) {
                continue;
            }

            // Case-insensitive substring filter on the raw (unformatted) values.
            if ($search !== '') {
                $matchshort = mb_stripos((string) $row->shortname, $search);
                $matchfull = mb_stripos((string) $row->fullname, $search);
                if ($matchshort === false && $matchfull === false) {
                    continue;
                }
            }

            // A hidden course is skipped entirely for users who may not look behind the course
            // curtain, so its shortname/fullname/category never reach such a caller. Users that
            // hold moodle/course:viewhiddencourses still get it in full.
            if (!(bool) $row->visible && !has_capability('moodle/course:viewhiddencourses', context_course::instance((int) $row->id))) {
                continue;
            }

            $courses[] = [
                'id' => (int) $row->id,
                'shortname' => (string) $row->shortname,
                'fullname' => format_string((string) $row->fullname, true),
                'categoryid' => (int) $row->category,
                'categoryname' => isset($categorynames[(int) $row->category])
                    ? format_string((string) $categorynames[(int) $row->category], true)
                    : '',
                'visible' => (bool) $row->visible,
            ];

            if (count($courses) >= $limit) {
                break;
            }
        }

        return [
            'success' => true,
            // The loop above already stops at $limit, so no extra truncation is needed.
            'courses' => $courses,
            'warnings' => [],
        ];
    }

    /**
     * Build a failure payload for course search errors.
     *
     * @param string $code The warning code (alphanumeric only).
     * @param string $message Human readable warning message.
     * @return array Failure result matching execute_returns().
     */
    protected static function failure(string $code, string $message): array {
        return [
            'success' => false,
            'courses' => [],
            'warnings' => [[
                'warningcode' => $code,
                'item' => '',
                'message' => $message,
            ]],
        ];
    }
}
