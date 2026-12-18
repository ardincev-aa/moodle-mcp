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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/mod/quiz/classes/quiz_settings.php');

/**
 * Web service function to create a Quiz activity in a course and attach questions to it.
 *
 * The module is created through the core modlib API (add_moduleinfo()) so all standard
 * actions happen: section placement, grade item setup, completion tracking and events.
 * Questions are attached one by one with quiz_add_quiz_question(); each failure is captured
 * as a warning instead of aborting the whole creation, since the quiz itself is already valid.
 * This class also hosts update_quiz(), the in-place quiz update path used by populate_course.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class create_quiz extends external_api {
    /**
     * Default quiz settings, copied from mod_quiz_generator::create_instance() so that the
     * instance created via add_moduleinfo() satisfies every field quiz_process_options() reads.
     *
     * @return array Quiz record defaults keyed by db field name.
     */
    protected static function default_quiz_settings(): array {
        return [
            'timeopen' => 0,
            'timeclose' => 0,
            'preferredbehaviour' => 'deferredfeedback',
            'attempts' => 0,
            'attemptonlast' => 0,
            'grademethod' => QUIZ_GRADEHIGHEST,
            'decimalpoints' => 2,
            'questiondecimalpoints' => -1,
            // Review options after the attempt closes.
            'attemptduring' => 1,
            'correctnessduring' => 1,
            'maxmarksduring' => 1,
            'marksduring' => 1,
            'specificfeedbackduring' => 1,
            'generalfeedbackduring' => 1,
            'rightanswerduring' => 1,
            // The generator keeps overall feedback off while the attempt is in progress.
            'overallfeedbackduring' => 0,
            'attemptimmediately' => 1,
            'correctnessimmediately' => 1,
            'maxmarksimmediately' => 1,
            'marksimmediately' => 1,
            'specificfeedbackimmediately' => 1,
            'generalfeedbackimmediately' => 1,
            'rightanswerimmediately' => 1,
            'overallfeedbackimmediately' => 1,
            'attemptopen' => 1,
            'correctnessopen' => 1,
            'maxmarksopen' => 1,
            'marksopen' => 1,
            'specificfeedbackopen' => 1,
            'generalfeedbackopen' => 1,
            'rightansweropen' => 1,
            'overallfeedbackopen' => 1,
            'attemptclosed' => 1,
            'correctnessclosed' => 1,
            'maxmarksclosed' => 1,
            'marksclosed' => 1,
            'specificfeedbackclosed' => 1,
            'generalfeedbackclosed' => 1,
            'rightanswerclosed' => 1,
            'overallfeedbackclosed' => 1,
            // New page after each question: the site default used by mod/quiz settings.
            'questionsperpage' => 1,
            'shuffleanswers' => 1,
            // Recomputed from the added questions below.
            'sumgrades' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
            'timelimit' => 0,
            'overduehandling' => 'autosubmit',
            'graceperiod' => 86400,
            'quizpassword' => '',
            'subnet' => '',
            'browsersecurity' => '',
            'delay1' => 0,
            'delay2' => 0,
            'showuserpicture' => 0,
            'showblocks' => 0,
            'navmethod' => QUIZ_NAVMETHOD_FREE,
        ];
    }

    /**
     * Describe the parameters accepted by this external function.
     *
     * @return external_function_parameters Function parameters definition.
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'ID of the course to create the quiz in'),
            'name' => new external_value(PARAM_TEXT, 'Name (title) of the quiz activity'),
            'intro' => new external_value(PARAM_RAW, 'Quiz description text', VALUE_DEFAULT, ''),
            'section' => new external_value(PARAM_INT, 'Course section number to place the quiz in', VALUE_DEFAULT, 1),
            'questionids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Question id'),
                'IDs of existing questions to attach to the quiz',
                VALUE_DEFAULT,
                [],
            ),
            'maxgrade' => new external_value(PARAM_FLOAT, 'Maximum grade for the quiz activity', VALUE_DEFAULT, 10.0),
        ]);
    }

    /**
     * Describe the structure of the value returned by execute().
     *
     * @return external_single_structure Function result structure.
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the quiz was created without fatal errors'),
            'quizid' => new external_value(PARAM_INT, 'ID of the created quiz instance (mdl_quiz.id)'),
            'cmid' => new external_value(PARAM_INT, 'ID of the course module record (mdl_course_modules.id)'),
            'url' => new external_value(PARAM_URL, 'Direct URL to view the created quiz'),
            'addedcount' => new external_value(PARAM_INT, 'Number of questions successfully attached to the quiz'),
            'warnings' => new external_warnings(),
        ]);
    }


    /**
     * Create a Quiz activity in the course and attach existing questions to it.
     *
     * @param int $courseid Course ID.
     * @param string $name Quiz title.
     * @param string $intro Optional description text.
     * @param int $section Section number for placement (0 = top section).
     * @param array $questionids Question ids to attach.
     * @param float $maxgrade Maximum activity grade.
     * @return array {success, quizid, cmid, url, addedcount, warnings}
     */
    public static function execute(
        int $courseid,
        string $name,
        string $intro = '',
        int $section = 1,
        array $questionids = [],
        float $maxgrade = 10.0
    ): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => (int) $courseid,
            'name' => is_string($name) ? trim((string) $name) : '',
            'intro' => is_string($intro) ? (string) $intro : '',
            'section' => (int) $section,
            'questionids' => array_values(array_map('intval', is_array($questionids) ? $questionids : [])),
            'maxgrade' => (float) $maxgrade,
        ]);

        $courseid = (int) $params['courseid'];
        $name = (string) $params['name'];
        $intro = (string) $params['intro'];
        $section = (int) $params['section'];
        $questionids = (array) $params['questionids'];
        $maxgrade = (float) $params['maxgrade'];
        if ($name === '') {
            return self::failure('createquizfailed', 'name', get_string('createquizerror_emptyname', 'local_mcp'));
        }

        // Verify the caller's token before the course lookup so an invalid token never learns
        // whether a course id exists.
        self::validate_context(\context_system::instance());

        // Resolve the course with a controlled failure instead of letting a raw exception escape.
        try {
            $course = get_course($courseid);
        } catch (\dml_missing_record_exception $e) {
            // Course does not exist: report it as an invalid course, not a database error.
            debugging('MCPCreateQuiz course not found: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('createquizfailed', 'course', get_string('createquizerror_courseinvalid', 'local_mcp'));
        } catch (\dml_exception $e) {
            debugging('MCPCreateQuiz course lookup DB failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('createquizfailed', 'course', get_string('createquizerror_db', 'local_mcp'));
        } catch (\moodle_exception $e) {
            // Moodle's own exceptions carry safe, user-facing messages.
            debugging('MCPCreateQuiz course resolution failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('createquizfailed', 'course', get_string('createquizerror_courseinvalid', 'local_mcp'));
        }

        $context = \context_course::instance($courseid);
        self::validate_context($context);
        require_capability('moodle/course:manageactivities', $context);
        require_capability('mod/quiz:addinstance', $context);

        try {
            $module = $DB->get_record('modules', ['name' => 'quiz'], '*', MUST_EXIST);
        } catch (\dml_missing_record_exception $e) {
            // Quiz module disabled or uninstalled in this site.
            debugging('MCPCreateQuiz quiz module record missing: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('createquizfailed', 'course', get_string('createquizerror_unknown', 'local_mcp'));
        } catch (\dml_exception $e) {
            debugging('MCPCreateQuiz modules lookup DB failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('createquizfailed', 'course', get_string('createquizerror_db', 'local_mcp'));
        }

        // Build the full moduleinfo object exactly like mod/quiz/mod_form.php submission does.
        $moduleinfo = (object) array_merge(self::default_quiz_settings(), [
            'modulename' => 'quiz',
            'module' => (int) $module->id,
            'name' => trim($name),
            'intro' => $intro,
            'introformat' => FORMAT_HTML,
            'section' => max(0, (int) $section),
            'visible' => 1,
            // No groups: the whole class sees one shared quiz.
            'groupmode' => 0,
            'groupingid' => 0,
            'completion' => COMPLETION_DISABLED,
            'completionview' => COMPLETION_VIEW_NOT_REQUIRED,
            'completionexpected' => 0,
            'grade' => max(0.0, (float) $maxgrade),
            // Note: add_moduleinfo() syncs the grade item idnumber from this field; keep it
            // explicit so the property is always defined (no PHP undefined-property notice).
            'cmidnumber' => '',
        ]);

        try {
            $mod = add_moduleinfo($moduleinfo, $course);
        } catch (\dml_exception $e) {
            // Database failures may contain SQL and data: log the details, expose only a generic message.
            debugging(
                'MCPCreateQuiz DB failure while creating module: ' . $e->getMessage() . "\n" . $e->getTraceAsString(),
                DEBUG_DEVELOPER
            );
            return self::failure('createquizfailed', 'course', get_string('createquizerror_db', 'local_mcp'));
        } catch (\moodle_exception $e) {
            // Moodle exceptions carry sanitized, user-facing messages.
            debugging(
                'MCPCreateQuiz module creation failure: ' . get_class($e) . ': "' . $e->getMessage()
                    . '" @ ' . $e->getFile() . ':' . $e->getLine(),
                DEBUG_DEVELOPER
            );
            return self::failure('createquizfailed', 'course', $e->getMessage());
        }

        $quizid = (int) $mod->instance;
        $cmid = (int) $mod->coursemodule;
        $warnings = [];
        $addedcount = 0;

        try {
            // Note: quiz_add_quiz_question() requires the cmid on the record it receives.
            $quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
            $quiz->cmid = $cmid;
            foreach (self::sanitize_question_ids($questionids) as $qid) {
                try {
                    // Enforce per-question capability: only questions the user is allowed
                    // to use may be attached, preventing cross-course/bank question theft.
                    question_require_capability_on($qid, 'use');
                    // Note: quiz_add_quiz_question() returns false only when the question is
                    // already present in the quiz, and null when it was attached successfully.
                    if (quiz_add_quiz_question($qid, $quiz) !== false) {
                        $addedcount++;
                    }
                } catch (\moodle_exception | \coding_exception $e) {
                    // A single bad question id (e.g. random type, missing record, no 'use'
                    // capability) must not break the whole quiz: log it and continue so the
                    // caller learns what happened per id.
                    debugging('MCPCreateQuiz could not attach question ' . $qid . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
                    $warnings[] = [
                        'warningcode' => 'createquizerrorquestionadd',
                        'item' => 'questionids[' . $qid . ']',
                        'message' => get_string('createquizerror_questionadd', 'local_mcp'),
                    ];
                }
            }

            // Recompute sumgrades with the modern API, then refresh the activity grade item to match.
            \mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades();
            $quiz = $DB->get_record('quiz', ['id' => $quizid]);
            if ($quiz !== false) {
                // Note: quiz_grade_item_update() reads the activity grade from the freshly loaded record.
                $quiz->cmid = $cmid;
                quiz_grade_item_update($quiz);
            }
        } catch (\dml_exception $e) {
            debugging('MCPCreateQuiz DB failure while attaching questions: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('createquizfailed', 'course', get_string('createquizerror_db', 'local_mcp'));
        } catch (\moodle_exception $e) {
            debugging(
                'MCPCreateQuiz post-creation failure: ' . get_class($e) . ': "' . $e->getMessage() . '"',
                DEBUG_DEVELOPER
            );
            return self::failure('createquizfailed', 'course', $e->getMessage());
        }

        $url = new \moodle_url('/mod/quiz/view.php', ['id' => $cmid]);
        return [
            'success' => true,
            'quizid' => $quizid,
            'cmid' => $cmid,
            'url' => $url->out(false),
            'addedcount' => $addedcount,
            'warnings' => $warnings,
        ];
    }

    /**
     * Update an existing Quiz activity in place, preserving its cmid and instance id.
     *
     * Module metadata (name/intro) is refreshed through update_moduleinfo(); question slots are
     * rebuilt only when the quiz has no attempts yet, because remove_slot() refuses to delete a
     * slot that already holds attempt data. Sumgrades are recomputed with the modern grade
     * calculator and the activity grade item is synced afterwards.
     *
     * @param int $courseid Course ID owning the quiz module.
     * @param int $cmid Existing course module id to update in place.
     * @param string $name New quiz title.
     * @param string $intro Optional description text.
     * @param array $questionids Question ids to attach after rebuilding the slots.
     * @param float $maxgrade Maximum activity grade; defaults to 10.0 (the Python schema always serializes a concrete value).
     * @param int $visible Desired module visibility (0 or 1); -1 keeps the current visibility.
     * @param bool $allowshrink When true, permits replacing a populated quiz with fewer questions.
     * @return array {success, quizid, cmid, warnings}
     * @throws \required_capability_exception When the caller cannot edit activities or manage this quiz.
     * @throws \moodle_exception With errorcode quizshrinkblocked when the question list would shrink
     * the quiz and $allowshrink is false.
     */
    public static function update_quiz(
        int $courseid,
        int $cmid,
        string $name,
        string $intro = '',
        array $questionids = [],
        float $maxgrade = 10.0,
        int $visible = -1,
        bool $allowshrink = false
    ): array {
        global $DB;

        // Authorisation first: the caller must be allowed to edit activities in this course.
        try {
            $context = \context_course::instance($courseid);
        } catch (\Throwable $e) {
            debugging('MCPCreateQuiz update context failure: ' . get_class($e) . ': "' . $e->getMessage() . '"', DEBUG_DEVELOPER);
            return self::update_failure(
                'populatequizupdatefailed',
                'course',
                get_string('populateerror_quizupdatefailed', 'local_mcp')
            );
        }
        self::validate_context($context);
        require_capability('moodle/course:manageactivities', $context);

        $name = trim($name);
        if ($name === '') {
            return self::update_failure(
                'populatequizupdatefailed',
                'name',
                get_string('populateerror_quizupdatefailed', 'local_mcp')
            );
        }

        try {
            $course = get_course($courseid);
            $cm = get_coursemodule_from_id('quiz', $cmid, $courseid, false, MUST_EXIST);
            $quiz = $DB->get_record('quiz', ['id' => (int) $cm->instance], '*', MUST_EXIST);
        } catch (\Throwable $e) {
            debugging('MCPCreateQuiz update lookup failure: ' . get_class($e) . ': "' . $e->getMessage() . '"', DEBUG_DEVELOPER);
            return self::update_failure(
                'populatequizupdatefailed',
                'course',
                get_string('populateerror_quizupdatefailed', 'local_mcp')
            );
        }

        $warnings = [];

        // Note: mod/quiz:manage is declared for CONTEXT_MODULE only, so it must be checked at module level.
        require_capability('mod/quiz:manage', \context_module::instance((int) $cm->id));

        // Refresh the module metadata in place: cmid and instance stay untouched.
        try {
            // Note: get_moduleinfo_data() returns a five-element list: cm, context, module, data, cw.
            [$cm, $context, $module, $data, $cw] = get_moduleinfo_data($cm, $course);
            $data->name = $name;
            $data->intro = $intro;
            $data->introformat = FORMAT_HTML;
            $data->introeditor = ['text' => $intro, 'format' => FORMAT_HTML, 'itemid' => 0];
            // Note: quiz_process_options() reads the form field name "quizpassword" and writes it back
            // to the "password" column, so map the stored column into the expected form key.
            $data->quizpassword = (string) ($data->password ?? '');
            // Apply the requested visibility when given; otherwise keep the current one.
            $data->visible = $visible >= 0 ? max(0, min(1, $visible)) : (int) $cm->visible;
            // Note: get_moduleinfo_data() renders grade_item.gradepass with format_float(), which is
            // locale aware ("0,00" on a Russian site). update_moduleinfo() then writes that string
            // straight back into the numeric column and PostgreSQL rejects the comma with a
            // dml_write_exception. Drop the field: this operation never changes gradepass.
            self::strip_localised_grade_fields($data);

            update_moduleinfo($cm, $data, $course);
        } catch (\Throwable $e) {
            // Note: dml_exception::$debuginfo holds the raw driver error: without it a dml_write_exception
            // is indistinguishable from a capability or validation failure in the logs.
            $detail = self::describe_db_error($e);
            debugging(
                'MCPCreateQuiz update_moduleinfo failure: ' . get_class($e) . ': "'
                    . $e->getMessage() . '"' . $detail,
                DEBUG_DEVELOPER
            );
            return self::update_failure(
                'populatequizupdatefailed',
                $name,
                get_string('populateerror_quizupdatefailed', 'local_mcp') . $detail
            );
        }

        // Rebuild the question slots only when no attempt data would be destroyed.
        try {
            if (!quiz_has_attempts((int) $quiz->id)) {
                $structure = \mod_quiz\quiz_settings::create((int) $quiz->id)->get_structure();
                $qids = self::sanitize_question_ids($questionids);
                // Truncation gate: replacing a populated quiz with fewer questions silently destroys
                // slots, so refuse unless the caller explicitly allows the shrink.
                $existingcount = count(array_column($structure->get_slots(), 'slot'));
                $incomingcount = count($qids);
                if (
                    $qids !== [] && $existingcount > 0 && $incomingcount < $existingcount
                    && !$allowshrink
                ) {
                    throw new \moodle_exception(
                        'quizshrinkblocked',
                        'local_mcp',
                        '',
                        (object) ['existing' => $existingcount, 'incoming' => $incomingcount]
                    );
                }
                // An empty question list must not wipe an existing quiz: keep the current slots.
                if ($qids !== []) {
                    $slotnumbers = array_column($structure->get_slots(), 'slot');
                    rsort($slotnumbers);
                    foreach ($slotnumbers as $sn) {
                        // Note: remove_slot() mutates the in-memory structure (it shifts the remaining
                        // slots and drops question metadata), so take a fresh snapshot for every removal
                        // instead of reusing one and hitting stale question keys.
                        $snapshot = \mod_quiz\quiz_settings::create((int) $quiz->id)->get_structure();
                        $snapshot->remove_slot((int) $sn);
                    }
                }

                $quiz->cmid = (int) $cmid;
                foreach ($qids as $qid) {
                    try {
                        // Enforce per-question capability: only questions the user is allowed to use.
                        question_require_capability_on($qid, 'use');
                        quiz_add_quiz_question($qid, $quiz);
                    } catch (\moodle_exception | \coding_exception $e) {
                        debugging(
                            'MCPCreateQuiz update could not attach question ' . $qid . ': ' . $e->getMessage(),
                            DEBUG_DEVELOPER
                        );
                        $warnings[] = [
                            'warningcode' => 'createquizerrorquestionadd',
                            'item' => 'questionids[' . $qid . ']',
                            'message' => get_string('createquizerror_questionadd', 'local_mcp'),
                        ];
                    }
                }
            } else {
                // Attempts exist: slots cannot be rebuilt safely, only settings were updated.
                $warnings[] = [
                    'warningcode' => 'populatequizattempts',
                    'item' => $name,
                    'message' => get_string('populateerror_quizattempts', 'local_mcp'),
                ];
            }

            // Recompute sumgrades with the modern API, then refresh the activity grade item to match.
            \mod_quiz\quiz_settings::create((int) $quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
            // Apply the requested maximum grade; update_quiz_maximum_grade() no-ops when unchanged.
            \mod_quiz\quiz_settings::create((int) $quiz->id)->get_grade_calculator()
                ->update_quiz_maximum_grade(max(0.0, (float) $maxgrade));
            $quiz = $DB->get_record('quiz', ['id' => (int) $quiz->id]);
            if ($quiz !== false) {
                // Note: quiz_grade_item_update() reads the activity grade from the freshly loaded record.
                $quiz->cmid = (int) $cmid;
                quiz_grade_item_update($quiz);
            }
        } catch (\Throwable $e) {
            // The truncation gate is a hard refusal: let it propagate so the caller can reject
            // the whole request instead of reporting a generic update failure.
            if ($e instanceof \moodle_exception && $e->errorcode === 'quizshrinkblocked') {
                throw $e;
            }
            debugging(
                'MCPCreateQuiz update slot/grade failure: ' . get_class($e) . ': "' . $e->getMessage() . '"',
                DEBUG_DEVELOPER
            );
            return self::update_failure(
                'populatequizupdatefailed',
                $name,
                get_string('populateerror_quizupdatefailed', 'local_mcp')
            );
        }

        return [
            'success' => true,
            'quizid' => (int) $quiz->id,
            'cmid' => (int) $cmid,
            'warnings' => $warnings,
        ];
    }

    /**
     * Build a failed update result carrying a single warning.
     *
     * @param string $code Warning code, safe for client apps to match on.
     * @param string $item Name of the item the warning relates to.
     * @param string $message Human readable message explaining the warning.
     * @return array Result payload with success=false and zeroed identifiers.
     */
    protected static function update_failure(string $code, string $item, string $message): array {
        return [
            'success' => false,
            'quizid' => 0,
            'cmid' => 0,
            'warnings' => [['warningcode' => $code, 'item' => $item, 'message' => $message]],
        ];
    }

    /**
     * Remove locale formatted grade fields that get_moduleinfo_data() adds to the module data.
     *
     * @param object $data Module data built for update_moduleinfo().
     * @return void
     */
    protected static function strip_localised_grade_fields(object $data): void {
        \local_mcp\content_helper::strip_localised_grade_fields($data);
    }

    /**
     * Render the driver level detail of a database exception for logs and warnings.
     *
     * @param \Throwable $exception Caught exception.
     * @return string Empty string for non-database failures, otherwise " | <driver detail>".
     */
    protected static function describe_db_error(\Throwable $exception): string {
        if (!$exception instanceof \dml_exception) {
            return '';
        }
        $info = trim((string) ($exception->debuginfo ?? ''));
        if ($info === '') {
            $info = trim((string) ($exception->error ?? ''));
        }
        $info = \core_text::substr(preg_replace('/\s+/u', ' ', $info), 0, 300);
        return $info === '' ? '' : ' | ' . $info;
    }

    /**
     * Deduplicate and clean up the incoming question ids.
     *
     * @param mixed $questionids Raw parameter value from validate_parameters().
     * @return list<int> Unique positive question ids in stable order.
     */
    protected static function sanitize_question_ids(mixed $questionids): array {
        if (!is_array($questionids)) {
            return [];
        }
        $result = [];
        foreach ($questionids as $qid) {
            $id = (int) $qid;
            if ($id > 0 && !isset($result[$id])) {
                // Keyed by id for cheap uniqueness checks.
                $result[$id] = $id;
            }
        }
        return array_values($result);
    }

    /**
     * Build a failed result carrying a single warning.
     *
     * @param string $code Warning code, safe for client apps to match on.
     * @param string $item Name of the item the warning relates to.
     * @param string $message Human readable message explaining the warning.
     * @return array Result payload with success=false and zeroed identifiers.
     */
    protected static function failure(string $code, string $item, string $message): array {
        return [
            'success' => false,
            'quizid' => 0,
            'cmid' => 0,
            'url' => '',
            'addedcount' => 0,
            'warnings' => [['warningcode' => $code, 'item' => $item, 'message' => $message]],
        ];
    }
}
