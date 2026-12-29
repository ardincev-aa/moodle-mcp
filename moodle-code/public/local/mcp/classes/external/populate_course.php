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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use core_external\external_warnings;
use local_mcp\external\populate\course_populator;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/modlib.php');

/**
 * Web service function to populate a course with sections and activities.
 *
 * Supports two modes: 'replace' matches existing modules by (modname, name) and updates them in
 * place instead of deleting everything, then removes leftovers and reorders the section; 'append'
 * only adds modules. Section resolution is done by exact name comparison inside PHP so it behaves
 * identically on PostgreSQL and MySQL/MariaDB. Quiz creation/update is delegated to create_quiz
 * (execute()/update_quiz()) instead of duplicating its logic here, and per-item failures
 * (module delete/create/update, unsupported mod) are reported as warnings rather than aborting the
 * whole population run.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class populate_course extends external_api {
    /**
     * Define the parameters accepted by the populate_course web service.
     *
     * @return external_function_parameters Function parameters definition.
     */
    public static function execute_parameters(): external_function_parameters {
        $modulestructure = new external_single_structure([
            'modname' => new external_value(PARAM_ALPHA, 'Activity type to create: label|page|book|quiz|resource|url|assign'),
            'name' => new external_value(PARAM_TEXT, 'Activity name', VALUE_DEFAULT, ''),
            // Null defaults preserve "keep stored value" on update; explicit '' still clears (#77).
            'intro' => new external_value(PARAM_RAW, 'Activity description text', VALUE_DEFAULT, null),
            'content' => new external_value(PARAM_RAW, 'Activity HTML content (label/page body)', VALUE_DEFAULT, null),
            'visible' => new external_value(PARAM_INT, 'Whether the module is visible on the course page', VALUE_DEFAULT, null),
            'chapters' => new external_multiple_structure(
                new external_single_structure([
                    'title' => new external_value(PARAM_TEXT, 'Book chapter title'),
                    'content' => new external_value(PARAM_RAW, 'Book chapter HTML content', VALUE_DEFAULT, ''),
                    'subchapter' => new external_value(PARAM_INT, '0 = main page, 1 = subchapter', VALUE_DEFAULT, 0),
                ]),
                'Book chapters (book modules only)',
                VALUE_DEFAULT,
                [],
            ),
            'questionids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Question id'),
                'IDs of existing questions to attach (quiz modules only)',
                VALUE_DEFAULT,
                [],
            ),
            'maxgrade' => new external_value(PARAM_FLOAT, 'Maximum grade for the quiz activity', VALUE_DEFAULT, null),
            'draftitemid' => new external_value(
                PARAM_INT,
                'Draft item id of an uploaded file (resource only)',
                VALUE_DEFAULT,
                0
            ),
            'display' => new external_value(
                PARAM_INT,
                'Display mode for resource/url: 0=auto, 1=embed, 2=frame, 3=new, 4=download, 5=open, 6=popup',
                VALUE_DEFAULT,
                0,
            ),
            'externalurl' => new external_value(
                PARAM_URL,
                'External URL for url activities',
                VALUE_DEFAULT,
                ''
            ),
            'idnumber' => new external_value(PARAM_RAW_TRIMMED, 'Optional course module idnumber', VALUE_DEFAULT, ''),
            'duedate' => new external_value(PARAM_INT, 'Assignment due date (unix timestamp, assign only)', VALUE_DEFAULT, 0),
            'allowsubmissionsfromdate' => new external_value(
                PARAM_INT,
                'Assignment allow submissions from date (unix timestamp, assign only)',
                VALUE_DEFAULT,
                0
            ),
            'grade' => new external_value(PARAM_FLOAT, 'Assignment maximum grade (assign only)', VALUE_DEFAULT, 100.0),
            'submissiontypes' => new external_value(
                PARAM_TEXT,
                'Assignment submission types: onlinetext|file|onlinetext,file (assign only)',
                VALUE_DEFAULT,
                'onlinetext'
            ),
        ], 'Activity module definition');

        $sectionstructure = new external_single_structure([
            'sectionnum' => new external_value(
                PARAM_INT,
                'Target section number; -1 resolves by exact name match or creates a new one at the end',
                VALUE_DEFAULT,
                -1,
            ),
            'name' => new external_value(PARAM_TEXT, 'Section name used for resolution and update', VALUE_DEFAULT, ''),
            // Absent summary defaults to null ("keep stored value"); an explicit empty string clears it (#63/#64).
            'summary' => new external_value(PARAM_RAW, 'Section summary text (HTML)', VALUE_DEFAULT, null),
            'visible' => new external_value(PARAM_INT, 'Whether the section is visible', VALUE_DEFAULT, 1),
            'modules' => new external_multiple_structure($modulestructure, 'Modules to create in this section', VALUE_DEFAULT, []),
        ], 'Section definition');

        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'ID of the course to populate'),
            'mode' => new external_value(
                PARAM_ALPHA,
                'Population mode: replace (update matched modules in place, delete leftovers) or append',
                VALUE_DEFAULT,
                'replace',
            ),
            'sections' => new external_multiple_structure($sectionstructure, 'Sections with their modules', VALUE_DEFAULT, []),
            'allow_shrink' => new external_value(
                PARAM_BOOL,
                'Allow replacing a quiz with fewer questions than it currently has',
                VALUE_DEFAULT,
                false
            ),
        ]);
    }

    /**
     * Define the result structure returned by the populate_course web service.
     *
     * @return external_single_structure Function result structure.
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the run completed without fatal errors'),
            'courseid' => new external_value(PARAM_INT, 'ID of the populated course'),
            'sectionsprocessed' => new external_value(PARAM_INT, 'Number of sections processed from the request'),
            'modulescreated' => new external_value(PARAM_INT, 'Number of modules successfully created'),
            'modulesupdated' => new external_value(PARAM_INT, 'Number of existing modules updated in place (cmid preserved)'),
            'modulesdeleted' => new external_value(PARAM_INT, 'Number of existing modules deleted (replace mode leftovers)'),
            'modules' => new external_multiple_structure(new external_single_structure([
                'modname' => new external_value(PARAM_ALPHA, 'Module type'),
                'name' => new external_value(PARAM_TEXT, 'Final module name'),
                'action' => new external_value(PARAM_ALPHA, 'created or updated'),
                'cmid' => new external_value(PARAM_INT, 'Course module id (for updated = preserved id)'),
            ]), 'Per-module action report', VALUE_DEFAULT, []),
            'warnings' => new external_warnings(),
        ]);
    }

    /**
     * Populate a course with sections and activities according to the provided schema.
     *
     * @param int $courseid Course ID.
     * @param string $mode 'replace' or 'append'.
     * @param array $sections List of section definition arrays.
     * @param bool $allowshrink When true, permits replacing a quiz with fewer questions.
     * @return array The result payload described by execute_returns().
     */
    public static function execute(
        int $courseid,
        string $mode = 'replace',
        array $sections = [],
        bool $allowshrink = false
    ): array {
        // Reject any mode other than the two supported ones instead of silently
        // falling back to the destructive 'replace' behaviour.
        if (!in_array($mode, ['replace', 'append'], true)) {
            debugging('MCPPopulateCourse unsupported mode: ' . $mode, DEBUG_DEVELOPER);
            return self::failure(
                'populateinvalidmode',
                'mode',
                get_string('populateerror_invalidmode', 'local_mcp'),
            );
        }

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => (int) $courseid,
            'mode' => $mode,
            'sections' => is_array($sections) ? array_values($sections) : [],
            'allow_shrink' => (bool) $allowshrink,
        ]);
        // Everything below works on the validated payload so defaults are always present.
        $courseid = (int) $params['courseid'];
        $mode = (string) $params['mode'];
        $sections = (array) $params['sections'];
        $allowshrink = (bool) $params['allow_shrink'];

        // Verify the caller's token before the course lookup so an invalid token never learns
        // whether a course id exists.
        self::validate_context(\context_system::instance());

        try {
            $course = get_course($courseid);
        } catch (\dml_exception $e) {
            debugging('MCPPopulateCourse course lookup DB failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('populatedb', 'course', get_string('populateerror_db', 'local_mcp'));
        } catch (\moodle_exception $e) {
            // Missing or inaccessible course.
            debugging('MCPPopulateCourse course resolution failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('populatecourseinvalid', 'course', get_string('populateerror_courseinvalid', 'local_mcp'));
        }

        $context = \context_course::instance($courseid);
        self::validate_context($context);
        require_capability('moodle/course:manageactivities', $context);

        // Load all sections once so name resolution works on every database backend.
        try {
            $allsections = course_populator::load_sections($courseid);
        } catch (\dml_exception $e) {
            debugging('MCPPopulateCourse sections DB failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('populatedb', 'sections', get_string('populateerror_db', 'local_mcp'));
        }

        $warnings = [];
        $mode = ($mode === 'append') ? 'append' : 'replace';
        // Section orchestration lives in course_populator so this web service stays a thin layer.
        return course_populator::run_population(
            $course,
            $courseid,
            (array) $sections,
            $mode,
            $allowshrink,
            $allsections,
            $warnings
        );
    }

    /**
     * Return a controlled failure payload for fatal infrastructure errors.
     *
     * @param string $warningcode Warning code identifying the failure.
     * @param string $item Item path affected by the failure.
     * @param string $message Human readable failure message.
     * @return array Controlled failure payload.
     */
    protected static function failure(string $warningcode, string $item, string $message): array {
        return course_populator::failure($warningcode, $item, $message);
    }
}
