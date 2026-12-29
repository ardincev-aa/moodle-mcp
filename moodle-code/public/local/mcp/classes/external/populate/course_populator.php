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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/modlib.php');

/**
 * Section and module orchestration extracted from populate_course.
 *
 * Holds the population loop (section resolution, replace-mode matching by idnumber or
 * (modname, name), leftover deletion, order rewrite, cache rebuild) and the section helpers.
 * Behaviour is identical to the former populate_course methods; populate_course keeps thin
 * delegating wrappers so its public/web-service contract does not change.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_populator {
    /** Maximum explicitly numbered section a schema may request (guard against runaway creation). */
    public const MAX_SECTION_NUM = 200;

    /**
     * Populate the course sections according to the validated schema.
     *
     * @param object $course Course record.
     * @param int $courseid Course ID.
     * @param array $sections Validated section definitions of the request.
     * @param string $mode 'replace' or 'append'.
     * @param bool $allowshrink When true, permits replacing a quiz with fewer questions.
     * @param array $allsections All course_sections records of the course.
     * @param array &$warnings Warning list, appended by the called helpers.
     * @return array Result payload matching populate_course::execute_returns().
     */
    public static function run_population(
        object $course,
        int $courseid,
        array $sections,
        string $mode,
        bool $allowshrink,
        array $allsections,
        array &$warnings
    ): array {
        global $DB;

        if ($mode === 'replace' && $sections === []) {
            return self::failure(
                'emptyreplace',
                'sections',
                get_string('populateerror_emptyreplace', 'local_mcp')
            );
        }

        try {
            $prepared = population_plan::prepare($course, (array) $sections, $allsections, $mode, $allowshrink);
        } catch (\required_capability_exception $e) {
            throw $e;
        } catch (\moodle_exception $e) {
            if ($e->errorcode === 'quizshrinkblocked') {
                throw $e;
            }
            debugging('MCPPopulateCourse plan failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('populatedb', 'sections', get_string('populateerror_db', 'local_mcp'));
        }
        if (!empty($prepared['failure'])) {
            return $prepared['failure'];
        }
        if (!empty($prepared['planwarnings'])) {
            foreach ($prepared['planwarnings'] as $planwarning) {
                $warnings[] = $planwarning;
            }
        }

        $claimedidnumbers = $prepared['claimedidnumbers'];
        $duplicateidnumberpositions = $prepared['duplicateidnumberpositions'];
        $idnumberindex = $prepared['idnumberindex'];
        $bindings = $prepared['bindings'];
        $sectionbindings = $prepared['sectionbindings'] ?? [];

        $modulescreated = 0;
        $modulesupdated = 0;
        $modulesdeleted = 0;
        $sectionsprocessed = 0;
        // Per-module action report for the response (action + final cmid of every module).
        $modulereport = [];

        $transaction = $DB->start_delegated_transaction();
        try {
            $stale = population_plan::recheck_bindings($course, $bindings, $sectionbindings);
            if ($stale !== null) {
                throw new populate_apply_exception($stale);
            }
            $usedsectionids = [];
            foreach ((array) $sections as $index => $rawsection) {
                $name = isset($rawsection['name']) ? (string) $rawsection['name'] : '';
                // Absent/null summary means "keep the stored one" (#64); an explicit empty string
                // still clears the stored summary (#63).
                $summary = isset($rawsection['summary']) ? (string) $rawsection['summary'] : null;
                $visible = isset($rawsection['visible']) ? max(0, min(1, (int) $rawsection['visible'])) : 1;
                $modules = isset($rawsection['modules']) && is_array($rawsection['modules']) ? $rawsection['modules'] : [];

                $sectionnum = (int) ($rawsection['sectionnum'] ?? -1);
                if ($sectionnum > self::MAX_SECTION_NUM) {
                    throw new populate_apply_exception(self::failure(
                        'populatesectionnotfound',
                        'sections[' . $index . ']',
                        get_string('populateerror_sectionnotfound', 'local_mcp')
                    ));
                }
                $plannedsectionid = $sectionbindings[$index]['sectionid'] ?? null;
                $sectionresult = self::resolve_and_prepare_section(
                    $sectionnum,
                    $name,
                    $summary,
                    $visible,
                    $index,
                    $courseid,
                    $course,
                    $allsections,
                    $warnings,
                    $plannedsectionid !== null ? (int) $plannedsectionid : null
                );
                if (
                    $plannedsectionid !== null
                    && $sectionresult['section'] !== null
                    && (int) $sectionresult['section']->id !== (int) $plannedsectionid
                ) {
                    throw new populate_apply_exception(self::failure(
                        'populatepartial',
                        'sections[' . $index . ']',
                        get_string('populateerror_partial', 'local_mcp')
                    ));
                }
                if ($sectionresult['failure'] !== null) {
                    throw new populate_apply_exception($sectionresult['failure']);
                }
                if ($sectionresult['section'] === null) {
                    throw new populate_apply_exception(self::failure(
                        'populatesectionnotfound',
                        'sections[' . $index . ']',
                        get_string('populateerror_sectionnotfound', 'local_mcp')
                    ));
                }
                $section = $sectionresult['section'];
                $activesectionid = (int) $section->id;
                if (isset($usedsectionids[$activesectionid])) {
                    throw new populate_apply_exception(self::failure(
                        'populatedupsection',
                        'sections[' . $index . ']',
                        get_string('populateerror_dupsection', 'local_mcp')
                    ));
                }
                $usedsectionids[$activesectionid] = true;

                // Replace mode: match existing modules by (modname, name) and update them in place.
                $existingcmlist = [];
                // Final cmid per schema module in this section, used to reorder the sequence afterwards.
                // Reset on every section so one section never reorders another.
                $orderedcmids = [];
                // Fresh modinfo snapshot of this section; only built in replace mode.
                $freshmodinfo = null;
                if ($mode === 'replace') {
                    // Resolve the current module list from a fresh snapshot so newly created sections are included too.
                    try {
                        $freshmodinfo = get_fast_modinfo($course);
                        $sectioncminfo = isset($freshmodinfo->get_sections()[(int) $section->section])
                        ? $freshmodinfo->get_sections()[(int) $section->section] : [];
                    } catch (\moodle_exception $e) {
                        debugging('MCPPopulateCourse modinfo fetch failure (course ' . $courseid . '): ' .
                        $e->getMessage(), DEBUG_DEVELOPER);
                        throw new populate_apply_exception(self::failure(
                            'populatedb',
                            'sections[' . $index . ']',
                            get_string('populateerror_db', 'local_mcp')
                        ));
                    }

                    // Build a FIFO map keyed by "modname|name" so duplicate names are matched in order.
                    $existingcmlist = self::index_existing_modules($freshmodinfo, (array) $sectioncminfo);
                    // Keep the unmanaged modules (qbank, forum, ...) in the section sequence: the reorder
                    // step rewrites the whole sequence, so they must be seeded before schema modules.
                    $orderedcmids = self::preserved_module_cmids($freshmodinfo, (array) $sectioncminfo);
                }

                // Create or update the requested modules in schema order.
                foreach ($modules as $mindex => $module) {
                    if (isset($duplicateidnumberpositions[$index][$mindex])) {
                        // The idnumber was already claimed by an earlier module of this request.
                        continue;
                    }
                    $bindingkey = $index . ':' . $mindex;
                    $modulebinding = $bindings[$bindingkey] ?? null;
                    $failure = self::process_module(
                        $course,
                        (object) $section,
                        is_array($module) ? $module : [],
                        $mode,
                        $allowshrink,
                        $existingcmlist,
                        $orderedcmids,
                        $modulereport,
                        $warnings,
                        $modulescreated,
                        $modulesupdated,
                        $index,
                        $mindex,
                        $idnumberindex,
                        $modulebinding
                    );
                    if ($failure !== null) {
                        throw new populate_apply_exception($failure);
                    }
                }

                // Replace mode: keep schema-unmatched modules in the section sequence (v0.13 — no implicit delete).
                if ($mode === 'replace') {
                    self::preserve_leftover_modules(
                        $existingcmlist,
                        $orderedcmids,
                        $claimedidnumbers
                    );

                    // Reorder the section so modules follow the schema order.
                    if (!empty($orderedcmids)) {
                        try {
                            module_processor::reorder_section_modules((int) $section->id, $orderedcmids);
                        } catch (\Throwable $e) {
                            debugging('MCPPopulateCourse module reorder failure (section ' . (int) $section->section .
                            '): ' . $e->getMessage(), DEBUG_DEVELOPER);
                            throw new populate_apply_exception(self::failure(
                                'populatereorderfailed',
                                'sections[' . $index . ']',
                                get_string('populateerror_reorderfailed', 'local_mcp')
                            ));
                        }
                    }
                }

                // Reaching this point means the section carried by the request was resolved and processed.
                $sectionsprocessed++;
            }

            $transaction->allow_commit();
        } catch (populate_apply_exception $e) {
            return self::finish_failed_transaction($transaction, $e);
        } catch (\required_capability_exception $e) {
            self::rollback_quietly($transaction, $e);
            throw $e;
        } catch (\moodle_exception $e) {
            if (in_array($e->errorcode, ['quizshrinkblocked', 'quizstructureblocked'], true)) {
                self::rollback_quietly($transaction, $e);
                throw $e;
            }
            debugging('MCPPopulateCourse transaction failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            self::rollback_quietly($transaction, $e);
            return self::failure(
                'populatepartial',
                'sections',
                get_string('populateerror_partial', 'local_mcp')
            );
        } catch (\Throwable $e) {
            debugging('MCPPopulateCourse transaction failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            self::rollback_quietly($transaction, $e);
            return self::failure(
                'populatepartial',
                'sections',
                get_string('populateerror_partial', 'local_mcp')
            );
        }

        // One cache rebuild for the whole run keeps the course view consistent afterwards.
        try {
            rebuild_course_cache($courseid, true);
        } catch (\Throwable $e) {
            debugging('MCPPopulateCourse course cache rebuild failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        return ['success' => true, 'courseid' => (int) $courseid, 'sectionsprocessed' => $sectionsprocessed,
            'modulescreated' => $modulescreated, 'modulesupdated' => $modulesupdated,
            'modulesdeleted' => $modulesdeleted, 'modules' => $modulereport, 'warnings' => $warnings];
    }

    /**
     * Delete the managed modules of the sections the request did not carry (replace mode).
     *
     * Replace mode describes the whole course: every section outside the request is treated as
     * empty, so its managed modules are deleted and the section sequence is rewritten. Section 0
     * and the sections carried by the request are never touched here.
     *
     * @param object $course Course record.
     * @param array $allsections All course_sections records of the course.
     * @param array $processedids Ids of the sections carried by the request.
     * @param array $claimedidnumbers "modname|idnumber" keys requested by the schema (any section).
     * @param array &$warnings Warning list, appended by the called helpers.
     * @param int &$modulesdeleted Deleted module counter, incremented on success.
     */
    public static function delete_modules_in_untouched_sections(
        object $course,
        array $allsections,
        array $processedids,
        array $claimedidnumbers,
        array &$warnings,
        int &$modulesdeleted
    ): void {
        $modinfo = get_fast_modinfo($course);
        foreach ((array) $allsections as $section) {
            $sectionnum = (int) $section->section;
            if ($sectionnum <= 0 || in_array((int) $section->id, $processedids, true)) {
                continue;
            }
            $sectioncminfo = $modinfo->get_sections()[$sectionnum] ?? [];
            $existingcmlist = self::index_existing_modules($modinfo, (array) $sectioncminfo);
            $orderedcmids = self::preserved_module_cmids($modinfo, (array) $sectioncminfo);
            self::delete_leftover_modules(
                $existingcmlist,
                $orderedcmids,
                $warnings,
                $modulesdeleted,
                $claimedidnumbers
            );
            if (!empty($orderedcmids)) {
                module_processor::reorder_section_modules((int) $section->id, $orderedcmids);
            }
        }
    }

    /**
     * Build the matching key of a label module from its text content.
     *
     * A label carries its whole text in the intro column and its cm_info->name is not stable, so
     * replace mode matches labels by a normalised content hash instead of the module name. Tags and
     * whitespace are stripped before hashing, so re-formatting the markup without changing the text
     * still resolves to the same module (and keeps its cmid).
     *
     * @param string $content Label text (HTML).
     * @return string First 8 hex characters of the normalised content hash.
     */
    public static function label_match_key(string $content): string {
        $normalised = mb_strtolower(preg_replace('/\s+/u', ' ', trim(strip_tags($content))) ?? '');
        return substr(sha1(trim($normalised)), 0, 8);
    }

    /**
     * Build a FIFO index of the existing modules of one section, keyed by "modname|name".
     *
     * Duplicate names are matched in sequence order: the first schema module carrying a name
     * takes the first existing module with that name, the second takes the second, and so on.
     * The complete cm_info from get_cm() is stored because update_module() needs the full record.
     *
     * Labels are the exception: their name is not stable, so they are keyed by the hash of the
     * stored intro column ("label|#<hash>", see label_match_key()).
     *
     * @param object $modinfo Fast modinfo snapshot of the course.
     * @param array $sectioncminfo Module ids of the section in sequence order.
     * @return array Map "lowercase modname|lowercase name" (or "label|#<hash>") => list of cm_info records.
     */
    public static function index_existing_modules(object $modinfo, array $sectioncminfo): array {
        global $DB;

        $existingcmlist = [];
        foreach ((array) $sectioncminfo as $cmid) {
            try {
                $existingcm = $modinfo->get_cm((int) $cmid);
            } catch (\moodle_exception $e) {
                debugging(
                    'MCPPopulateCourse cm lookup failure (cmid ' . $cmid . '): ' . $e->getMessage(),
                    DEBUG_DEVELOPER
                );
                continue;
            }
            if ($existingcm === null) {
                continue;
            }
            // System / unmanaged modules (qbank, forum, ...) are not part of the schema: they are
            // skipped here, so they are never matched, never returned as leftovers and never deleted.
            if (!in_array(mb_strtolower(trim((string) $existingcm->modname)), module_processor::SUPPORTED_MODS, true)) {
                continue;
            }
            // A label has no stable name: match it by the hash of the text stored in its intro
            // column, so an unchanged label is updated in place instead of recreated every run.
            if (mb_strtolower(trim((string) $existingcm->modname)) === 'label') {
                $existingintro = (string) $DB->get_field('label', 'intro', ['id' => (int) $existingcm->instance]);
                $key = 'label|#' . self::label_match_key($existingintro);
            } else {
                $key = mb_strtolower(trim((string) $existingcm->modname)) . '|'
                    . content_helper::collation_key((string) $existingcm->name);
            }
            $existingcmlist[$key][] = $existingcm;
        }
        return $existingcmlist;
    }

    /**
     * Build a course-wide index of the supported modules keyed by "modname|idnumber".
     *
     * Only modules carrying a non-empty idnumber are indexed: they can be matched across sections,
     * so a renamed or moved activity keeps its cmid on the next population run. Modules outside
     * SUPPORTED_MODS (qbank, forum, ...) are never part of the schema and are skipped.
     *
     * @param object $modinfo Fast modinfo snapshot of the course.
     * @return array Map "lowercase modname|lowercase idnumber" => list of cm_info records.
     */
    public static function index_course_modules_by_idnumber(object $modinfo): array {
        $idnumberindex = [];
        foreach ($modinfo->get_cms() as $cm) {
            $modname = mb_strtolower(trim((string) $cm->modname));
            if (!in_array($modname, module_processor::SUPPORTED_MODS, true)) {
                continue;
            }
            $idnumber = trim((string) $cm->idnumber);
            if ($idnumber === '') {
                continue;
            }
            $idnumberindex[$modname . '|' . mb_strtolower($idnumber)][] = $cm;
        }
        return $idnumberindex;
    }

    /**
     * Collect the "modname|idnumber" keys declared by the schema of the request.
     *
     * A module that declares an idnumber may be matched in another section, so its current row
     * must survive the leftover cleanup of the section it still belongs to.
     *
     * @param array $sections Validated section definitions of the request.
     * @return array Map "lowercase modname|lowercase idnumber" => true.
     */
    public static function collect_claimed_idnumbers(array $sections): array {
        $claimed = [];
        foreach ($sections as $rawsection) {
            $modules = isset($rawsection['modules']) && is_array($rawsection['modules']) ? $rawsection['modules'] : [];
            foreach ($modules as $module) {
                $modname = mb_strtolower(trim((string) ($module['modname'] ?? '')));
                $idnumber = trim((string) ($module['idnumber'] ?? ''));
                if ($modname !== '' && $idnumber !== '') {
                    $claimed[$modname . '|' . mb_strtolower($idnumber)] = true;
                }
            }
        }
        return $claimed;
    }

    /**
     * Find duplicate idnumbers declared inside the request payload itself.
     *
     * Only intra-payload duplicates are reported: the first module carrying a non-empty idnumber
     * keeps it, later modules with the same "modname|lowercase idnumber" key are skipped with a
     * populateidnumberdup warning. Empty idnumbers are never duplicates.
     *
     * @param array $sections Validated section definitions of the request.
     * @param array &$warnings Warning list, appended with populateidnumberdup entries.
     * @return array Map section index => map module index => true for modules to skip.
     */
    public static function collect_duplicate_idnumber_positions(array $sections, array &$warnings): array {
        $seen = [];
        $skip = [];
        foreach ($sections as $sindex => $rawsection) {
            $modules = isset($rawsection['modules']) && is_array($rawsection['modules']) ? $rawsection['modules'] : [];
            foreach ($modules as $mindex => $module) {
                $modname = mb_strtolower(trim((string) ($module['modname'] ?? '')));
                $idnumber = trim((string) ($module['idnumber'] ?? ''));
                if ($modname === '' || $idnumber === '') {
                    continue;
                }
                $key = $modname . '|' . mb_strtolower($idnumber);
                if (isset($seen[$key])) {
                    $skip[$sindex][$mindex] = true;
                    $modulename = trim((string) ($module['name'] ?? ''));
                    $warnings[] = ['warningcode' => 'populateidnumberdup',
                        'item' => $modulename !== '' ? $modulename : 'sections[' . $sindex . '].modules[' . $mindex . ']',
                        'message' => get_string('populateerror_idnumberdup', 'local_mcp')];
                    continue;
                }
                $seen[$key] = true;
            }
        }
        return $skip;
    }

    /**
     * Drop one course module from the FIFO leftover map of a section.
     *
     * An idnumber-matched module may still be indexed under its old name (rename) or under a
     * label content key, so every key is scanned by cmid; empty keys are removed so the leftover
     * cleanup never iterates over consumed modules.
     *
     * @param array &$existingcmlist FIFO map of existing modules, modified in place.
     * @param int $cmid Course module id to drop.
     */
    public static function remove_cm_from_existing_list(array &$existingcmlist, int $cmid): void {
        foreach ($existingcmlist as $key => $cms) {
            foreach ((array) $cms as $position => $cm) {
                if ((int) $cm->id === $cmid) {
                    unset($existingcmlist[$key][$position]);
                }
            }
            if (empty($existingcmlist[$key])) {
                unset($existingcmlist[$key]);
            } else {
                $existingcmlist[$key] = array_values($existingcmlist[$key]);
            }
        }
    }

    /**
     * Bring an idnumber-matched module into the target section, keeping its cmid.
     *
     * When the module currently belongs to another section it is moved through moveto_module(),
     * which rewrites both course_sections.sequence rows. The course modinfo cache is refreshed by
     * the core setter, so the idnumber index is rebuilt to keep the remaining sections accurate.
     *
     * @param object $course Course record.
     * @param object $section Target course_sections record.
     * @param \cm_info $matchedcm Existing module matched by idnumber.
     * @param array &$idnumberindex Course idnumber index, refreshed after the move.
     * @return \cm_info The same module reference (its cmid is unchanged).
     */
    public static function move_matched_module(
        object $course,
        object $section,
        \cm_info $matchedcm,
        array &$idnumberindex
    ): \cm_info {
        global $DB;

        $cmid = (int) $matchedcm->id;
        $currentsection = (int) $DB->get_field('course_modules', 'section', ['id' => $cmid], IGNORE_MISSING);
        if ($currentsection === (int) $section->id) {
            // Already in the target section: nothing to move.
            return $matchedcm;
        }

        if (class_exists(\core_courseformat\local\cmactions::class)) {
            $cmactions = new \core_courseformat\local\cmactions($course);
            $moved = $cmactions->move_end_section($cmid, (int) $section->id);
            if ($moved !== true) {
                throw new populate_apply_exception(self::failure(
                    'populatepartial',
                    'cmid:' . $cmid,
                    get_string('populateerror_partial', 'local_mcp')
                ));
            }
        } else {
            $cmrecord = get_coursemodule_from_id('', $cmid, 0, false, MUST_EXIST);
            moveto_module($cmrecord, $section);
        }

        $livedsection = (int) $DB->get_field('course_modules', 'section', ['id' => $cmid], MUST_EXIST);
        if ($livedsection !== (int) $section->id) {
            throw new populate_apply_exception(self::failure(
                'populatepartial',
                'cmid:' . $cmid,
                get_string('populateerror_partial', 'local_mcp')
            ));
        }
        $sequence = (string) $DB->get_field('course_sections', 'sequence', ['id' => (int) $section->id], MUST_EXIST);
        $sequenceids = array_filter(array_map('intval', explode(',', $sequence)));
        if (!in_array($cmid, $sequenceids, true)) {
            throw new populate_apply_exception(self::failure(
                'populatepartial',
                'cmid:' . $cmid,
                get_string('populateerror_partial', 'local_mcp')
            ));
        }

        try {
            $idnumberindex = self::index_course_modules_by_idnumber(get_fast_modinfo($course));
        } catch (\moodle_exception $e) {
            debugging('MCPPopulateCourse idnumber index refresh failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        return $matchedcm;
    }

    /**
     * Collect the cmids of the modules of one section that the plugin does not manage.
     *
     * Modules outside SUPPORTED_MODS (qbank, forum, ...) belong to the course itself: replace mode
     * must keep them attached to the section, so their cmids are seeded into the ordered sequence
     * before the schema modules are processed.
     *
     * @param object $modinfo Fast modinfo snapshot of the course.
     * @param array $sectioncminfo Module ids of the section in sequence order.
     * @return array<int,int> cmids of the unmanaged modules, in section order.
     */
    public static function preserved_module_cmids(object $modinfo, array $sectioncminfo): array {
        $preservedcmids = [];
        foreach ((array) $sectioncminfo as $cmid) {
            try {
                $existingcm = $modinfo->get_cm((int) $cmid);
            } catch (\moodle_exception $e) {
                debugging(
                    'MCPPopulateCourse cm lookup failure (cmid ' . $cmid . '): ' . $e->getMessage(),
                    DEBUG_DEVELOPER
                );
                continue;
            }
            if ($existingcm === null) {
                continue;
            }
            if (!in_array(mb_strtolower(trim((string) $existingcm->modname)), module_processor::SUPPORTED_MODS, true)) {
                $preservedcmids[] = (int) $existingcm->id;
            }
        }
        return $preservedcmids;
    }

    /**
     * Append unmatched managed modules to the section sequence instead of deleting them.
     *
     * @param array $existingcmlist FIFO map of unused existing modules.
     * @param array &$orderedcmids Final cmid sequence of the section.
     * @param array $claimedidnumbers Idnumbers claimed by another section of the request.
     */
    public static function preserve_leftover_modules(
        array $existingcmlist,
        array &$orderedcmids,
        array $claimedidnumbers = []
    ): void {
        foreach ($existingcmlist as $leftovercms) {
            foreach ((array) $leftovercms as $leftovercm) {
                $cmidtodelete = (int) $leftovercm->id;
                $modname = mb_strtolower(trim((string) $leftovercm->modname));
                $idnumber = trim((string) ($leftovercm->idnumber ?? ''));
                if ($idnumber !== '' && !empty($claimedidnumbers[$modname . '|' . mb_strtolower($idnumber)])) {
                    if (!in_array($cmidtodelete, $orderedcmids, true)) {
                        $orderedcmids[] = $cmidtodelete;
                    }
                    continue;
                }
                if ($cmidtodelete > 0 && !in_array($cmidtodelete, $orderedcmids, true)) {
                    $orderedcmids[] = $cmidtodelete;
                }
            }
        }
    }

    /**
     * Delete the existing modules of a section that the schema did not match (replace mode).
     *
     * Legacy helper retained for tests and future explicit delete flows; populate v0.13 does not
     * call this during replace.
     *
     * @param array $existingcmlist FIFO map of unused existing modules ("modname|name" => cm list).
     * @param array &$orderedcmids Final cmid sequence of the section, extended with failed deletes.
     * @param array &$warnings Warning list, appended on every failed delete.
     * @param int &$modulesdeleted Deleted module counter, incremented on success.
     * @param array $claimedidnumbers "modname|idnumber" keys requested by the schema (any section).
     */
    public static function delete_leftover_modules(
        array $existingcmlist,
        array &$orderedcmids,
        array &$warnings,
        int &$modulesdeleted,
        array $claimedidnumbers = []
    ): void {
        $faileddeletecmids = [];
        foreach ($existingcmlist as $leftovercms) {
            foreach ((array) $leftovercms as $leftovercm) {
                $cmidtodelete = (int) $leftovercm->id;
                $modname = mb_strtolower(trim((string) $leftovercm->modname));
                $idnumber = trim((string) ($leftovercm->idnumber ?? ''));
                if ($idnumber !== '' && !empty($claimedidnumbers[$modname . '|' . mb_strtolower($idnumber)])) {
                    // Claimed by idnumber in another section of the request: keep the row attached to
                    // the section sequence until that section moves it.
                    if (!in_array($cmidtodelete, $orderedcmids, true)) {
                        $orderedcmids[] = $cmidtodelete;
                    }
                    continue;
                }
                try {
                    if (class_exists(\core_courseformat\local\cmactions::class)) {
                        $cmactions = new \core_courseformat\local\cmactions(get_course((int) $leftovercm->course));
                        $cmactions->delete($cmidtodelete);
                    } else {
                        course_delete_module($cmidtodelete);
                    }
                    $modulesdeleted++;
                } catch (\Throwable $e) {
                    debugging('MCPPopulateCourse module delete failure (cmid ' . $cmidtodelete . '): ' .
                        $e->getMessage(), DEBUG_DEVELOPER);
                    // Remember the survivor: the reorder step of the caller must keep it in the sequence.
                    $faileddeletecmids[] = $cmidtodelete;
                    $warnings[] = ['warningcode' => 'populatemoddeletefailed',
                        'item' => 'cmid:' . $cmidtodelete,
                        'message' => get_string('populateerror_moddeletefailed', 'local_mcp')];
                }
            }
        }

        // Modules that could not be deleted are still owned by this section: append them to the
        // ordered list (keeping their relative order) so the sequence rewrite does not detach them
        // from the course page.
        foreach ($faileddeletecmids as $failedcmid) {
            $failedcmid = (int) $failedcmid;
            if ($failedcmid > 0 && !in_array($failedcmid, $orderedcmids, true)) {
                $orderedcmids[] = $failedcmid;
            }
        }
    }

    /**
     * Create or update one schema module of a section (replace mode updates matched modules in place).
     *
     * Replace mode consumes the first unused existing module with the same (modname, name) so
     * duplicates keep their original order; every other module is created. Counters, the ordered
     * cmid sequence and the per-module action report are updated through references so the caller
     * stays a thin loop.
     *
     * @param object $course Course record.
     * @param object $section Target section record.
     * @param array $module Schema definition of the module.
     * @param string $mode 'replace' or 'append'.
     * @param bool $allowshrink When true, permits replacing a quiz with fewer questions.
     * @param array &$existingcmlist Unused existing modules, consumed on match.
     * @param array &$orderedcmids Final cmid sequence of the section.
     * @param array &$modulereport Per-module action report of the response.
     * @param array &$warnings Warning list, appended by the called helpers.
     * @param int &$modulescreated Created module counter.
     * @param int &$modulesupdated Updated module counter.
     * @param int $index Request section index, used in error items.
     * @param int $mindex Module index inside the section, used in error items.
     * @param array &$idnumberindex Course-wide idnumber index ("modname|idnumber" => cm list).
     * @param array|null $modulebinding Optional plan binding (plannedcmid, quizaction).
     * @return array|null Failure payload for a short circuit, null when the module was handled.
     */
    public static function process_module(
        object $course,
        object $section,
        array $module,
        string $mode,
        bool $allowshrink,
        array &$existingcmlist,
        array &$orderedcmids,
        array &$modulereport,
        array &$warnings,
        int &$modulescreated,
        int &$modulesupdated,
        int $index,
        int $mindex,
        array &$idnumberindex,
        ?array $modulebinding = null
    ): ?array {
        try {
            $modname = mb_strtolower(trim((string) ($module['modname'] ?? '')));
            $modulename = trim((string) ($module['name'] ?? ''));

            // Replace mode, stage 1: an explicit idnumber identifies the module course-wide, so a
            // renamed or moved activity keeps its cmid instead of being recreated elsewhere.
            $matchedcm = null;
            $bindinglocked = $mode === 'replace'
                && $modulebinding !== null
                && array_key_exists('plannedcmid', $modulebinding);
            if ($mode === 'replace' && $bindinglocked) {
                $plannedcmid = $modulebinding['plannedcmid'];
                if ($plannedcmid === null) {
                    $matchedcm = null;
                } else {
                    try {
                        $plannedcm = get_fast_modinfo($course)->get_cm((int) $plannedcmid);
                    } catch (\moodle_exception $e) {
                        return self::failure(
                            'populatepartial',
                            'sections[' . $index . '][modules][' . $mindex . ']',
                            get_string('populateerror_partial', 'local_mcp')
                        );
                    }
                    if (mb_strtolower(trim((string) $plannedcm->modname)) !== $modname) {
                        return self::failure(
                            'populatepartial',
                            'sections[' . $index . '][modules][' . $mindex . ']',
                            get_string('populateerror_partial', 'local_mcp')
                        );
                    }
                    $matchedcm = $plannedcm;
                    self::remove_cm_from_existing_list($existingcmlist, (int) $plannedcm->id);
                    $matchedcm = self::move_matched_module($course, $section, $matchedcm, $idnumberindex);
                }
            } else if ($mode === 'replace') {
                $requestedidnumber = trim((string) ($module['idnumber'] ?? ''));
                if ($requestedidnumber !== '') {
                    $idnumberkey = $modname . '|' . mb_strtolower($requestedidnumber);
                    $candidates = $idnumberindex[$idnumberkey] ?? [];
                    if (count($candidates) === 1) {
                        $matchedcm = $candidates[0];
                        // The module is claimed by this schema entry: drop it from the leftover list
                        // so the rename/move is not followed by deleting it as a leftover.
                        self::remove_cm_from_existing_list($existingcmlist, (int) $matchedcm->id);
                        $matchedcm = self::move_matched_module($course, $section, $matchedcm, $idnumberindex);
                    } else if (count($candidates) > 1) {
                        // Ambiguous idnumber: report it and fall back to name-based matching.
                        $warnings[] = ['warningcode' => 'populateidnumberdup', 'item' => $modulename,
                            'message' => get_string('populateerror_idnumberdup', 'local_mcp')];
                    }
                }
            }

            // Replace mode, stage 2 (fallback): consume the first unused existing module with the
            // same (modname, name). Skipped when the plan already locked create-vs-update.
            if ($mode === 'replace' && $matchedcm === null && !$bindinglocked) {
                if ($modname === 'label') {
                    // Match using the same resolved text as create/update (label_text::resolve).
                    $labelcontent = label_text::resolve($module, null);
                    $key = 'label|#' . self::label_match_key($labelcontent);
                } else {
                    $key = $modname . '|' . content_helper::collation_key((string) ($module['name'] ?? ''));
                }
                if (!empty($existingcmlist[$key])) {
                    // Deterministic positional FIFO: the first schema module with a name takes
                    // the first existing module carrying that name, the second takes the second.
                    $matchedcm = array_shift($existingcmlist[$key]);
                }
            }

            if ($matchedcm !== null) {
                // Update the existing module in place instead of deleting and recreating it.
                try {
                    $updated = module_processor::update_module(
                        $course,
                        $section,
                        $matchedcm,
                        ['modname' => $modname, 'name' => $modulename] + $module,
                        $warnings,
                        $allowshrink
                    );
                } catch (\required_capability_exception $e) {
                    // A capability rejection must abort the request, not be reported as a DB error.
                    throw $e;
                } catch (\Throwable $e) {
                    if (
                        $e instanceof \moodle_exception
                        && in_array($e->errorcode, ['quizshrinkblocked', 'quizstructureblocked'], true)
                    ) {
                        throw $e;
                    }
                    debugging('MCPPopulateCourse module update failure in sections[' . $index . '][' . $mindex .
                        ']: ' . $e->getMessage(), DEBUG_DEVELOPER);
                    return self::failure(
                        'populatedb',
                        'sections[' . $index . '][modules][' . $mindex . ']',
                        get_string('populateerror_db', 'local_mcp')
                    );
                }
                if (is_array($updated) && !empty($updated['cmid'])) {
                    $modulesupdated++;
                    self::apply_idnumber((int) $updated['cmid'], $module, $warnings);
                    // The preserved cmid is reported by update_module() itself.
                    $orderedcmids[] = (int) $updated['cmid'];
                    $modulereport[] = ['modname' => $modname, 'name' => $modulename,
                        'action' => 'updated', 'cmid' => (int) $updated['cmid']];
                } else {
                    return self::failure(
                        'populatepartial',
                        'sections[' . $index . '][modules][' . $mindex . ']',
                        get_string('populateerror_partial', 'local_mcp')
                    );
                }
            } else {
                try {
                    $created = module_processor::create_module($course, $section, $module, $warnings);
                } catch (\required_capability_exception $e) {
                    // A capability rejection must abort the request, not be reported as a DB error.
                    throw $e;
                } catch (populate_apply_exception $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    if (
                        $e instanceof \moodle_exception
                        && in_array($e->errorcode, ['quizshrinkblocked', 'quizstructureblocked'], true)
                    ) {
                        throw $e;
                    }
                    debugging('MCPPopulateCourse module handling failure in sections[' . $index . '][' . $mindex .
                        ']: ' . $e->getMessage(), DEBUG_DEVELOPER);
                    return self::failure(
                        'populatedb',
                        'sections[' . $index . '][modules][' . $mindex . ']',
                        get_string('populateerror_db', 'local_mcp')
                    );
                }
                if (is_array($created) && !empty($created['cmid'])) {
                    $modulescreated++;
                    self::apply_idnumber((int) $created['cmid'], $module, $warnings);
                    // Note: create_module() reports the course module id of the new activity.
                    $orderedcmids[] = (int) $created['cmid'];
                    $modulereport[] = ['modname' => $modname, 'name' => $modulename,
                        'action' => 'created', 'cmid' => (int) $created['cmid']];
                } else {
                    return self::failure(
                        'populatepartial',
                        'sections[' . $index . '][modules][' . $mindex . ']',
                        get_string('populateerror_partial', 'local_mcp')
                    );
                }
            }
        } catch (\required_capability_exception $e) {
            // A capability rejection must abort the whole request (issue #12), not be downgraded to
            // a "DB error" failure that silently loses the affected module.
            throw $e;
        } catch (populate_apply_exception $e) {
            throw $e;
        } catch (\moodle_exception $e) {
            if (in_array($e->errorcode, ['quizshrinkblocked', 'quizstructureblocked'], true)) {
                throw $e;
            }
            debugging('MCPPopulateCourse module dispatch failure in sections[' . $index . '][' . $mindex .
                ']: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure(
                'populatedb',
                'sections[' . $index . '][modules][' . $mindex . ']',
                get_string('populateerror_db', 'local_mcp')
            );
        } catch (\Throwable $e) {
            debugging('MCPPopulateCourse module dispatch failure in sections[' . $index . '][' . $mindex .
                ']: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure(
                'populatedb',
                'sections[' . $index . '][modules][' . $mindex . ']',
                get_string('populateerror_db', 'local_mcp')
            );
        }

        return null;
    }

    /**
     * Apply the optional course module idnumber from the schema definition.
     *
     * An empty idnumber is ignored so a repeated population run never wipes an existing value.
     * The core storage column is char(100), so an over-long value is reported as a warning and
     * skipped instead of failing the whole module handling.
     *
     * @param int $cmid Course module id to tag.
     * @param array $module Schema definition of the module.
     * @param array &$warnings Warning list, appended when the idnumber is too long.
     */
    public static function apply_idnumber(int $cmid, array $module, array &$warnings): void {
        $idnumber = trim((string) ($module['idnumber'] ?? ''));
        if ($idnumber === '') {
            // Never overwrite an existing idnumber with an empty value.
            return;
        }
        if (\core_text::strlen($idnumber) > 100) {
            $warnings[] = ['warningcode' => 'populateidnumbertoolong', 'item' => (string) ($module['name'] ?? ''),
                'message' => get_string('populateerror_idnumbertoolong', 'local_mcp')];
            return;
        }
        set_coursemodule_idnumber($cmid, $idnumber);
    }

    /**
     * Load all course_sections records of a course, keyed by section id.
     *
     * @param int $courseid Course ID.
     * @return array Section records keyed by id.
     */
    public static function load_sections(int $courseid): array {
        global $DB;

        return $DB->get_records('course_sections', ['course' => $courseid]);
    }

    /**
     * Resolve the target section record for a requested section definition.
     *
     * Tries a case-insensitive name match first; falls back to the exact section number.
     * The name wins because the core renumbers the remaining sections after
     * course_delete_section(), so a numeric match would hijack an unrelated section and rename it
     * to an already taken name (duplicate heading). When neither strategy finds a usable section,
     * the caller decides what to do: sectionnum -1 triggers creation of a new section via
     * course_create_section(), any other value is reported as a warning because the requested
     * section simply does not exist.
     *
     * @param int $sectionnum Requested section number (-1 = resolve by name or create).
     * @param string $name Section name for case-insensitive matching.
     * @param array $allsections All course_sections records keyed by id.
     * @return object|false Resolved section record, or false when no section matches.
     */
    public static function resolve_section(int $sectionnum, string $name, array $allsections): object|false {
        $checked = self::resolve_section_checked($sectionnum, $name, $allsections);
        if (($checked['error'] ?? '') !== '') {
            return false;
        }
        return $checked['section'];
    }

    /**
     * Resolve a section and report ambiguous or conflicting matches.
     *
     * @param int $sectionnum Requested section number (-1 = resolve by name or create).
     * @param string $name Section name for collation matching.
     * @param array $allsections All course_sections records keyed by id.
     * @return array {section: object|false, error: string} error is '', ambiguous, conflict or notfound.
     */
    public static function resolve_section_checked(int $sectionnum, string $name, array $allsections): array {
        $namematches = [];
        if ($name !== '') {
            $needle = content_helper::collation_key($name);
            foreach ($allsections as $s) {
                if (content_helper::collation_key((string) $s->name) === $needle) {
                    $namematches[] = $s;
                }
            }
            if (count($namematches) > 1) {
                return ['section' => false, 'error' => 'ambiguous'];
            }
        }

        $numbermatch = false;
        if ($sectionnum >= 0) {
            foreach ($allsections as $s) {
                if ((int) $s->section === $sectionnum) {
                    $numbermatch = $s;
                    break;
                }
            }
        }

        if ($namematches !== [] && $numbermatch !== false && (int) $namematches[0]->id !== (int) $numbermatch->id) {
            return ['section' => false, 'error' => 'conflict'];
        }
        if ($namematches !== []) {
            return ['section' => clone $namematches[0], 'error' => ''];
        }
        if ($numbermatch !== false) {
            return ['section' => clone $numbermatch, 'error' => ''];
        }
        return ['section' => false, 'error' => 'notfound'];
    }

    /**
     * Resolve (or create) the target section and write the requested section metadata.
     *
     * Resolution tries the explicit section number first and the section name second; an
     * unresolved name based request (sectionnum -1) creates a new section at the end of the course,
     * while an unresolved explicit number is created through the core course API (issue #13) and
     * only reported as a warning when the number still cannot be resolved. The section list is
     * reloaded through the reference so later entries of the same request resolve the touched
     * section.
     *
     * @param int $sectionnum Requested section number (-1 = resolve by name or create new).
     * @param string $name Section name from the request.
     * @param string|null $summary Section summary (HTML) from the request, null when omitted.
     * @param int $visible Requested visibility (0|1).
     * @param int $index Request section index, used for warning items.
     * @param int $courseid Course ID.
     * @param object $course Course record, needed by course_update_section().
     * @param array &$allsections Section records, reloaded on return.
     * @param array &$warnings Warning list, appended when the section cannot be created.
     * @param int|null $plannedsectionid Section id locked at planning time; null means create or legacy resolve.
     * @return array {section: ?object, failure: ?array} Section null + failure null means "skip".
     */
    public static function resolve_and_prepare_section(
        int $sectionnum,
        string $name,
        ?string $summary,
        int $visible,
        int $index,
        int $courseid,
        object $course,
        array &$allsections,
        array &$warnings,
        ?int $plannedsectionid = null
    ): array {
        if ($plannedsectionid !== null && $plannedsectionid > 0) {
            $section = false;
            foreach ($allsections as $candidate) {
                if ((int) $candidate->id === $plannedsectionid) {
                    $section = clone $candidate;
                    break;
                }
            }
            if ($section === false) {
                return ['section' => null, 'failure' => self::failure(
                    'populatepartial',
                    'sections[' . $index . ']',
                    get_string('populateerror_partial', 'local_mcp')
                )];
            }
        } else {
            $checked = self::resolve_section_checked($sectionnum, $name, $allsections);
            if (($checked['error'] ?? '') === 'ambiguous' || ($checked['error'] ?? '') === 'conflict') {
                return ['section' => null, 'failure' => self::failure(
                    'populatesectionconflict',
                    'sections[' . $index . ']',
                    get_string('populateerror_sectionconflict', 'local_mcp')
                )];
            }
            $section = $checked['section'];
        }
        $issectionnew = false;
        if ($section === false && $sectionnum >= 0) {
            if ($sectionnum === 0) {
                // The general section (0) always exists in a course: it cannot be missing, report
                // instead of silently creating sections up to number 0.
                $warnings[] = ['warningcode' => 'populatesectionnotfound', 'item' => 'sections[' . $index . ']',
                    'message' => get_string('populateerror_sectionnotfound', 'local_mcp')];
                return ['section' => null, 'failure' => null];
            }
            // An explicit section number that does not exist yet (for example a course holding only
            // the general section): create exactly that number through the core course API instead
            // of silently skipping the whole entry.
            try {
                // Core appends a new section and only then moves it to the requested position, so a
                // course holding fewer sections than requested would end up with a lower number.
                // Ensuring every number up to the target exists pins the requested number itself.
                course_create_sections_if_missing($course, range(1, (int) $sectionnum));
                $allsections = self::load_sections($courseid);
            } catch (\moodle_exception $e) {
                debugging('MCPPopulateCourse section creation failure (course ' . $courseid . ', section ' .
                    $sectionnum . '): ' . $e->getMessage(), DEBUG_DEVELOPER);
                return ['section' => null, 'failure' => self::failure(
                    'populatedb',
                    'sections[' . $index . ']',
                    get_string('populateerror_db', 'local_mcp')
                )];
            }
            $section = self::resolve_section($sectionnum, $name, $allsections);
            if ($section === false) {
                // Creation did not produce the requested number: report it instead of guessing.
                $warnings[] = ['warningcode' => 'populatesectionnotfound', 'item' => 'sections[' . $index . ']',
                    'message' => get_string('populateerror_sectionnotfound', 'local_mcp')];
                return ['section' => null, 'failure' => null];
            }
            // The freshly created section is still empty: write the requested metadata below.
            $issectionnew = true;
        }

        if ($section === false) {
            // Unresolved section (sectionnum -1 without a name match): create a new one at the end.
            try {
                // Note: course_create_section() returns the new course_sections record, not just its id.
                $newsection = course_create_section($courseid);
            } catch (\moodle_exception $e) {
                debugging('MCPPopulateCourse section creation failure (course ' . $courseid . '): ' .
                    $e->getMessage(), DEBUG_DEVELOPER);
                return ['section' => null, 'failure' => self::failure(
                    'populatedb',
                    'sections[' . $index . ']',
                    get_string('populateerror_db', 'local_mcp')
                )];
            }
            if (empty($newsection->id) || empty($newsection->section)) {
                debugging('MCPPopulateCourse section creation returned an incomplete record (course ' .
                    $courseid . ')', DEBUG_DEVELOPER);
                return ['section' => null, 'failure' => self::failure(
                    'populatedb',
                    'sections[' . $index . ']',
                    get_string('populateerror_db', 'local_mcp')
                )];
            }
            $section = clone $newsection;
            $issectionnew = true;
        }

        // Write the section metadata only when it actually differs from the request. The name check
        // is case-insensitive to mirror resolve_section(): a case-only change must not rewrite the section.
        // A null summary means the request omitted it: keep the stored value and do not rewrite it (#64).
        $summarychanged = $summary !== null
            && content_helper::collation_key((string) $section->summary) !== content_helper::collation_key($summary);
        if (
            $issectionnew || ($name !== ''
                && content_helper::collation_key((string) $section->name) !== content_helper::collation_key($name))
                || (int) $section->visible !== $visible
                || $summarychanged
        ) {
            $sectiondata = (object) [
                'visible' => $visible,
            ];
            if ($summary !== null) {
                // Explicit summary (including an empty string) is always sent so it can clear the field (#63).
                $sectiondata->summaryformat = FORMAT_HTML;
                $sectiondata->summary = $summary;
            }
            if ($name !== '') {
                $sectiondata->name = $name;
            }
            try {
                course_update_section($course, $section, $sectiondata);
            } catch (\moodle_exception $e) {
                debugging('MCPPopulateCourse section update failure (course ' . $courseid . '): ' .
                    $e->getMessage(), DEBUG_DEVELOPER);
                return ['section' => null, 'failure' => self::failure(
                    'populatedb',
                    'sections[' . $index . ']',
                    get_string('populateerror_db', 'local_mcp')
                )];
            }
        }

        // Refresh the section list so later entries resolve the section we have just touched.
        try {
            $allsections = self::load_sections($courseid);
        } catch (\dml_exception $e) {
            debugging('MCPPopulateCourse sections reload DB failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return ['section' => null, 'failure' => self::failure(
                'populatedb',
                'sections[' . $index . ']',
                get_string('populateerror_db', 'local_mcp')
            )];
        }

        return ['section' => $section, 'failure' => null];
    }

    /**
     * Rollback a delegated transaction without losing the original Throwable.
     *
     * rollback() always rethrows. A disposed transaction must not be rolled back again.
     *
     * @param \moodle_transaction $transaction Delegated transaction from start_delegated_transaction().
     * @param \Throwable $error Original failure.
     */
    protected static function rollback_quietly(\moodle_transaction $transaction, \Throwable $error): void {
        if ($transaction->is_disposed()) {
            return;
        }
        try {
            $transaction->rollback($error);
        } catch (\Throwable $caught) {
            if ($caught !== $error) {
                debugging(
                    'MCPPopulateCourse rollback: ' . get_class($caught) . ': ' . $caught->getMessage(),
                    DEBUG_DEVELOPER
                );
            }
        }
    }

    /**
     * Roll back then return the original controlled payload (never commit after apply failure).
     *
     * @param \moodle_transaction $transaction Open delegated transaction.
     * @param populate_apply_exception $error Apply failure with payload.
     * @return array Controlled failure payload.
     */
    protected static function finish_failed_transaction(
        \moodle_transaction $transaction,
        populate_apply_exception $error
    ): array {
        self::rollback_quietly($transaction, $error);
        return $error->get_payload();
    }

    /**
     * Return a controlled failure payload for fatal infrastructure errors.
     *
     * @param string $warningcode Warning code identifying the failure.
     * @param string $item Item path affected by the failure.
     * @param string $message Human readable failure message.
     * @return array Controlled failure payload.
     */
    public static function failure(string $warningcode, string $item, string $message): array {
        return [
            'success' => false,
            'courseid' => 0,
            'sectionsprocessed' => 0,
            'modulescreated' => 0,
            'modulesupdated' => 0,
            'modulesdeleted' => 0,
            'modules' => [],
            'warnings' => [['warningcode' => $warningcode, 'item' => $item, 'message' => $message]],
        ];
    }
}
