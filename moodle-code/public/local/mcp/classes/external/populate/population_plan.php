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

use local_mcp\content_helper;
use local_mcp\external\create_quiz;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/questionlib.php');

/**
 * Pre-flight validation and module binding plan for populate_course.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class population_plan {
    /**
     * Collect claimed idnumbers and intra-payload duplicates.
     *
     * @param array $sections Validated section definitions.
     * @param array &$warnings Warning list, appended for duplicate idnumbers.
     * @return array Keys claimedidnumbers, duplicateidnumberpositions.
     */
    public static function collect(array $sections, array &$warnings): array {
        return [
            'claimedidnumbers' => course_populator::collect_claimed_idnumbers($sections),
            'duplicateidnumberpositions' => course_populator::collect_duplicate_idnumber_positions($sections, $warnings),
        ];
    }

    /**
     * Build a full mutation plan after validating the schema against the current course snapshot.
     *
     * MCP locking is not used: a concurrent Moodle UI edit can still change the course after this
     * snapshot. Bindings are re-checked at apply time and must not be re-selected by name.
     *
     * @param object $course Course record.
     * @param array $sections Validated section definitions.
     * @param array $allsections All course_sections records of the course.
     * @param string $mode replace or append.
     * @param bool $allowshrink Quiz shrink flag.
     * @return array Plan array or ['failure' => course_populator failure payload].
     */
    public static function prepare(
        object $course,
        array $sections,
        array $allsections,
        string $mode,
        bool $allowshrink
    ): array {
        global $DB;

        $warnings = [];
        $collected = self::collect($sections, $warnings);
        $claimedidnumbers = $collected['claimedidnumbers'];
        $duplicatepositions = $collected['duplicateidnumberpositions'];

        $coursecontext = \context_course::instance((int) $course->id);
        $idnumberindex = [];
        $modinfo = null;
        try {
            $modinfo = get_fast_modinfo($course);
            if ($mode === 'replace') {
                $idnumberindex = course_populator::index_course_modules_by_idnumber($modinfo);
            }
        } catch (\moodle_exception $e) {
            debugging('MCPPopulationPlan idnumber index failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return ['failure' => course_populator::failure(
                'populatedb',
                'sections',
                get_string('populateerror_db', 'local_mcp')
            )];
        }

        $bindings = [];
        $sectionbindings = [];
        $sectionexisting = [];
        $usedcmids = [];
        $seensectionnums = [];
        $seensectionids = [];
        $seenplannednewsectionnames = [];

        foreach ($sections as $sindex => $rawsection) {
            $sectionnum = (int) ($rawsection['sectionnum'] ?? -1);
            if ($sectionnum > course_populator::MAX_SECTION_NUM) {
                return ['failure' => course_populator::failure(
                    'populatesectionnotfound',
                    'sections[' . $sindex . ']',
                    get_string('populateerror_sectionnotfound', 'local_mcp')
                )];
            }
            if ($sectionnum >= 0) {
                if (isset($seensectionnums[$sectionnum])) {
                    return ['failure' => course_populator::failure(
                        'populatedupsection',
                        'sections[' . $sindex . ']',
                        get_string('populateerror_dupsection', 'local_mcp')
                    )];
                }
                $seensectionnums[$sectionnum] = true;
            }

            $sectionname = isset($rawsection['name']) ? (string) $rawsection['name'] : '';
            $resolution = course_populator::resolve_section_checked(
                $sectionnum,
                $sectionname,
                $allsections
            );
            if (($resolution['error'] ?? '') === 'ambiguous' || ($resolution['error'] ?? '') === 'conflict') {
                return ['failure' => course_populator::failure(
                    'populatesectionconflict',
                    'sections[' . $sindex . ']',
                    get_string('populateerror_sectionconflict', 'local_mcp')
                )];
            }
            $resolved = $resolution['section'];
            if ($resolved === false && $sectionname !== '') {
                $namekey = content_helper::collation_key($sectionname);
                if (isset($seenplannednewsectionnames[$namekey])) {
                    return ['failure' => course_populator::failure(
                        'populatesectionconflict',
                        'sections[' . $sindex . ']',
                        get_string('populateerror_sectionconflict', 'local_mcp')
                    )];
                }
                $seenplannednewsectionnames[$namekey] = true;
            }
            $plannedsectionid = ($resolved !== false) ? (int) $resolved->id : 0;
            if ($plannedsectionid > 0) {
                if (isset($seensectionids[$plannedsectionid])) {
                    return ['failure' => course_populator::failure(
                        'populatedupsection',
                        'sections[' . $sindex . ']',
                        get_string('populateerror_dupsection', 'local_mcp')
                    )];
                }
                $seensectionids[$plannedsectionid] = true;
            }
            $sectionbindings[$sindex] = [
                'sectionid' => $plannedsectionid > 0 ? $plannedsectionid : null,
                'sectionnum' => $sectionnum,
                'name' => $sectionname,
                'create' => $resolved === false,
            ];

            $modules = isset($rawsection['modules']) && is_array($rawsection['modules'])
                ? $rawsection['modules'] : [];

            if ($mode === 'replace' && $modinfo !== null && $resolved !== false) {
                $sectioncminfo = $modinfo->get_sections()[(int) $resolved->section] ?? [];
                $sectionexisting[$sindex] = course_populator::index_existing_modules($modinfo, (array) $sectioncminfo);
            } else {
                $sectionexisting[$sindex] = [];
            }

            foreach ($modules as $mindex => $module) {
                if (!is_array($module)) {
                    return ['failure' => course_populator::failure(
                        'populateunsupportedmod',
                        'sections[' . $sindex . '][modules][' . $mindex . ']',
                        get_string('populateerror_unsupportedmod', 'local_mcp')
                    )];
                }
                if (isset($duplicatepositions[$sindex][$mindex])) {
                    continue;
                }

                $modname = mb_strtolower(trim((string) ($module['modname'] ?? '')));
                if ($modname === '' || !in_array($modname, module_processor::SUPPORTED_MODS, true)) {
                    return ['failure' => course_populator::failure(
                        'populateunsupportedmod',
                        'sections[' . $sindex . '][modules][' . $mindex . ']',
                        get_string('populateerror_unsupportedmod', 'local_mcp')
                    )];
                }

                if ($modname !== 'label') {
                    $modulename = trim((string) ($module['name'] ?? ''));
                    if ($modulename === '') {
                        return ['failure' => course_populator::failure(
                            'populatenamerequired',
                            'sections[' . $sindex . '][modules][' . $mindex . ']',
                            get_string('populateerror_namerequired', 'local_mcp')
                        )];
                    }
                }

                if ($modname === 'url' && trim((string) ($module['externalurl'] ?? '')) === '') {
                    return ['failure' => course_populator::failure(
                        'populateurlrequired',
                        'sections[' . $sindex . '][modules][' . $mindex . ']',
                        get_string('populateerror_urlrequired', 'local_mcp')
                    )];
                }

                $bindingkey = $sindex . ':' . $mindex;
                $plannedcmid = null;
                $quizaction = null;

                if ($mode === 'replace' && $modinfo !== null) {
                    $matchedcm = self::match_module(
                        $module,
                        $modname,
                        $sectionexisting[$sindex],
                        $idnumberindex,
                        $warnings
                    );
                    if ($matchedcm !== null) {
                        $plannedcmid = (int) $matchedcm->id;
                        if (isset($usedcmids[$plannedcmid])) {
                            return ['failure' => course_populator::failure(
                                'populatecmidconflict',
                                'sections[' . $sindex . '][modules][' . $mindex . ']',
                                get_string('populateerror_cmidconflict', 'local_mcp')
                            )];
                        }
                        $usedcmids[$plannedcmid] = true;
                    }
                }

                $iscreate = $plannedcmid === null;
                if ($iscreate) {
                    require_capability('mod/' . $modname . ':addinstance', $coursecontext);
                } else if ($modname === 'quiz') {
                    require_capability('mod/quiz:manage', \context_module::instance($plannedcmid));
                }

                $visibleraw = $module['visible'] ?? null;
                if ($visibleraw !== null && $plannedcmid !== null && $modinfo !== null) {
                    $currentvisible = (int) $modinfo->get_cm($plannedcmid)->visible;
                    $targetvisible = max(0, min(1, (int) $visibleraw));
                    if ($targetvisible !== $currentvisible) {
                        require_capability(
                            'moodle/course:activityvisibility',
                            \context_module::instance($plannedcmid)
                        );
                    }
                }

                if ($modname === 'quiz') {
                    $qids = (array) ($module['questionids'] ?? []);
                    if ($plannedcmid !== null) {
                        try {
                            $inspect = quiz_plan::inspect($plannedcmid, $qids, $allowshrink);
                        } catch (\moodle_exception $e) {
                            if ($e->errorcode === 'quizshrinkblocked') {
                                throw $e;
                            }
                            return ['failure' => course_populator::failure(
                                'quizstructureblocked',
                                'sections[' . $sindex . '][modules][' . $mindex . ']',
                                get_string('quizstructureblocked', 'local_mcp')
                            )];
                        }
                        if (($inspect['action'] ?? '') === 'blocked') {
                            return ['failure' => course_populator::failure(
                                'quizstructureblocked',
                                'sections[' . $sindex . '][modules][' . $mindex . ']',
                                (string) ($inspect['message'] ?? get_string('quizstructureblocked', 'local_mcp'))
                            )];
                        }
                        $quizaction = (string) $inspect['action'];
                    } else {
                        $sanitized = create_quiz::sanitize_question_ids($qids);
                        foreach ($sanitized as $qid) {
                            if (!$DB->record_exists('question', ['id' => $qid])) {
                                return ['failure' => course_populator::failure(
                                    'quizstructureblocked',
                                    'sections[' . $sindex . '][modules][' . $mindex . ']',
                                    get_string('quizstructureblocked', 'local_mcp')
                                )];
                            }
                            question_require_capability_on($qid, 'use');
                        }
                        if (!quiz_plan::has_unique_bank_entries($sanitized)) {
                            return ['failure' => course_populator::failure(
                                'quizstructureblocked',
                                'sections[' . $sindex . '][modules][' . $mindex . ']',
                                get_string('quizstructureblocked', 'local_mcp')
                            )];
                        }
                    }
                }

                $bindings[$bindingkey] = [
                    'plannedcmid' => $plannedcmid,
                    'plannedsectionid' => $plannedsectionid > 0 ? $plannedsectionid : null,
                    'quizaction' => $quizaction,
                ];
            }
        }

        return [
            'claimedidnumbers' => $claimedidnumbers,
            'duplicateidnumberpositions' => $duplicatepositions,
            'idnumberindex' => $idnumberindex,
            'bindings' => $bindings,
            'sectionbindings' => $sectionbindings,
            'planwarnings' => $warnings,
        ];
    }

    /**
     * Re-check planned module and section identities against the live course snapshot.
     *
     * A concurrent Moodle UI edit can still change the course: there is no core lock that
     * serialises populate_course with the course editor. Bindings must not be re-selected.
     *
     * @param object $course Course record.
     * @param array $bindings Module bindings from prepare().
     * @param array $sectionbindings Section bindings from prepare().
     * @return array|null Failure payload, or null when every binding is still valid.
     */
    public static function recheck_bindings(object $course, array $bindings, array $sectionbindings): ?array {
        global $DB;

        foreach ($sectionbindings as $sindex => $sectionbinding) {
            $plannedsectionid = $sectionbinding['sectionid'] ?? null;
            if ($plannedsectionid === null) {
                continue;
            }
            $live = $DB->get_record('course_sections', [
                'id' => (int) $plannedsectionid,
                'course' => (int) $course->id,
            ]);
            if ($live === false) {
                return course_populator::failure(
                    'populatepartial',
                    'sections[' . $sindex . ']',
                    get_string('populateerror_partial', 'local_mcp')
                );
            }
        }

        foreach ($bindings as $bindingkey => $binding) {
            $plannedcmid = $binding['plannedcmid'] ?? null;
            if ($plannedcmid === null) {
                continue;
            }
            try {
                $plannedcm = get_fast_modinfo($course)->get_cm((int) $plannedcmid);
            } catch (\moodle_exception $e) {
                debugging('MCPPopulationPlan stale cmid ' . (int) $plannedcmid . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
                return course_populator::failure(
                    'populatepartial',
                    (string) $bindingkey,
                    get_string('populateerror_partial', 'local_mcp')
                );
            }
            if ((int) $plannedcm->course !== (int) $course->id) {
                return course_populator::failure(
                    'populatepartial',
                    (string) $bindingkey,
                    get_string('populateerror_partial', 'local_mcp')
                );
            }
        }

        return null;
    }

    /**
     * Match one schema module to an existing cm_info without mutating the course (replace mode).
     *
     * @param array $module Schema module.
     * @param string $modname Lowercase modname.
     * @param array &$existingcmlist Per-section FIFO index, consumed on match.
     * @param array $idnumberindex Course-wide idnumber index.
     * @param array &$warnings Warning list.
     * @return \cm_info|null
     */
    protected static function match_module(
        array $module,
        string $modname,
        array &$existingcmlist,
        array $idnumberindex,
        array &$warnings
    ): ?\cm_info {
        $modulename = trim((string) ($module['name'] ?? ''));
        $matchedcm = null;

        $requestedidnumber = trim((string) ($module['idnumber'] ?? ''));
        if ($requestedidnumber !== '') {
            $idnumberkey = $modname . '|' . mb_strtolower($requestedidnumber);
            $candidates = $idnumberindex[$idnumberkey] ?? [];
            if (count($candidates) === 1) {
                $matchedcm = $candidates[0];
                course_populator::remove_cm_from_existing_list($existingcmlist, (int) $matchedcm->id);
                return $matchedcm;
            }
            if (count($candidates) > 1) {
                $warnings[] = ['warningcode' => 'populateidnumberdup', 'item' => $modulename,
                    'message' => get_string('populateerror_idnumberdup', 'local_mcp')];
            }
        }

        if ($modname === 'label') {
            $labelcontent = label_text::resolve($module, null);
            $key = 'label|#' . course_populator::label_match_key($labelcontent);
        } else {
            $key = $modname . '|' . content_helper::collation_key((string) ($module['name'] ?? ''));
        }
        if (!empty($existingcmlist[$key])) {
            $matchedcm = array_shift($existingcmlist[$key]);
        }
        return $matchedcm;
    }
}
