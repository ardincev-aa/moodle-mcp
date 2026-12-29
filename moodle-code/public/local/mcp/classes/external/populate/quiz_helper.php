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

/**
 * Quiz delegation helper extracted from populate_course.
 *
 * Wraps create_quiz::execute()/update_quiz() for the populate_course flow: it turns a
 * failed delegated call into a warning instead of aborting the run, while capability
 * rejections and the quizshrinkblocked truncation gate still propagate to the caller.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quiz_helper {
    /**
     * Create a quiz activity in the given section.
     *
     * Creation is delegated to create_quiz::execute() so the quiz logic (instance, grade item and
     * question slots) lives in a single place; a delegation failure is reported as a warning so the
     * remaining modules of the request are still processed.
     *
     * @param object $course Course record.
     * @param object $section Target section record.
     * @param string $name Quiz name.
     * @param string $intro Quiz intro (HTML).
     * @param array $questionids Question ids to place into the quiz.
     * @param float $maxgrade Maximum grade of the quiz.
     * @param int $visible Activity visibility (0 or 1).
     * @param array &$warnings Warning list, appended on recoverable failures.
     * @return array|false ['cmid' => int, 'instance' => int] on success, false on failure.
     */
    public static function create_quiz_module(
        object $course,
        object $section,
        string $name,
        string $intro,
        array $questionids,
        float $maxgrade,
        int $visible,
        array &$warnings
    ): array|false {
        try {
            $result = \local_mcp\external\create_quiz::execute(
                (int) $course->id,
                $name,
                $intro,
                (int) $section->section,
                $questionids,
                (float) $maxgrade,
                max(0, min(1, $visible))
            );
        } catch (\required_capability_exception $e) {
            // Do not swallow a capability rejection: it must abort the whole populate run.
            throw $e;
        } catch (\Throwable $e) {
            debugging('MCPPopulateCourse quiz delegation failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            $warnings[] = ['warningcode' => 'populatequizfailed', 'item' => $name,
                'message' => get_string('populateerror_quizcreationfailed', 'local_mcp')];
            return false;
        }

        // Surface the warnings of the delegated call (e.g. questions the user may not use).
        foreach ((array) ($result['warnings'] ?? []) as $warning) {
            $warnings[] = $warning;
        }

        if (empty($result['success'])) {
            debugging('MCPPopulateCourse quiz creation failed (' . $name . ')', DEBUG_DEVELOPER);
            $warnings[] = ['warningcode' => 'populatequizfailed', 'item' => $name,
                'message' => get_string('populateerror_quizcreationfailed', 'local_mcp')];
            return false;
        }

        return ['cmid' => (int) ($result['cmid'] ?? 0), 'instance' => (int) ($result['quizid'] ?? 0)];
    }

    /**
     * Update the quiz instance behind an existing quiz course module.
     *
     * The whole slot/question rebuild is delegated to create_quiz::update_quiz() so the quiz logic
     * lives in a single place; the cmid is preserved because only the activity content is rewritten.
     *
     * @param object $course Course record.
     * @param object $cm Existing quiz course module record.
     * @param string $name Quiz name.
     * @param string $intro Quiz intro (HTML).
     * @param array $questionids Question ids to place into the quiz.
     * @param float $maxgrade Maximum grade of the quiz.
     * @param int $visible Desired module visibility (0 or 1); -1 keeps the current visibility.
     * @param array &$warnings Warning list, appended on recoverable failures.
     * @param bool $allowshrink When true, permits replacing a quiz with fewer questions.
     * @return array|false ['action' => 'updated', 'cmid' => int] on success, false on failure.
     */
    public static function update_quiz_module(
        object $course,
        object $cm,
        string $name,
        string $intro,
        array $questionids,
        float $maxgrade,
        int $visible,
        array &$warnings,
        bool $allowshrink = false
    ): array|false {
        try {
            $result = \local_mcp\external\create_quiz::update_quiz(
                (int) $course->id,
                (int) $cm->id,
                $name,
                $intro,
                $questionids,
                (float) $maxgrade,
                $visible,
                $allowshrink
            );
        } catch (\required_capability_exception $e) {
            // A capability rejection must abort the request instead of being downgraded to a
            // warning: otherwise the existing quiz silently keeps its old settings.
            throw $e;
        } catch (\Throwable $e) {
            if ($e instanceof \moodle_exception && $e->errorcode === 'quizshrinkblocked') {
                // The truncation gate is a hard refusal: reject the whole request.
                throw $e;
            }
            debugging('MCPPopulateCourse quiz update delegation failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            $result = ['success' => false, 'warnings' => []];
        }

        // Surface the warnings of the delegated call in both outcomes: dropping them on failure is
        // what made a failed in-place quiz update look like a silent loss of the activity.
        $reportedfailure = false;
        foreach ((array) ($result['warnings'] ?? []) as $warning) {
            $warnings[] = $warning;
            if ((string) ($warning['warningcode'] ?? '') === 'populatequizupdatefailed') {
                $reportedfailure = true;
            }
        }

        if (!empty($result['success'])) {
            return ['action' => 'updated', 'cmid' => (int) $cm->id];
        }

        // The caller keeps the untouched cmid in the section sequence, so the existing module is
        // never dropped from the course page when its in-place update fails.
        debugging('MCPPopulateCourse quiz update failed (cmid ' . (int) $cm->id . ')', DEBUG_DEVELOPER);
        if (!$reportedfailure) {
            $warnings[] = ['warningcode' => 'populatequizupdatefailed', 'item' => $name,
                'message' => get_string('populateerror_quizupdatefailed', 'local_mcp')];
        }
        return false;
    }
}
