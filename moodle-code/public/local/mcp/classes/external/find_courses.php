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
use context_coursecat;
use context_system;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use core_external\external_warnings;
use dml_exception;

/**
 * External function to search courses by shortname or full name.
 *
 * Filtering happens on the SQL side (via {@see $DB->sql_like()} /
 * {@see $DB->sql_compare_text()}) so the query is efficient and consistent
 * across PostgreSQL and MySQL. Results are paginated with offset/limit and the
 * total match count is always returned.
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
            'offset' => new external_value(
                PARAM_INT,
                'Number of matching records to skip (pagination offset)',
                VALUE_DEFAULT,
                0
            ),
            'limit' => new external_value(
                PARAM_INT,
                'Maximum number of course entries returned (clamped to 1..200)',
                VALUE_DEFAULT,
                50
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
                'List of matching courses for the requested page'
            ),
            'total' => new external_value(PARAM_INT, 'Total number of matching courses before pagination'),
            'has_more' => new external_value(PARAM_BOOL, 'Whether more courses exist beyond the returned page'),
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
     * @param int $offset Number of matching records to skip (pagination offset).
     * @param int $limit Maximum entries to return, clamped to 1..200.
     * @return array The result structure as defined by execute_returns().
     */
    public static function execute(string $query = '', int $categoryid = 0, int $offset = 0, int $limit = 50): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'query' => $query,
            'categoryid' => $categoryid,
            'offset' => $offset,
            'limit' => $limit,
        ]);

        // The service carries no capability gate (see db/services.php), so access is
        // established here: validating the system context proves that the caller holds a
        // valid token for this site before any course row is read.
        self::validate_context(context_system::instance());

        $search = trim($params['query']);
        $offset = max(0, (int) $params['offset']);
        $limit = max(1, min(200, (int) $params['limit']));

        // A course inside a hidden category is hidden from everybody who cannot view that
        // category, so category visibility is part of the access decision. Categories are
        // few, so they are resolved in PHP to keep the SQL identical on PostgreSQL and MySQL.
        $allowedcategoryids = self::get_visible_category_ids();
        if (empty($allowedcategoryids)) {
            return [
                'success' => true,
                'courses' => [],
                'total' => 0,
                'has_more' => false,
                'warnings' => [],
            ];
        }

        // Hidden courses are listed only where the caller holds moodle/course:viewhiddencourses.
        // The capability is assigned on category (or higher) contexts as often as on the system
        // one, so it is checked per category instead of on context_system (which only sees
        // system-level role assignments and would hide courses from category-restricted staff).
        $hiddenallowedcategoryids = self::get_hidden_course_category_ids($allowedcategoryids);

        try {
            // All filtering is pushed into SQL so COUNT and the page stay consistent
            // on both PostgreSQL and MySQL without any PHP-side row inspection.
            $wheres = ['c.id <> :siteid'];
            $sqlparams = ['siteid' => (int) SITEID];

            [$catsql, $catparams] = $DB->get_in_or_equal($allowedcategoryids, SQL_PARAMS_NAMED, 'cat');
            $wheres[] = 'c.category ' . $catsql;
            $sqlparams += $catparams;

            if ((int) $params['categoryid'] > 0) {
                $wheres[] = 'c.category = :categoryid';
                $sqlparams['categoryid'] = (int) $params['categoryid'];
            }

            if ($search !== '') {
                $like = '%' . $DB->sql_like_escape($search) . '%';
                $wheres[] = '(' . $DB->sql_like($DB->sql_compare_text('c.shortname', 255), ':search1', false)
                    . ' OR ' . $DB->sql_like($DB->sql_compare_text('c.fullname', 255), ':search2', false) . ')';
                $sqlparams['search1'] = $like;
                $sqlparams['search2'] = $like;
            }

            if (!empty($hiddenallowedcategoryids)) {
                [$hiddensql, $hiddenparams] = $DB->get_in_or_equal(
                    $hiddenallowedcategoryids,
                    SQL_PARAMS_NAMED,
                    'hcat'
                );
                $wheres[] = '(c.visible = 1 OR (c.visible = 0 AND c.category ' . $hiddensql . '))';
                $sqlparams += $hiddenparams;
            } else {
                $wheres[] = 'c.visible = 1';
            }

            $where = implode(' AND ', $wheres);

            $total = (int) $DB->count_records_sql("SELECT COUNT(*) FROM {course} c WHERE $where", $sqlparams);

            $records = $DB->get_records_sql(
                "SELECT c.id, c.shortname, c.fullname, c.category, c.visible "
                . "FROM {course} c WHERE $where ORDER BY c.fullname ASC, c.id ASC",
                $sqlparams,
                $offset,
                $limit
            );

            // Only resolve the names of the categories that actually appear on this page.
            $categorynames = [];
            $categoryids = [];
            foreach ($records as $row) {
                $categoryids[(int) $row->category] = true;
            }
            if ($categoryids !== []) {
                [$catinsql, $catparams] = $DB->get_in_or_equal(
                    array_keys($categoryids),
                    SQL_PARAMS_NAMED,
                    'cn'
                );
                $catrows = $DB->get_records_sql(
                    "SELECT id, name FROM {course_categories} WHERE id $catinsql",
                    $catparams
                );
                foreach ($catrows as $catrow) {
                    $categorynames[(int) $catrow->id] = (string) $catrow->name;
                }
            }
        } catch (dml_exception $e) {
            // Note: mtrace() writes to the response stream, which would corrupt the JSON payload of
            // a web service call (and pollute PHPUnit output), so debugging() is used instead.
            debugging('local_mcp_find_courses database error: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure(
                'findcoursesdb',
                get_string('findcourseserror_db', 'local_mcp')
            );
        }

        // The fetched row count (before the per-course override check) decides has_more so a
        // filtered-out hidden course never makes the pagination claim there is no next page.
        $fetched = count($records);
        $courses = [];
        foreach ($records as $row) {
            $coursectx = context_course::instance((int) $row->id);
            if (
                !(bool) $row->visible
                    && !has_capability('moodle/course:viewhiddencourses', $coursectx)
            ) {
                // A course-level role override may deny the capability its category grants.
                continue;
            }
            $categoryctx = context_coursecat::instance((int) $row->category);
            $courses[] = [
                'id' => (int) $row->id,
                'shortname' => (string) $row->shortname,
                'fullname' => format_string((string) $row->fullname, true, ['context' => $coursectx]),
                'categoryid' => (int) $row->category,
                'categoryname' => isset($categorynames[(int) $row->category])
                    ? format_string((string) $categorynames[(int) $row->category], true, ['context' => $categoryctx])
                    : '',
                'visible' => (bool) $row->visible,
            ];
        }

        return [
            'success' => true,
            'courses' => $courses,
            'total' => $total,
            'has_more' => ($offset + $fetched) < $total,
            'warnings' => [],
        ];
    }

    /**
     * Resolve the ids of the course categories the current user is allowed to see.
     *
     * A category is visible when the category itself is visible (or the caller holds
     * moodle/category:viewhiddencategories on its context) and its parent category is visible
     * as well. Categories are walked parent-first ("path ASC"), so the ancestor decision is
     * already known when a child category is processed.
     *
     * @return int[] Ids of the visible course categories.
     */
    protected static function get_visible_category_ids(): array {
        global $DB;

        $categories = $DB->get_records('course_categories', null, 'path ASC', 'id, parent, visible');
        // Check the capability once on the system context: admins/managers who hold it
        // globally skip every per-category has_capability() call (the common case).
        $canviewallhidden = has_capability(
            'moodle/category:viewhiddencategories',
            context_system::instance()
        );
        $allowed = [];
        foreach ($categories as $category) {
            $categoryid = (int) $category->id;
            $parentid = (int) $category->parent;
            // Visible categories need no capability lookup (short-circuit); hidden ones are
            // checked per category only when the global capability is not granted.
            $selfvisible = ((int) $category->visible === 1)
                || $canviewallhidden
                || has_capability('moodle/category:viewhiddencategories', context_coursecat::instance($categoryid));
            $parentvisible = ($parentid === 0) || !isset($categories[$parentid]) || !empty($allowed[$parentid]);
            if ($selfvisible && $parentvisible) {
                $allowed[$categoryid] = true;
            }
        }
        return array_keys($allowed);
    }

    /**
     * Filter the visible category ids down to those where the caller may see hidden courses.
     *
     * @param int[] $categoryids Visible course category ids.
     * @return int[] Category ids where moodle/course:viewhiddencourses is granted to the caller.
     */
    protected static function get_hidden_course_category_ids(array $categoryids): array {
        $allowed = [];
        foreach ($categoryids as $categoryid) {
            if (has_capability('moodle/course:viewhiddencourses', context_coursecat::instance((int) $categoryid))) {
                $allowed[] = (int) $categoryid;
            }
        }
        return $allowed;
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
            'total' => 0,
            'has_more' => false,
            'warnings' => [[
                'warningcode' => $code,
                'item' => '',
                'message' => $message,
            ]],
        ];
    }
}
