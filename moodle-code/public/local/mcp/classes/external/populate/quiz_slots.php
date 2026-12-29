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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/quiz/locallib.php');

/**
 * Quiz slot rebuild helpers extracted from create_quiz::update_quiz().
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quiz_slots {
    /**
     * Replace every slot of a quiz with the requested questions (when rebuild is allowed).
     *
     * @param object $quiz Quiz row (id required; cmid set by caller for quiz_add_quiz_question).
     * @param int $cmid Course module id.
     * @param array $qids Sanitized positive question ids in order.
     * @param array &$warnings Warning list, appended on recoverable per-question failures.
     * @throws \moodle_exception When the final slot layout does not match the request.
     */
    public static function replace(object $quiz, int $cmid, array $qids, array &$warnings): void {
        $quizid = (int) $quiz->id;
        $structure = \mod_quiz\quiz_settings::create($quizid)->get_structure();
        $slotnumbers = array_column($structure->get_slots(), 'slot');
        rsort($slotnumbers);
        foreach ($slotnumbers as $sn) {
            $snapshot = \mod_quiz\quiz_settings::create($quizid)->get_structure();
            $snapshot->remove_slot((int) $sn);
        }

        $quiz->cmid = $cmid;
        foreach ($qids as $qid) {
            try {
                question_require_capability_on($qid, 'use');
                $result = quiz_add_quiz_question($qid, $quiz);
                if ($result === false) {
                    throw new \moodle_exception(
                        'quizstructureblocked',
                        'local_mcp',
                        '',
                        null,
                        get_string('quizstructureblocked', 'local_mcp')
                    );
                }
            } catch (\moodle_exception | \coding_exception $e) {
                debugging(
                    'MCPQuizSlots replace could not attach question ' . $qid . ': ' . $e->getMessage(),
                    DEBUG_DEVELOPER
                );
                $warnings[] = [
                    'warningcode' => 'createquizerrorquestionadd',
                    'item' => 'questionids[' . $qid . ']',
                    'message' => get_string('createquizerror_questionadd', 'local_mcp'),
                ];
            }
        }

        quiz_delete_previews($quiz);

        $finalstructure = \mod_quiz\quiz_settings::create($quizid)->get_structure();
        $finalqids = [];
        foreach ($finalstructure->get_slots() as $slot) {
            if (!empty($slot->questionid) && (int) $slot->questionid > 0) {
                $finalqids[] = (int) $slot->questionid;
            }
        }

        if ($finalqids !== $qids) {
            throw new \moodle_exception(
                'quizstructureblocked',
                'local_mcp',
                '',
                null,
                get_string('quizstructureblocked', 'local_mcp')
            );
        }
    }
}