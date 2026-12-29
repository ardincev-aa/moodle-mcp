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

use local_mcp\external\create_quiz;

defined('MOODLE_INTERNAL') || die();

/**
 * Quiz structure inspection and guards for populate / create_quiz.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quiz_plan {
    /**
     * Refuse shrinking a populated quiz unless explicitly allowed.
     *
     * @param int $existing Number of existing slots.
     * @param array $qids Incoming sanitized question ids (may be empty).
     * @param bool $allowshrink When true, permits replacing with fewer questions.
     * @throws \moodle_exception With errorcode quizshrinkblocked when the shrink is refused.
     */
    public static function check_count(int $existing, array $qids, bool $allowshrink): void {
        $incomingcount = count($qids);
        if ($qids !== [] && $existing > 0 && $incomingcount < $existing && !$allowshrink) {
            throw new \moodle_exception(
                'quizshrinkblocked',
                'local_mcp',
                '',
                (object) ['existing' => $existing, 'incoming' => $incomingcount]
            );
        }
    }

    /**
     * Classify how the quiz slot list should be handled for an update.
     *
     * @param int $cmid Course module id of the quiz.
     * @param array $qids Raw question id list from the schema.
     * @param bool $allowshrink When true, permits slot changes that drop questions.
     * @return array Keys: action (keep|rebuild|blocked), optional errorcode/message for blocked.
     */
    public static function inspect(int $cmid, array $qids, bool $allowshrink): array {
        global $DB;

        try {
            $cm = get_coursemodule_from_id('quiz', $cmid, 0, false, MUST_EXIST);
            $quizid = (int) $cm->instance;
        } catch (\Throwable $e) {
            debugging('MCPQuizPlan inspect lookup failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [
                'action' => 'blocked',
                'errorcode' => 'quizstructureblocked',
                'message' => get_string('quizstructureblocked', 'local_mcp'),
            ];
        }

        $incoming = create_quiz::sanitize_question_ids($qids);
        $hasattempts = quiz_has_attempts($quizid);

        try {
            $structure = \mod_quiz\quiz_settings::create($quizid)->get_structure();
            $slots = $structure->get_slots();
        } catch (\Throwable $e) {
            debugging('MCPQuizPlan inspect structure failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [
                'action' => 'blocked',
                'errorcode' => 'quizstructureblocked',
                'message' => get_string('quizstructureblocked', 'local_mcp'),
            ];
        }

        $existingqids = [];
        foreach ($slots as $slot) {
            if (!empty($slot->questionid) && (int) $slot->questionid > 0) {
                $existingqids[] = (int) $slot->questionid;
                continue;
            }
            // Random slots, section headers and other non-fixed slots cannot be rebuilt safely.
            return [
                'action' => 'blocked',
                'errorcode' => 'quizstructureblocked',
                'message' => get_string('quizstructureblocked', 'local_mcp'),
            ];
        }

        // Empty input keeps the current composition (populate idempotent runs).
        if ($incoming === []) {
            return ['action' => 'keep', 'preserveattempts' => $hasattempts];
        }

        foreach ($incoming as $qid) {
            if (!$DB->record_exists('question', ['id' => $qid])) {
                return [
                    'action' => 'blocked',
                    'errorcode' => 'quizstructureblocked',
                    'message' => get_string('quizstructureblocked', 'local_mcp'),
                ];
            }
            try {
                question_require_capability_on($qid, 'use');
            } catch (\Throwable $e) {
                return [
                    'action' => 'blocked',
                    'errorcode' => 'quizstructureblocked',
                    'message' => get_string('quizstructureblocked', 'local_mcp'),
                ];
            }
        }

        if ($existingqids === $incoming) {
            return ['action' => 'keep', 'preserveattempts' => $hasattempts];
        }

        if ($hasattempts) {
            // Metadata may still change; slots are frozen when attempt data exists.
            return ['action' => 'keep', 'preserveattempts' => true];
        }

        $existingcount = count($existingqids);
        $incomingcount = count($incoming);

        try {
            self::check_count($existingcount, $incoming, $allowshrink);
        } catch (\moodle_exception $e) {
            throw $e;
        }

        $losesquestions = $incomingcount < $existingcount
            || ($incomingcount === $existingcount && $existingqids !== $incoming);
        if ($losesquestions && !$allowshrink) {
            return [
                'action' => 'blocked',
                'errorcode' => 'quizstructureblocked',
                'message' => get_string('quizstructureblocked', 'local_mcp'),
            ];
        }

        return ['action' => 'rebuild', 'preserveattempts' => false];
    }
}