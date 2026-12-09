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

namespace local_mcpquiz\external;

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
 *
 * @package    local_mcpquiz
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

    /** @return external_function_parameters Function parameters definition. */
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

    /** @return external_single_structure Function result structure. */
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
     * @param array<int,int> $questionids Question ids to attach.
     * @param float $maxgrade Maximum activity grade.
     * @return array {success, quizid, cmid, url, addedcount, warnings}
     */
    public static function execute(int $courseid, string $name, string $intro = '', int $section = 1,
            array $questionids = [], float $maxgrade = 10.0): array {
        global $DB;

        self::validate_parameters(self::execute_parameters(), [
            'courseid' => (int) $courseid,
            'name' => is_string($name) ? trim((string) $name) : '',
            'intro' => is_string($intro) ? (string) $intro : '',
            'section' => (int) $section,
            'questionids' => array_values(array_map('intval', is_array($questionids) ? $questionids : [])),
            'maxgrade' => (float) $maxgrade,
        ]);

        $name = trim($name);
        if ($name === '') {
            return self::failure('createquizfailed', 'name', get_string('createquizerror_emptyname', 'local_mcpquiz'));
        }

        // Resolve the course with a controlled failure instead of letting a raw exception escape.
        try {
            $course = get_course($courseid);
        } catch (\dml_missing_record_exception $e) {
            // Course does not exist: report it as an invalid course, not a database error.
            error_log('MCPQuizCreateQuiz course not found: ' . $e->getMessage());
            return self::failure('createquizfailed', 'course', get_string('createquizerror_courseinvalid', 'local_mcpquiz'));
        } catch (\dml_exception $e) {
            error_log('MCPQuizCreateQuiz course lookup DB failure: ' . $e->getMessage());
            return self::failure('createquizfailed', 'course', get_string('createquizerror_db', 'local_mcpquiz'));
        } catch (\moodle_exception $e) {
            // Moodle's own exceptions carry safe, user-facing messages.
            error_log('MCPQuizCreateQuiz course resolution failure: ' . $e->getMessage());
            return self::failure('createquizfailed', 'course', get_string('createquizerror_courseinvalid', 'local_mcpquiz'));
        }

        $context = \context_course::instance($courseid);
        self::validate_context($context);
        require_capability('moodle/course:manageactivities', $context);
        require_capability('mod/quiz:addinstance', $context);

        try {
            $module = $DB->get_record('modules', ['name' => 'quiz'], '*', MUST_EXIST);
        } catch (\dml_missing_record_exception $e) {
            // Quiz module disabled or uninstalled in this site.
            error_log('MCPQuizCreateQuiz quiz module record missing: ' . $e->getMessage());
            return self::failure('createquizfailed', 'course', get_string('createquizerror_unknown', 'local_mcpquiz'));
        } catch (\dml_exception $e) {
            error_log('MCPQuizCreateQuiz modules lookup DB failure: ' . $e->getMessage());
            return self::failure('createquizfailed', 'course', get_string('createquizerror_db', 'local_mcpquiz'));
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
            // add_moduleinfo() syncs the grade item idnumber from this field; keep it
            // explicit so the property is always defined (no PHP undefined-property notice).
            'cmidnumber' => '',
        ]);

        try {
            $mod = add_moduleinfo($moduleinfo, $course);
        } catch (\dml_exception $e) {
            // Database failures may contain SQL and data: log the details, expose only a generic message.
            error_log('MCPQuizCreateQuiz DB failure while creating module: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            return self::failure('createquizfailed', 'course', get_string('createquizerror_db', 'local_mcpquiz'));
        } catch (\moodle_exception $e) {
            // Moodle exceptions carry sanitized, user-facing messages.
            error_log('MCPQuizCreateQuiz module creation failure: ' . get_class($e) . ': "' . $e->getMessage()
                . '" @ ' . $e->getFile() . ':' . $e->getLine());
            return self::failure('createquizfailed', 'course', $e->getMessage());
        }

        $quizid = (int) $mod->instance;
        $cmid = (int) $mod->coursemodule;
        $warnings = [];
        $addedcount = 0;

        try {
            // quiz_add_quiz_question() requires the cmid on the record it receives.
            $quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
            $quiz->cmid = $cmid;
            foreach (self::sanitize_question_ids($questionids) as $qid) {
                try {
                    // Enforce per-question capability: only questions the user is allowed
                    // to use may be attached, preventing cross-course/bank question theft.
                    question_require_capability_on($qid, 'use');
                    // quiz_add_quiz_question() returns false only when the question is
                    // already present in the quiz, and null when it was attached successfully.
                    if (quiz_add_quiz_question($qid, $quiz) !== false) {
                        $addedcount++;
                    }
                } catch (\moodle_exception | \coding_exception $e) {
                    // A single bad question id (e.g. random type, missing record, no 'use'
                    // capability) must not break the whole quiz: log it and continue so the
                    // caller learns what happened per id.
                    error_log('MCPQuizCreateQuiz could not attach question ' . $qid . ': ' . $e->getMessage());
                    $warnings[] = [
                        'warningcode' => 'createquizerrorquestionadd',
                        'item' => 'questionids[' . $qid . ']',
                        'message' => get_string('createquizerror_questionadd', 'local_mcpquiz'),
                    ];
                }
            }

            // Recompute sumgrades with the modern API, then refresh the activity grade item to match.
            \mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades();
            $quiz = $DB->get_record('quiz', ['id' => $quizid]);
            if ($quiz !== false) {
                // quiz_grade_item_update() reads the activity grade from the freshly loaded record.
                $quiz->cmid = $cmid;
                quiz_grade_item_update($quiz);
            }
        } catch (\dml_exception $e) {
            error_log('MCPQuizCreateQuiz DB failure while attaching questions: ' . $e->getMessage());
            return self::failure('createquizfailed', 'course', get_string('createquizerror_db', 'local_mcpquiz'));
        } catch (\moodle_exception $e) {
            error_log('MCPQuizCreateQuiz post-creation failure: ' . get_class($e) . ': "' . $e->getMessage() . '"');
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

