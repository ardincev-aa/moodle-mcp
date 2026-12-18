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

namespace local_mcp\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use core_external\external_warnings;
use local_mcp\content_helper;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/lib.php');

/**
 * Web service function to find an existing course by shortname or create it.
 *
 * The operation is idempotent: calling it twice with the same shortname updates the
 * metadata of the existing course instead of failing on a duplicate shortname. Lookup
 * goes through the DML API (numeric/string field read, no raw SQL) so behaviour stays
 * identical on PostgreSQL and MySQL. Creation goes through create_course() which runs
 * all core validation and events; updates go through update_course(). The visible flag
 * is intentionally never modified for an existing course: visibility changes are left
 * to explicit admin actions only.
 *
 * The single exception is the category move: when the target category is hidden, the
 * core move_courses() call sets visible = 0 on the moved course (this is core behaviour,
 * not an explicit visibility change made by this service).
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ensure_course extends external_api {
    /** Capability checked on the target category context before creating a course. */
    protected const CREATE_CAPABILITY = 'moodle/course:create';

    /** Capability checked on the existing course context before updating it. */
    protected const UPDATE_CAPABILITY = 'moodle/course:update';

    /** Capability required on the existing course context before moving it to another category. */
    protected const CHANGECATEGORY_CAPABILITY = 'moodle/course:changecategory';

    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters Function parameters definition.
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'shortname' => new external_value(PARAM_TEXT, 'Unique course short name to look up or create'),
            'fullname' => new external_value(PARAM_TEXT, 'Full course name stored on the course record'),
            'categoryid' => new external_value(
                PARAM_INT,
                'ID of the target course category (mdl_course_categories.id)',
            ),
            'summary' => new external_value(
                PARAM_RAW,
                'Course summary in HTML format',
                VALUE_DEFAULT,
                '',
            ),
            'visible' => new external_value(
                PARAM_INT,
                'Visibility flag applied when the course is created (1 = visible, 0 = hidden)',
                VALUE_DEFAULT,
                0,
            ),
        ]);
    }

    /**
     * Returns description of method result value.
     *
     * @return external_single_structure Function result structure.
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(
                PARAM_BOOL,
                'Whether the course was found/created or updated without fatal errors',
            ),
            'courseid' => new external_value(
                PARAM_INT,
                'ID of the existing or newly created course (mdl_course.id)',
            ),
            'created' => new external_value(PARAM_BOOL, 'True when a brand new course row was inserted'),
            'visible' => new external_value(PARAM_INT, 'Actual visibility flag currently stored on the course record'),
            'warnings' => new external_warnings(),
        ]);
    }

    /**
     * Find an existing course by shortname and update its metadata, or create it in the given category.
     *
     * @param string $shortname Unique short name to look up / create.
     * @param string $fullname Full course name.
     * @param int $categoryid Target category ID.
     * @param string $summary Course summary (HTML).
     * @param int $visible Visibility flag used only at creation time.
     * @return array {success, courseid, created, visible, warnings}
     */
    public static function execute(
        string $shortname,
        string $fullname,
        int $categoryid,
        string $summary = '',
        int $visible = 0,
    ): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'shortname' => trim((string) $shortname),
            'fullname' => trim((string) $fullname),
            'categoryid' => (int) $categoryid,
            'summary' => (string) $summary,
            'visible' => (int) $visible,
        ]);

        $shortname = $params['shortname'];
        $fullname = $params['fullname'];
        $categoryid = $params['categoryid'];
        $summary = $params['summary'];
        $visible = $params['visible'];

        if ($shortname === '') {
            return self::failure(
                'courseemptyshortname',
                'shortname',
                get_string('courseerror_emptyshortname', 'local_mcp'),
            );
        }

        if ($fullname === '') {
            return self::failure(
                'courseemptyfullname',
                'fullname',
                get_string('courseerror_emptyfullname', 'local_mcp'),
            );
        }

        // Verify the caller's token before any category/course lookup so existence checks never
        // run for an invalid token and the returned warning codes cannot be used to probe the site.
        self::validate_context(\context_system::instance());

        try {
            // Resolve the target category first so we can gate creation with its context.
            $category = \core_course_category::get($categoryid, IGNORE_MISSING);
            if ($category === null) {
                return self::failure(
                    'coursecategoryinvalid',
                    'categoryid',
                    get_string('courseerror_categoryinvalid', 'local_mcp'),
                );
            }

            // Idempotency check. shortname is a unique column, but its comparison collation differs
            // between databases, so the matching row is resolved in PHP (exact match first, then the
            // collation key). SITEID is never returned: the front page must not be updated here.
            $existing = self::find_course_by_shortname($shortname);

            if ($existing === null) {
                // Not found: create it inside the target category context.
                self::validate_context($category->get_context());
                require_capability(self::CREATE_CAPABILITY, $category->get_context());

                try {
                    $course = create_course((object) [
                        'shortname' => $shortname,
                        'fullname' => $fullname,
                        'category' => (int) $categoryid,
                        'summary' => $summary,
                        'summaryformat' => FORMAT_HTML,
                        'visible' => (int) $visible,
                        'format' => 'topics',
                    ]);
                } catch (\moodle_exception $e) {
                    // Moodle exceptions carry sanitized, user-facing messages.
                    debugging('MCPEnsureCourse creation failure: ' . get_class($e) . ': "'
                        . $e->getMessage() . '" @ ' . $e->getFile() . ':' . $e->getLine(), DEBUG_DEVELOPER);
                    return self::failure(
                        'coursecreatefailed',
                        'shortname',
                        get_string('courseerror_createfailed', 'local_mcp'),
                    );
                }

                return [
                    'success' => true,
                    'courseid' => (int) $course->id,
                    'created' => true,
                    'visible' => (int) $course->visible,
                    'warnings' => [],
                ];
            }

            // Found: update metadata on the existing course context. The visible flag is left untouched.
            $courseid = (int) $existing->id;
            $targetcategoryid = (int) $categoryid;
            $cctx = \context_course::instance($courseid);
            self::validate_context($cctx);
            require_capability(self::UPDATE_CAPABILITY, $cctx);

            // Moving a course between categories is gated by a separate core capability, so a user
            // allowed to edit the course summary must not implicitly gain the right to move it.
            $categorychanged = (int) $existing->category !== $targetcategoryid;
            if ($categorychanged) {
                require_capability(self::CHANGECATEGORY_CAPABILITY, $cctx);
            }

            try {
                if ($categorychanged) {
                    // Move through move_courses(): it rewrites course.category, keeps sortorder
                    // consistent, relocates the course context and triggers course_updated.
                    // update_course() alone only writes the category column and leaves the
                    // context path pointing at the old category.
                    if (!move_courses([$courseid], $targetcategoryid)) {
                        throw new \moodle_exception('courseerror_categoryinvalid', 'local_mcp');
                    }
                    // Reload so the metadata write below starts from the row move_courses() produced.
                    $existing = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
                }
                $existing->fullname = $fullname;
                $existing->category = $targetcategoryid;
                $existing->summary = $summary;
                $existing->summaryformat = FORMAT_HTML;
                update_course($existing);
            } catch (\moodle_exception $e) {
                debugging('MCPEnsureCourse update failure: ' . get_class($e) . ': "'
                    . $e->getMessage() . '" @ ' . $e->getFile() . ':' . $e->getLine(), DEBUG_DEVELOPER);
                return self::failure(
                    'courseupdatefailed',
                    'shortname',
                    get_string('courseerror_updatefailed', 'local_mcp'),
                );
            }

            // Reload to report the authoritative visibility flag (it was not changed by this call).
            $fresh = $DB->get_record('course', ['id' => (int) $existing->id], 'visible', IGNORE_MISSING);
            return [
                'success' => true,
                'courseid' => (int) $existing->id,
                'created' => false,
                'visible' => $fresh !== false ? (int) $fresh->visible : (int) $existing->visible,
                'warnings' => [],
            ];
        } catch (\dml_exception $e) {
            // Database failures may contain SQL and data: log the details, expose a generic message.
            debugging('MCPEnsureCourse DB failure: ' . $e->getMessage() . "\n" . $e->getTraceAsString(), DEBUG_DEVELOPER);
            return self::failure('coursedb', 'course', get_string('courseerror_db', 'local_mcp'));
        } catch (\required_capability_exception $e) {
            // Capability failures must not be swallowed as access-denied warnings: rethrow so the
            // caller (or Moodle's WS layer) sees the genuine capability error.
            throw $e;
        } catch (\moodle_exception $e) {
            // Non-capability Moodle failures (context errors, etc.) surface as controlled
            // warnings instead of raw exceptions; required_capability_exception rethrows above.
            debugging('MCPEnsureCourse Moodle exception: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure(
                'courseaccessdenied',
                'course',
                get_string('courseerror_accessdenied', 'local_mcp'),
            );
        }
    }

    /**
     * Find a course by shortname using explicit collation rules.
     *
     * The shortname column is unique, but its comparison collation depends on the database: MySQL
     * (utf8mb4_unicode_ci) matches case-insensitively and ignores trailing spaces, PostgreSQL 17
     * compares exactly. Candidates are therefore resolved in PHP: an exact trimmed match wins,
     * otherwise the collation key decides (case and NBSP insensitive, punctuation significant).
     * The front page (SITEID) is excluded in the SQL query because this service must not
     * update it.
     *
     * @param string $shortname Trimmed shortname to look for.
     * @return \stdClass|null Full course record, or null when no course matches.
     */
    protected static function find_course_by_shortname(string $shortname): ?\stdClass {
        global $DB;

        $key = content_helper::collation_key($shortname);
        $exactid = null;
        $collatedid = null;
        // Fast path: narrow through the unique shortname column instead of scanning every course.
        // On MySQL the column collation already matches case-insensitively; on PostgreSQL only an
        // exact match is found here.
        $narrowed = $DB->get_records_select(
            'course',
            'id <> :siteid AND shortname = :shortname',
            ['siteid' => SITEID, 'shortname' => $shortname],
            '',
            'id, shortname'
        );
        foreach ($narrowed as $candidate) {
            $candidateid = (int) $candidate->id;
            if (trim((string) $candidate->shortname) === $shortname) {
                $exactid = $candidateid;
                break;
            }
            if ($collatedid === null && content_helper::collation_key((string) $candidate->shortname) === $key) {
                $collatedid = $candidateid;
            }
        }
        $courseid = $exactid ?? $collatedid;

        // Fallback: collation-equivalent match SQL equality cannot see (case, NBSP or internal
        // whitespace differences on case-sensitive PostgreSQL). Only reached when the fast path
        // found nothing, so the full scan never runs on the common path.
        if ($courseid === null) {
            $candidates = $DB->get_records_select('course', 'id <> :siteid', ['siteid' => SITEID], '', 'id, shortname');
            foreach ($candidates as $candidate) {
                if (content_helper::collation_key((string) $candidate->shortname) === $key) {
                    $collatedid = (int) $candidate->id;
                    break;
                }
            }
            $courseid = $collatedid;
        }

        if ($courseid === null) {
            return null;
        }

        $course = $DB->get_record('course', ['id' => $courseid], '*', IGNORE_MISSING);
        return $course === false ? null : $course;
    }

    /**
     * Build a failed result carrying a single warning.
     *
     * @param string $code Warning code, alphanumeric only (external_warnings() PARAM_ALPHANUM).
     * @param string $item Name of the item the warning relates to.
     * @param string $message Human readable message explaining the warning.
     * @return array Result payload with success=false and zeroed identifiers.
     */
    protected static function failure(string $code, string $item, string $message): array {
        return [
            'success' => false,
            'courseid' => 0,
            'created' => false,
            'visible' => 0,
            'warnings' => [['warningcode' => $code, 'item' => $item, 'message' => $message]],
        ];
    }
}
