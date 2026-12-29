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

require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/mod/quiz/classes/quiz_settings.php');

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
     * @throws \moodle_exception quizshrinkblocked when existing questions would be dropped.
     */
    public static function inspect(int $cmid, array $qids, bool $allowshrink): array {
        global $DB;

        try {
            $cm = get_coursemodule_from_id('quiz', $cmid, 0, false, MUST_EXIST);
            $quizid = (int) $cm->instance;
        } catch (\Throwable $e) {
            debugging('MCPQuizPlan inspect lookup failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::blocked();
        }

        $incoming = create_quiz::sanitize_question_ids($qids);
        $hasattempts = quiz_has_attempts($quizid);

        try {
            $structure = \mod_quiz\quiz_settings::create($quizid)->get_structure();
            $slots = $structure->get_slots();
        } catch (\Throwable $e) {
            debugging('MCPQuizPlan inspect structure failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::blocked();
        }

        $existingqids = [];
        $complex = false;
        $haspinned = false;
        $hascustommark = false;

        $sectioncount = $DB->count_records('quiz_sections', ['quizid' => $quizid]);
        if ($sectioncount > 1) {
            $complex = true;
        }

        foreach ($slots as $slot) {
            if (!empty($slot->requireprevious)) {
                $complex = true;
            }
            $slotid = (int) ($slot->id ?? 0);
            if (
                $slotid > 0 && $DB->record_exists('question_set_references', [
                'itemid' => $slotid,
                'component' => 'mod_quiz',
                'questionarea' => 'slot',
                ])
            ) {
                $complex = true;
            }
            $qid = (int) ($slot->questionid ?? 0);
            if ($qid <= 0 || !is_numeric($slot->questionid ?? '')) {
                $complex = true;
                continue;
            }
            $existingqids[] = $qid;
            $defaultmark = (float) $DB->get_field('question', 'defaultmark', ['id' => $qid]);
            if ((float) ($slot->maxmark ?? $defaultmark) !== $defaultmark) {
                $hascustommark = true;
            }
            $ref = $DB->get_record('question_references', [
                'component' => 'mod_quiz',
                'questionarea' => 'slot',
                'itemid' => $slotid,
            ]);
            if ($ref && $ref->version !== null && (string) $ref->version !== '') {
                $haspinned = true;
            }
        }

        if ($incoming === []) {
            return ['action' => 'keep', 'preserveattempts' => $hasattempts, 'complex' => $complex];
        }

        foreach ($incoming as $qid) {
            if (!$DB->record_exists('question', ['id' => $qid])) {
                return self::blocked();
            }
            try {
                question_require_capability_on($qid, 'use');
            } catch (\Throwable $e) {
                return self::blocked();
            }
        }

        if (!self::has_unique_bank_entries($incoming)) {
            return self::blocked();
        }

        if ($existingqids === $incoming) {
            return ['action' => 'keep', 'preserveattempts' => $hasattempts];
        }

        $lost = array_values(array_diff($existingqids, $incoming));
        if ($lost !== [] && !$allowshrink) {
            throw new \moodle_exception(
                'quizshrinkblocked',
                'local_mcp',
                '',
                (object) ['existing' => count($existingqids), 'incoming' => count($incoming)]
            );
        }

        if ($hasattempts) {
            return self::blocked();
        }

        if ($complex || $haspinned || $hascustommark) {
            return self::blocked();
        }

        self::check_count(count($existingqids), $incoming, $allowshrink);

        return ['action' => 'rebuild', 'preserveattempts' => false];
    }

    /**
     * Whether every question id maps to a distinct question bank entry.
     *
     * quiz_add_quiz_question() refuses a second slot for the same entry even when the
     * question ids themselves differ (two versions of one bank record).
     *
     * @param array $qids Sanitized positive question ids.
     * @return bool
     */
    public static function has_unique_bank_entries(array $qids): bool {
        $seen = [];
        foreach ($qids as $qid) {
            $qid = (int) $qid;
            if ($qid <= 0) {
                return false;
            }
            try {
                $entry = get_question_bank_entry($qid);
            } catch (\Throwable $e) {
                debugging('MCPQuizPlan bank entry lookup failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
                return false;
            }
            if (empty($entry->id)) {
                return false;
            }
            $entryid = (int) $entry->id;
            if (isset($seen[$entryid])) {
                return false;
            }
            $seen[$entryid] = true;
        }
        return true;
    }

    /**
     * Compare the live quiz slots with the planned question list.
     *
     * Count, order and bank-entry identity must match. Slot question ids may resolve to the
     * latest version because quiz_add_quiz_question() stores version=null.
     *
     * @param int $quizid Quiz instance id.
     * @param array $qids Planned sanitized question ids in order.
     * @return bool
     */
    public static function slots_match_plan(int $quizid, array $qids): bool {
        try {
            $slots = array_values(\mod_quiz\quiz_settings::create($quizid)->get_structure()->get_slots());
        } catch (\Throwable $e) {
            debugging('MCPQuizPlan slot snapshot failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return false;
        }
        if (count($slots) !== count($qids)) {
            return false;
        }
        foreach ($qids as $index => $qid) {
            $slot = $slots[$index];
            try {
                $plannedentry = get_question_bank_entry((int) $qid);
            } catch (\Throwable $e) {
                debugging('MCPQuizPlan planned entry lookup failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
                return false;
            }
            $slotentryid = (int) ($slot->questionbankentryid ?? 0);
            if ($slotentryid <= 0 && !empty($slot->questionid) && is_numeric($slot->questionid)) {
                try {
                    $slotentryid = (int) get_question_bank_entry((int) $slot->questionid)->id;
                } catch (\Throwable $e) {
                    debugging('MCPQuizPlan slot entry lookup failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
                    return false;
                }
            }
            if ($slotentryid <= 0 || $slotentryid !== (int) $plannedentry->id) {
                return false;
            }
        }
        return true;
    }

    /**
     * Blocked classification payload.
     *
     * @return array
     */
    protected static function blocked(): array {
        return [
            'action' => 'blocked',
            'errorcode' => 'quizstructureblocked',
            'message' => get_string('quizstructureblocked', 'local_mcp'),
        ];
    }
}
