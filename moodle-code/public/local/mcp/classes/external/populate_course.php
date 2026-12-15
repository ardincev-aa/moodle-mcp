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
     * Module types this web service is able to create.
     */
    protected const SUPPORTED_MODS = ['label', 'page', 'book', 'quiz', 'resource', 'url'];

    /** @return external_function_parameters Function parameters definition. */
    public static function execute_parameters(): external_function_parameters {
        $modulestructure = new external_single_structure([
            'modname' => new external_value(PARAM_ALPHA, 'Activity type to create: label|page|book|quiz|resource|url'),
            'name' => new external_value(PARAM_TEXT, 'Activity name', VALUE_DEFAULT, ''),
            'intro' => new external_value(PARAM_RAW, 'Activity description text', VALUE_DEFAULT, ''),
            'content' => new external_value(PARAM_RAW, 'Activity HTML content (label/page body)', VALUE_DEFAULT, ''),
            'visible' => new external_value(PARAM_INT, 'Whether the module is visible on the course page', VALUE_DEFAULT, 1),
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
            'maxgrade' => new external_value(PARAM_FLOAT, 'Maximum grade for the quiz activity', VALUE_DEFAULT, 10.0),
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
        ], 'Activity module definition');

        $sectionstructure = new external_single_structure([
            'sectionnum' => new external_value(
                PARAM_INT,
                'Target section number; -1 resolves by exact name match or creates a new one at the end',
                VALUE_DEFAULT,
                -1,
            ),
            'name' => new external_value(PARAM_TEXT, 'Section name used for resolution and update', VALUE_DEFAULT, ''),
            'summary' => new external_value(PARAM_RAW, 'Section summary text (HTML)', VALUE_DEFAULT, ''),
            'visible' => new external_value(PARAM_INT, 'Whether the section is visible', VALUE_DEFAULT, 1),
            'modules' => new external_multiple_structure($modulestructure, 'Modules to create in this section', VALUE_DEFAULT, []),
        ], 'Section definition');

        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'ID of the course to populate'),
            'mode' => new external_value(PARAM_ALPHA, 'Population mode: replace (delete existing modules) or append', VALUE_DEFAULT, 'replace'),
            'sections' => new external_multiple_structure($sectionstructure, 'Sections with their modules', VALUE_DEFAULT, []),
            'allow_shrink' => new external_value(
                PARAM_BOOL,
                'Allow replacing a quiz with fewer questions than it currently has',
                VALUE_DEFAULT,
                false
            ),
        ]);
    }

    /** @return external_single_structure Function result structure. */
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
     * @return array {success, courseid, sectionsprocessed, modulescreated, modulesupdated, modulesdeleted, modules, warnings}
     */
    public static function execute(
        int $courseid,
        string $mode = 'replace',
        array $sections = [],
        bool $allowshrink = false
    ): array {
        global $DB;

        // Reject any mode other than the two supported ones instead of silently
        // falling back to the destructive 'replace' behaviour.
        if (!in_array($mode, ['replace', 'append'], true)) {
            error_log('MCPPopulateCourse unsupported mode: ' . $mode);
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

        try {
            $course = get_course($courseid);
        } catch (\dml_exception $e) {
            error_log('MCPPopulateCourse course lookup DB failure: ' . $e->getMessage());
            return self::failure('populatedb', 'course', get_string('populateerror_db', 'local_mcp'));
        } catch (\moodle_exception $e) {
            // Missing or inaccessible course.
            error_log('MCPPopulateCourse course resolution failure: ' . $e->getMessage());
            return self::failure('populatecourseinvalid', 'course', get_string('populateerror_courseinvalid', 'local_mcp'));
        }

        $context = \context_course::instance($courseid);
        self::validate_context($context);
        require_capability('moodle/course:manageactivities', $context);

        // Load all sections once so name resolution works on every database backend.
        try {
            $allsections = self::load_sections($courseid);
        } catch (\dml_exception $e) {
            error_log('MCPPopulateCourse sections DB failure: ' . $e->getMessage());
            return self::failure('populatedb', 'sections', get_string('populateerror_db', 'local_mcp'));
        }

        $warnings = [];
        $mode = ($mode === 'append') ? 'append' : 'replace';
        $modulescreated = 0;
        $modulesupdated = 0;
        $modulesdeleted = 0;
        $sectionsprocessed = 0;
        // Per-module action report for the response (action + final cmid of every module).
        $modulereport = [];

        // A module declaring an idnumber may be matched in another section, so its current row
        // must survive the leftover cleanup of the section it still belongs to.
        $claimedidnumbers = self::collect_claimed_idnumbers((array) $sections);
        // Course-wide idnumber index (replace mode only): built once so a renamed or moved
        // activity keeps its cmid; process_module() refreshes it after every move.
        $idnumberindex = [];
        if ($mode === 'replace') {
            try {
                $idnumberindex = self::index_course_modules_by_idnumber(get_fast_modinfo($course));
            } catch (\moodle_exception $e) {
                debugging('MCPPopulateCourse idnumber index failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
                return self::failure('populatedb', 'sections', get_string('populateerror_db', 'local_mcp'));
            }
        }

        foreach ((array) $sections as $index => $rawsection) {
            $name = isset($rawsection['name']) ? (string) $rawsection['name'] : '';
            $summary = isset($rawsection['summary']) ? (string) $rawsection['summary'] : '';
            $visible = isset($rawsection['visible']) ? max(0, min(1, (int) $rawsection['visible'])) : 1;
            $modules = isset($rawsection['modules']) && is_array($rawsection['modules']) ? $rawsection['modules'] : [];

            $sectionnum = (int) ($rawsection['sectionnum'] ?? -1);
            $sectionresult = self::resolve_and_prepare_section(
                $sectionnum,
                $name,
                $summary,
                $visible,
                $index,
                $courseid,
                $course,
                $allsections,
                $warnings
            );
            if ($sectionresult['failure'] !== null) {
                return $sectionresult['failure'];
            }
            if ($sectionresult['section'] === null) {
                // Missing explicit section number: the warning was already collected by the helper.
                continue;
            }
            $section = $sectionresult['section'];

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
                    error_log('MCPPopulateCourse modinfo fetch failure (course ' . $courseid . '): ' . $e->getMessage());
                    return self::failure('populatedb', 'sections[' . $index . ']', get_string('populateerror_db', 'local_mcp'));
                }

                // Build a FIFO map keyed by "modname|name" so duplicate names are matched in order.
                $existingcmlist = self::index_existing_modules($freshmodinfo, (array) $sectioncminfo);
                // Keep the unmanaged modules (qbank, forum, ...) in the section sequence: the reorder
                // step rewrites the whole sequence, so they must be seeded before schema modules.
                $orderedcmids = self::preserved_module_cmids($freshmodinfo, (array) $sectioncminfo);
            }

            // Create or update the requested modules in schema order.
            foreach ($modules as $mindex => $module) {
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
                    $idnumberindex
                );
                if ($failure !== null) {
                    return $failure;
                }
            }

            // Replace mode leftovers: delete existing modules that the schema did not match.
            if ($mode === 'replace') {
                self::delete_leftover_modules(
                    $existingcmlist,
                    $orderedcmids,
                    $warnings,
                    $modulesdeleted,
                    $claimedidnumbers
                );

                // Reorder the section so modules follow the schema order.
                if (!empty($orderedcmids)) {
                    try {
                        self::reorder_section_modules((int) $section->id, $orderedcmids);
                    } catch (\Throwable $e) {
                        error_log('MCPPopulateCourse module reorder failure (section ' . (int) $section->section .
                            '): ' . $e->getMessage());
                        // Ordering is cosmetic: report it as a warning instead of failing the whole run.
                        $warnings[] = ['warningcode' => 'populatereorderfailed', 'item' => 'sections[' . $index . ']',
                            'message' => get_string('populateerror_reorderfailed', 'local_mcp')];
                    }
                }
            }

            // Reaching this point means the section carried by the request was resolved and processed.
            $sectionsprocessed++;
        }

        // One cache rebuild for the whole run keeps the course view consistent afterwards.
        try {
            rebuild_course_cache($courseid, true);
        } catch (\Throwable $e) {
            error_log('MCPPopulateCourse course cache rebuild failure: ' . $e->getMessage());
        }

        // Report the number of request sections that were actually processed (not the course total).
        return ['success' => true, 'courseid' => (int) $courseid, 'sectionsprocessed' => $sectionsprocessed,
            'modulescreated' => $modulescreated, 'modulesupdated' => $modulesupdated,
            'modulesdeleted' => $modulesdeleted, 'modules' => $modulereport, 'warnings' => $warnings];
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
    protected static function label_match_key(string $content): string {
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
    protected static function index_existing_modules(object $modinfo, array $sectioncminfo): array {
        global $DB;

        $existingcmlist = [];
        foreach ((array) $sectioncminfo as $cmid) {
            try {
                $existingcm = $modinfo->get_cm((int) $cmid);
            } catch (\moodle_exception $e) {
                error_log('MCPPopulateCourse cm lookup failure (cmid ' . $cmid . '): ' . $e->getMessage());
                continue;
            }
            if ($existingcm === null) {
                continue;
            }
            // System / unmanaged modules (qbank, forum, ...) are not part of the schema: they are
            // skipped here, so they are never matched, never returned as leftovers and never deleted.
            if (!in_array(mb_strtolower(trim((string) $existingcm->modname)), self::SUPPORTED_MODS, true)) {
                continue;
            }
            // A label has no stable name: match it by the hash of the text stored in its intro
            // column, so an unchanged label is updated in place instead of recreated every run.
            if (mb_strtolower(trim((string) $existingcm->modname)) === 'label') {
                $existingintro = (string) $DB->get_field('label', 'intro', ['id' => (int) $existingcm->instance]);
                $key = 'label|#' . self::label_match_key($existingintro);
            } else {
                $key = mb_strtolower(trim($existingcm->modname)) . '|' . mb_strtolower(trim((string) $existingcm->name));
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
    protected static function index_course_modules_by_idnumber(object $modinfo): array {
        $idnumberindex = [];
        foreach ($modinfo->get_cms() as $cm) {
            $modname = mb_strtolower(trim((string) $cm->modname));
            if (!in_array($modname, self::SUPPORTED_MODS, true)) {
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
    protected static function collect_claimed_idnumbers(array $sections): array {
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
     * Drop one course module from the FIFO leftover map of a section.
     *
     * An idnumber-matched module may still be indexed under its old name (rename) or under a
     * label content key, so every key is scanned by cmid; empty keys are removed so the leftover
     * cleanup never iterates over consumed modules.
     *
     * @param array &$existingcmlist FIFO map of existing modules, modified in place.
     * @param int $cmid Course module id to drop.
     */
    protected static function remove_cm_from_existing_list(array &$existingcmlist, int $cmid): void {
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
    protected static function move_matched_module(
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

        $cmrecord = get_coursemodule_from_id('', $cmid, 0, false, MUST_EXIST);
        moveto_module($cmrecord, $section);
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
    protected static function preserved_module_cmids(object $modinfo, array $sectioncminfo): array {
        $preservedcmids = [];
        foreach ((array) $sectioncminfo as $cmid) {
            try {
                $existingcm = $modinfo->get_cm((int) $cmid);
            } catch (\moodle_exception $e) {
                error_log('MCPPopulateCourse cm lookup failure (cmid ' . $cmid . '): ' . $e->getMessage());
                continue;
            }
            if ($existingcm === null) {
                continue;
            }
            if (!in_array(mb_strtolower(trim((string) $existingcm->modname)), self::SUPPORTED_MODS, true)) {
                $preservedcmids[] = (int) $existingcm->id;
            }
        }
        return $preservedcmids;
    }

    /**
     * Delete the existing modules of a section that the schema did not match (replace mode).
     *
     * Modules whose delete fails are remembered and appended to the ordered sequence so the
     * reorder step of the caller can keep them attached to the course page: they still exist in
     * course_modules, so dropping them from the sequence would hide them from the course view.
     *
     * @param array $existingcmlist FIFO map of unused existing modules ("modname|name" => cm list).
     * @param array &$orderedcmids Final cmid sequence of the section, extended with failed deletes.
     * @param array &$warnings Warning list, appended on every failed delete.
     * @param int &$modulesdeleted Deleted module counter, incremented on success.
     * @param array $claimedidnumbers "modname|idnumber" keys requested by the schema (any section).
     */
    protected static function delete_leftover_modules(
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
                    course_delete_module($cmidtodelete);
                    $modulesdeleted++;
                } catch (\moodle_exception $e) {
                    error_log('MCPPopulateCourse module delete failure (cmid ' . $cmidtodelete . '): ' .
                        $e->getMessage());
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
     * @return array|null Failure payload for a short circuit, null when the module was handled.
     */
    protected static function process_module(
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
        array &$idnumberindex
    ): ?array {
        try {
            $modname = mb_strtolower(trim((string) ($module['modname'] ?? '')));
            $modulename = trim((string) ($module['name'] ?? ''));

            // Replace mode, stage 1: an explicit idnumber identifies the module course-wide, so a
            // renamed or moved activity keeps its cmid instead of being recreated elsewhere.
            $matchedcm = null;
            if ($mode === 'replace') {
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
            // same (modname, name).
            if ($mode === 'replace' && $matchedcm === null) {
                if ($modname === 'label') {
                    // Labels are matched by their effective text, because their module name is not
                    // stable: an unchanged label keeps its cmid, while changed content produces a
                    // different hash and falls through to creation (old label becomes a leftover).
                    $labelcontent = trim((string) ($module['content'] ?? ''));
                    if ($labelcontent === '') {
                        $labelcontent = trim((string) ($module['intro'] ?? ''));
                    }
                    if ($labelcontent === '') {
                        $labelcontent = trim((string) ($module['name'] ?? ''));
                    }
                    $key = 'label|#' . self::label_match_key($labelcontent);
                } else {
                    $key = $modname . '|' . mb_strtolower(trim((string) ($module['name'] ?? '')));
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
                    $updated = self::update_module(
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
                    if ($e instanceof \moodle_exception && $e->errorcode === 'quizshrinkblocked') {
                        // The truncation gate is a hard refusal: reject the whole request.
                        throw $e;
                    }
                    error_log('MCPPopulateCourse module update failure in sections[' . $index . '][' . $mindex .
                        ']: ' . $e->getMessage());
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
                    // Update failed: keep the untouched module in the section sequence so the
                    // reorder step does not silently drop it from the course page.
                    $orderedcmids[] = (int) $matchedcm->id;
                }
            } else {
                try {
                    $created = self::create_module($course, $section, $module, $warnings);
                } catch (\required_capability_exception $e) {
                    // A capability rejection must abort the request, not be reported as a DB error.
                    throw $e;
                } catch (\Throwable $e) {
                    error_log('MCPPopulateCourse module handling failure in sections[' . $index . '][' . $mindex .
                        ']: ' . $e->getMessage());
                    return self::failure(
                        'populatedb',
                        'sections[' . $index . '][modules][' . $mindex . ']',
                        get_string('populateerror_db', 'local_mcp')
                    );
                }
                if (is_array($created) && !empty($created['cmid'])) {
                    $modulescreated++;
                    self::apply_idnumber((int) $created['cmid'], $module, $warnings);
                    // create_module() reports the course module id of the new activity.
                    $orderedcmids[] = (int) $created['cmid'];
                    $modulereport[] = ['modname' => $modname, 'name' => $modulename,
                        'action' => 'created', 'cmid' => (int) $created['cmid']];
                }
            }
        } catch (\required_capability_exception $e) {
            // A capability rejection must abort the whole request (issue #12), not be downgraded to
            // a "DB error" failure that silently loses the affected module.
            throw $e;
        } catch (\moodle_exception $e) {
            if ($e->errorcode === 'quizshrinkblocked') {
                // The truncation gate is a hard refusal (issue #43): let it propagate as-is so the
                // caller sees the real reason and the allow_shrink hint instead of a generic DB error.
                throw $e;
            }
            error_log('MCPPopulateCourse module dispatch failure in sections[' . $index . '][' . $mindex .
                ']: ' . $e->getMessage());
            return self::failure(
                'populatedb',
                'sections[' . $index . '][modules][' . $mindex . ']',
                get_string('populateerror_db', 'local_mcp')
            );
        } catch (\Throwable $e) {
            error_log('MCPPopulateCourse module dispatch failure in sections[' . $index . '][' . $mindex .
                ']: ' . $e->getMessage());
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
    protected static function apply_idnumber(int $cmid, array $module, array &$warnings): void {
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
    protected static function load_sections(int $courseid): array {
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
     */
    protected static function resolve_section(int $sectionnum, string $name, array $allsections): object|false {
        // 1) Name match (case-insensitive trim): stable across section renumbering.
        if ($name !== '') {
            $needle = mb_strtolower(trim($name));
            foreach ($allsections as $s) {
                if (mb_strtolower(trim((string) $s->name)) === $needle) {
                    return clone $s;
                }
            }
        }

        // 2) Fallback: exact numeric match (explicit section number).
        if ($sectionnum >= 0) {
            foreach ($allsections as $s) {
                if ((int) $s->section === $sectionnum) {
                    return clone $s;
                }
            }
        }

        return false;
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
     * @param string $summary Section summary (HTML) from the request.
     * @param int $visible Requested visibility (0|1).
     * @param int $index Request section index, used for warning items.
     * @param int $courseid Course ID.
     * @param object $course Course record, needed by course_update_section().
     * @param array &$allsections Section records, reloaded on return.
     * @param array &$warnings Warning list, appended when the section cannot be created.
     * @return array {section: ?object, failure: ?array} Section null + failure null means "skip".
     */
    protected static function resolve_and_prepare_section(
        int $sectionnum,
        string $name,
        string $summary,
        int $visible,
        int $index,
        int $courseid,
        object $course,
        array &$allsections,
        array &$warnings
    ): array {
        $section = self::resolve_section($sectionnum, $name, $allsections);
        $issectionnew = false;
        if ($section === false && $sectionnum >= 0) {
            // An explicit section number that does not exist yet (for example a course holding only
            // the general section): create exactly that number through the core course API instead
            // of silently skipping the whole entry.
            try {
                // Core appends a new section and only then moves it to the requested position, so a
                // course holding fewer sections than requested would end up with a lower number.
                // Ensuring every number up to the target exists pins the requested number itself.
                course_create_sections_if_missing($course, range(1, max(1, (int) $sectionnum)));
                $allsections = self::load_sections($courseid);
            } catch (\moodle_exception $e) {
                error_log('MCPPopulateCourse section creation failure (course ' . $courseid . ', section ' .
                    $sectionnum . '): ' . $e->getMessage());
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
                // course_create_section() returns the new course_sections record, not just its id.
                $newsection = course_create_section($courseid);
            } catch (\moodle_exception $e) {
                error_log('MCPPopulateCourse section creation failure (course ' . $courseid . '): ' . $e->getMessage());
                return ['section' => null, 'failure' => self::failure(
                    'populatedb',
                    'sections[' . $index . ']',
                    get_string('populateerror_db', 'local_mcp')
                )];
            }
            if (empty($newsection->id) || empty($newsection->section)) {
                error_log('MCPPopulateCourse section creation returned an incomplete record (course ' . $courseid . ')');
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
        if (
            $issectionnew || ($name !== '' && mb_strtolower(trim((string) $section->name)) !== mb_strtolower(trim($name)))
                || (int) $section->visible !== $visible
        ) {
            $sectiondata = (object) [
                'summaryformat' => FORMAT_HTML,
                'visible' => $visible,
            ];
            if ($name !== '') {
                $sectiondata->name = $name;
            }
            if ($summary !== '') {
                $sectiondata->summary = $summary;
            }
            try {
                course_update_section($course, $section, $sectiondata);
            } catch (\moodle_exception $e) {
                error_log('MCPPopulateCourse section update failure (course ' . $courseid . '): ' . $e->getMessage());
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
            error_log('MCPPopulateCourse sections reload DB failure: ' . $e->getMessage());
            return ['section' => null, 'failure' => self::failure(
                'populatedb',
                'sections[' . $index . ']',
                get_string('populateerror_db', 'local_mcp')
            )];
        }

        return ['section' => $section, 'failure' => null];
    }

    /**
     * Create a single module (activity/resource) inside the given section.
     *
     * Delegates quiz creation to create_quiz::execute(). Supports page, label and book modules.
     *
     * @param object $course Course record.
     * @param object $section Target section record.
     * @param array $module Validated schema definition of the module.
     * @param array &$warnings Warning list, appended on recoverable failures.
     * @return array|false ['cmid' => int, 'instance' => int] on success, false on a recoverable failure.
     * @throws \required_capability_exception When the user may not add instances of this module type.
     */
    protected static function create_module(
        object $course,
        object $section,
        array $module,
        array &$warnings
    ): array|false {
        if (!isset($module['modname']) || !is_string($module['modname'])) {
            return false;
        }

        $modtype = mb_strtolower(trim((string) $module['modname']));
        if (!in_array($modtype, self::SUPPORTED_MODS, true)) {
            // Unsupported type: report it and skip instead of creating a wrong module.
            $warnings[] = ['warningcode' => 'populateunsupportedmod', 'item' => (string) ($module['name'] ?? ''),
                'message' => get_string('populateerror_unsupportedmod', 'local_mcp')];
            return false;
        }

        $name = isset($module['name']) ? trim((string) $module['name']) : '';
        if ($name === '') {
            $warnings[] = ['warningcode' => 'populatenamerequired', 'item' => '',
                'message' => get_string('populateerror_namerequired', 'local_mcp')];
            return false;
        }

        if ($modtype === 'url' && trim((string) ($module['externalurl'] ?? '')) === '') {
            // The url_add_instance() function stores externalurl as-is; an empty URL breaks the link.
            $warnings[] = ['warningcode' => 'populateurlrequired', 'item' => $name,
                'message' => get_string('populateerror_urlrequired', 'local_mcp')];
            return false;
        }

        // Defence in depth: db/services.php only gates the whole service with
        // moodle/course:manageactivities, while add_moduleinfo() does not check the per-activity
        // capability on its own (course/modedit.php performs it before calling add_moduleinfo()).
        // required_capability_exception is rethrown by process_module() so a permission denial
        // aborts the request instead of being downgraded to a per-module database warning.
        require_capability('mod/' . $modtype . ':addinstance', \context_course::instance((int) $course->id));

        // Per-module metadata is read from the validated payload: execute_parameters() declares
        // defaults for every optional field, so the array keys are always present here.
        $intro = (string) ($module['intro'] ?? '');
        $content = (string) ($module['content'] ?? '');
        $visible = max(0, min(1, (int) ($module['visible'] ?? 1)));

        if ($modtype === 'quiz') {
            // Quiz creation is delegated to create_quiz so the quiz logic lives in one place.
            $questionids = array_values(array_map('intval', (array) ($module['questionids'] ?? [])));
            $maxgrade = (float) ($module['maxgrade'] ?? 10.0);

            return self::create_quiz_module($course, $section, $name, $intro, $questionids, $maxgrade, $warnings);
        }

        try {
            $moduleinfo = self::build_module_info(
                $modtype,
                (int) $course->id,
                (object) $section,
                $name,
                $intro,
                $content,
                $visible
            );
            if ($modtype === 'resource') {
                // resource_add_instance() moves the files of draft area 'files' into mod_resource/content
                // through resource_set_mainfile(); display (0..6) drives how the file is shown.
                $moduleinfo->files = (int) ($module['draftitemid'] ?? 0);
                $moduleinfo->display = max(0, min(6, (int) ($module['display'] ?? 0)));
                $moduleinfo->showexpanded = 1;
            }
            if ($modtype === 'url') {
                // The url_add_instance() function reads externalurl and display; url_fix_submitted_url()
                // normalises the value, so the raw URL is safe to pass through.
                $moduleinfo->externalurl = (string) ($module['externalurl'] ?? '');
                $moduleinfo->display = max(0, min(6, (int) ($module['display'] ?? 0)));
                $moduleinfo->printintro = 0;
            }
            // add_moduleinfo() signature: ($moduleinfo, $course, $mform = null).
            $cm = add_moduleinfo($moduleinfo, $course);
        } catch (\Throwable $e) {
            error_log('MCPPopulateCourse module creation failure (' . $modtype . '): ' . $e->getMessage());
            $warnings[] = ['warningcode' => 'populatemodcreatefailed', 'item' => $name,
                'message' => get_string('populateerror_modcreatefailed', 'local_mcp')];
            return false;
        }

        // Insert chapters for book modules.
        if ($modtype === 'book' && isset($module['chapters']) && is_array($module['chapters'])) {
            self::add_book_chapters((int) $cm->instance, (int) $course->id, $name, (array) $module['chapters'], $warnings);
        }

        return ['cmid' => (int) $cm->coursemodule, 'instance' => (int) $cm->instance];
    }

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
     * @param array &$warnings Warning list, appended on recoverable failures.
     * @return array|false ['cmid' => int, 'instance' => int] on success, false on failure.
     */
    protected static function create_quiz_module(
        object $course,
        object $section,
        string $name,
        string $intro,
        array $questionids,
        float $maxgrade,
        array &$warnings
    ): array|false {
        try {
            $result = \local_mcp\external\create_quiz::execute(
                (int) $course->id,
                $name,
                $intro,
                (int) $section->section,
                $questionids,
                (float) $maxgrade
            );
        } catch (\required_capability_exception $e) {
            // Do not swallow a capability rejection: it must abort the whole populate run.
            throw $e;
        } catch (\Throwable $e) {
            error_log('MCPPopulateCourse quiz delegation failure: ' . $e->getMessage());
            $warnings[] = ['warningcode' => 'populatequizfailed', 'item' => $name,
                'message' => get_string('populateerror_quizcreationfailed', 'local_mcp')];
            return false;
        }

        // Surface the warnings of the delegated call (e.g. questions the user may not use).
        foreach ((array) ($result['warnings'] ?? []) as $warning) {
            $warnings[] = $warning;
        }

        if (empty($result['success'])) {
            error_log('MCPPopulateCourse quiz creation failed (' . $name . ')');
            $warnings[] = ['warningcode' => 'populatequizfailed', 'item' => $name,
                'message' => get_string('populateerror_quizcreationfailed', 'local_mcp')];
            return false;
        }

        return ['cmid' => (int) ($result['cmid'] ?? 0), 'instance' => (int) ($result['quizid'] ?? 0)];
    }

    /**
     * Build a moduleinfo object suitable for add_moduleinfo() for the supported module types.
     *
     * Only label, page and book are handled here; quiz is delegated to create_quiz. The common
     * fields below are the ones add_moduleinfo() reads unconditionally, the per-type fields are
     * the ones the *_add_instance() callbacks of the corresponding module require.
     */
    protected static function build_module_info(
        string $modtype,
        int $courseid,
        object $section,
        string $name,
        string $intro,
        string $content = '',
        int $visible = 1
    ): object {
        global $DB;

        // add_moduleinfo() expects the modules.id (field 'module'), not just the module name.
        $moduleid = $DB->get_field('modules', 'id', ['name' => $modtype], MUST_EXIST);

        $moduleinfo = (object) [
            'modulename' => $modtype,
            'module' => (int) $moduleid,
            'course' => $courseid,
            'section' => (int) ($section->section ?? 0),
            'name' => $name,
            'intro' => $intro,
            'introformat' => FORMAT_HTML,
            'visible' => $visible,
            'visibleoncoursepage' => 1,
            'cmidnumber' => '',
            'availabilityconditionsjson' => '',
            'completion' => 0,
        ];

        switch ($modtype) {
            case 'label':
                // A label has no content column: its whole text is stored in the intro field.
                $moduleinfo->intro = $content !== '' ? $content : ($intro !== '' ? $intro : $name);
                $moduleinfo->introformat = FORMAT_HTML;
                break;

            case 'page':
                $moduleinfo->content = $content !== '' ? $content : $name;
                $moduleinfo->contentformat = FORMAT_HTML;
                $moduleinfo->display = 0;
                $moduleinfo->printheading = 1;
                $moduleinfo->printintro = 0;
                // page_add_instance() reads this field unconditionally.
                $moduleinfo->printlastmodified = 1;
                break;

            case 'book':
                // Chapters are inserted separately after the book instance exists.
                $moduleinfo->numbering = 0;
                $moduleinfo->navstyle = 1;
                $moduleinfo->customtitles = 0;
                break;

            case 'resource':
                // resource_set_display_options() reads these fields unconditionally as soon as the
                // display mode is POPUP, so pre-seed the form defaults here; the real draft item id
                // and display mode are filled in by create_module() right before add_moduleinfo().
                $moduleinfo->printintro = 0;
                $moduleinfo->popupwidth = 620;
                $moduleinfo->popupheight = 450;
                break;

            case 'url':
                // The url_add_instance() function reads popupwidth/popupheight when display is POPUP,
                // so pre-seed the form defaults like the resource case does.
                $moduleinfo->printintro = 0;
                $moduleinfo->popupwidth = 620;
                $moduleinfo->popupheight = 450;
                break;
        }

        return $moduleinfo;
    }

    /**
     * Insert chapters into a book and reset the course cache.
     *
     * @param int $bookid Book instance id.
     * @param int $courseid Course id used to reset the course cache after chapter changes.
     * @param string $title Book title (used in warning messages).
     * @param array $chapters Chapter definitions.
     * @param array &$warnings Warning list, appended on recoverable failures.
     */
    protected static function add_book_chapters(
        int $bookid,
        int $courseid,
        string $title,
        array $chapters,
        array &$warnings
    ): void {
        global $DB;

        try {
            // Chapter order is stored in pagenum: the first chapter gets 1.
            $pagenum = 0;
            $now = time();
            foreach ($chapters as $rawchap) {
                $chaptername = trim((string) ($rawchap['title'] ?? ''));
                if ($chaptername === '') {
                    // A chapter without a title would break the book navigation.
                    continue;
                }
                $contenttext = (string) ($rawchap['content'] ?? '');
                $subchapter = max(0, (int) ($rawchap['subchapter'] ?? 0));

                // Column set matching the mod/book book_chapters schema in Moodle 5.1.
                $DB->insert_record('book_chapters', [
                    'bookid' => $bookid,
                    'pagenum' => ++$pagenum,
                    'subchapter' => $subchapter,
                    'title' => $chaptername,
                    'content' => $contenttext,
                    'contentformat' => FORMAT_HTML,
                    'hidden' => 0,
                    'timecreated' => $now,
                    'timemodified' => $now,
                    'importsrc' => '',
                ]);
            }

            // Reset the course cache so the freshly inserted chapters are visible immediately.
            // book_preload_chapters() reads the DB directly, but the coursemodinfo cache must be
            // invalidated after a content change (see rebuild_course_cache() docblock).
            rebuild_course_cache($courseid, true);
        } catch (\moodle_exception $e) {
            // \dml_exception extends \moodle_exception, so this also covers database failures.
            error_log('MCPPopulateCourse add_book_chapters failure (book id=' . $bookid . '): ' . $e->getMessage());
            $warnings[] = ['warningcode' => 'populatebookchaptersfailed', 'item' => $title,
                'message' => get_string('populateerror_bookchaptersfailed', 'local_mcp')];
        }
    }

    /**
     * Update an existing module in place, preserving its cmid and instance id.
     *
     * Module metadata is refreshed through update_moduleinfo(); quiz updates are delegated to
     * create_quiz::update_quiz() so the quiz logic lives in one place. Book chapters are fully
     * re-synchronised after a book update.
     *
     * @param object $course Course record.
     * @param object $section Target section record (used for context checks).
     * @param object $cm Existing course module record to update in place.
     * @param array $module Validated schema definition of the module.
     * @param array &$warnings Warning list, appended on recoverable failures.
     * @param bool $allowshrink When true, permits replacing a quiz with fewer questions.
     * @return array|false ['action' => 'updated', 'cmid' => int] on success, false on a recoverable failure.
     */
    protected static function update_module(
        object $course,
        object $section,
        object $cm,
        array $module,
        array &$warnings,
        bool $allowshrink = false
    ): array|false {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/modlib.php');

        $modtype = mb_strtolower(trim((string) ($module['modname'] ?? '')));
        if (!in_array($modtype, self::SUPPORTED_MODS, true)) {
            // Unsupported type: report it and skip instead of updating a wrong module.
            $warnings[] = ['warningcode' => 'populateunsupportedmod', 'item' => (string) ($module['name'] ?? ''),
                'message' => get_string('populateerror_unsupportedmod', 'local_mcp')];
            return false;
        }

        $name = trim((string) ($module['name'] ?? ''));
        if ($name === '') {
            $warnings[] = ['warningcode' => 'populatenamerequired', 'item' => '',
                'message' => get_string('populateerror_namerequired', 'local_mcp')];
            return false;
        }
        if ($modtype === 'url' && trim((string) ($module['externalurl'] ?? '')) === '') {
            // The url_update_instance() function stores externalurl as-is; an empty URL breaks the link.
            $warnings[] = ['warningcode' => 'populateurlrequired', 'item' => $name,
                'message' => get_string('populateerror_urlrequired', 'local_mcp')];
            return false;
        }

        // Per-module metadata is read from the validated payload: execute_parameters() declares
        // defaults for every optional field, so the array keys are always present here.
        $intro = (string) ($module['intro'] ?? '');
        $content = (string) ($module['content'] ?? '');
        $visible = max(0, min(1, (int) ($module['visible'] ?? 1)));

        if ($modtype === 'quiz') {
            // Quiz update is delegated to create_quiz so the quiz logic lives in one place.
            $questionids = array_values(array_map('intval', (array) ($module['questionids'] ?? [])));
            $maxgrade = (float) ($module['maxgrade'] ?? 10.0);

            return self::update_quiz_module(
                $course,
                $cm,
                $name,
                $intro,
                $questionids,
                $maxgrade,
                $visible,
                $warnings,
                $allowshrink
            );
        }

        // get_cm() hands back a read-only cm_info wrapper, while update_moduleinfo() writes the
        // raw course_modules row and reads $cm->modname; get_coursemodule_from_id() returns exactly
        // that shape (plain record + modname).
        $cm = get_coursemodule_from_id('', (int) $cm->id, 0, false, MUST_EXIST);

        try {
            // get_moduleinfo_data() returns array($cm, $context, $module, $data, $cw): unpack the
            // tuple so $data is the moduleinfo object (not the list itself). The third element is
            // the module DB record, so it must not shadow the schema $module array.
            [$cm, $context, $modulerecord, $data, $cw] = get_moduleinfo_data($cm, $course);
            $data->name = $name;
            $data->intro = $intro;
            $data->introformat = FORMAT_HTML;
            $data->introeditor = ['text' => $intro, 'format' => FORMAT_HTML, 'itemid' => 0];
            $data->visible = $visible;

            if ($modtype === 'label') {
                // A label has no content column: its whole text is stored in the intro field.
                $data->intro = $content !== '' ? $content : ($intro !== '' ? $intro : $name);
                $data->introeditor = ['text' => $data->intro, 'format' => FORMAT_HTML, 'itemid' => 0];
            } else if ($modtype === 'page') {
                // page_update_instance() rebuilds the serialised display options from these form
                // fields, so restore them from the stored displayoptions array instead of dropping them.
                $displayoptions = [];
                if (!empty($data->displayoptions)) {
                    $storedoptions = unserialize((string) $data->displayoptions, ['allowed_classes' => false]);
                    if (is_array($storedoptions)) {
                        $displayoptions = $storedoptions;
                    }
                }
                $data->printintro = (int) ($displayoptions['printintro'] ?? 0);
                $data->printlastmodified = (int) ($displayoptions['printlastmodified'] ?? 1);
                $data->popupwidth = (int) ($displayoptions['popupwidth'] ?? 620);
                $data->popupheight = (int) ($displayoptions['popupheight'] ?? 450);
                // page_update_instance() reads the content from this field.
                $data->page = ['text' => ($content !== '' ? $content : $name), 'format' => FORMAT_HTML, 'itemid' => 0];
            } else if ($modtype === 'resource') {
                // A draftitemid of 0 makes resource_set_mainfile() skip the file move, so the
                // existing content survives; the cmid is preserved and the core increments revision.
                $data->files = (int) ($module['draftitemid'] ?? 0);
                $data->display = max(0, min(6, (int) ($module['display'] ?? 0)));
                $data->popupwidth = 620;
                $data->popupheight = 450;
            } else if ($modtype === 'url') {
                // The url_update_instance() function reads externalurl and display; url_fix_submitted_url()
                // normalises the value, so the raw URL is safe to pass through.
                $data->externalurl = (string) ($module['externalurl'] ?? '');
                $data->display = max(0, min(6, (int) ($module['display'] ?? 0)));
                $data->printintro = 0;
                $data->popupwidth = 620;
                $data->popupheight = 450;
            }

            [$cm2, $moduleinfo] = update_moduleinfo($cm, $data, $course);
        } catch (\Throwable $e) {
            error_log('MCPPopulateCourse module update failure (' . $modtype . ', cmid ' . (int) $cm->id .
                '): ' . $e->getMessage());
            $warnings[] = ['warningcode' => 'populatemodupdatefailed', 'item' => $name,
                'message' => get_string('populateerror_modupdatefailed', 'local_mcp')];
            return false;
        }

        // Re-synchronise chapters for book modules after the instance update.
        if ($modtype === 'book' && isset($module['chapters']) && is_array($module['chapters'])) {
            self::sync_book_chapters((int) $cm->instance, (int) $course->id, $name, (array) $module['chapters'], $warnings);
        }

        return ['action' => 'updated', 'cmid' => (int) $cm->id];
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
    protected static function update_quiz_module(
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
            error_log('MCPPopulateCourse quiz update delegation failure: ' . $e->getMessage());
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
        error_log('MCPPopulateCourse quiz update failed (cmid ' . (int) $cm->id . ')');
        if (!$reportedfailure) {
            $warnings[] = ['warningcode' => 'populatequizupdatefailed', 'item' => $name,
                'message' => get_string('populateerror_quizupdatefailed', 'local_mcp')];
        }
        return false;
    }

    /**
     * Replace all chapters of a book and reset the course cache.
     *
     * The revision bump is handled by book_update_instance() inside update_moduleinfo();
     * this method only rewrites the chapter rows and invalidates the coursemodinfo cache.
     *
     * @param int $bookid Book instance id.
     * @param int $courseid Course id used to reset the course cache after chapter changes.
     * @param string $title Book title (used in warning messages).
     * @param array $chapters Chapter definitions.
     * @param array &$warnings Warning list, appended on recoverable failures.
     */
    protected static function sync_book_chapters(
        int $bookid,
        int $courseid,
        string $title,
        array $chapters,
        array &$warnings
    ): void {
        global $DB;

        try {
            // Resolve the course module for context and events.
            $cm = get_coursemodule_from_instance('book', $bookid);
            if ($cm === false) {
                $warnings[] = ['warningcode' => 'populatebookchaptersyncfailed', 'item' => $title,
                    'message' => get_string('populateerror_bookchapterssyncfailed', 'local_mcp')];
                return;
            }
            $context = \context_module::instance($cm->id);
            $book = $DB->get_record('book', ['id' => $bookid], '*', MUST_EXIST);

            // Remove old chapters: clean filearea and fire chapter_deleted events.
            $existing = $DB->get_records('book_chapters', ['bookid' => $bookid]);
            foreach ($existing as $chapter) {
                get_file_storage()->delete_area_files($context->id, 'mod_book', 'chapter', (int) $chapter->id);
                \mod_book\event\chapter_deleted::create_from_chapter($book, $context, $chapter)->trigger();
                $DB->delete_records('book_chapters', ['id' => (int) $chapter->id]);
            }

            // Chapter order is stored in pagenum: the first chapter gets 1.
            $pagenum = 0;
            $now = time();
            foreach ($chapters as $rawchap) {
                $chaptername = trim((string) ($rawchap['title'] ?? ''));
                if ($chaptername === '') {
                    // A chapter without a title would break the book navigation.
                    continue;
                }
                $contenttext = (string) ($rawchap['content'] ?? '');
                $subchapter = max(0, (int) ($rawchap['subchapter'] ?? 0));

                // Column set matching the mod/book book_chapters schema in Moodle 5.1.
                $newid = $DB->insert_record('book_chapters', [
                    'bookid' => $bookid,
                    'pagenum' => ++$pagenum,
                    'subchapter' => $subchapter,
                    'title' => $chaptername,
                    'content' => $contenttext,
                    'contentformat' => FORMAT_HTML,
                    'hidden' => 0,
                    'timecreated' => $now,
                    'timemodified' => $now,
                    'importsrc' => '',
                ]);

                // Fire chapter_created event for the newly inserted chapter.
                $newchapter = (object) [
                    'id' => (int) $newid,
                    'bookid' => $bookid,
                    'pagenum' => $pagenum,
                    'subchapter' => $subchapter,
                    'title' => $chaptername,
                    'content' => $contenttext,
                    'contentformat' => FORMAT_HTML,
                    'hidden' => 0,
                    'timecreated' => $now,
                    'timemodified' => $now,
                    'importsrc' => '',
                ];
                \mod_book\event\chapter_created::create_from_chapter($book, $context, $newchapter)->trigger();
            }

            // Reset the course cache so the replaced chapter set is visible immediately.
            // The revision bump itself is already done by book_update_instance() inside
            // update_moduleinfo(); bumping it here again would double-count.
            rebuild_course_cache($courseid, true);
        } catch (\moodle_exception $e) {
            // \dml_exception extends \moodle_exception, so this also covers database failures.
            error_log('MCPPopulateCourse sync_book_chapters failure (book id=' . $bookid . '): ' . $e->getMessage());
            $warnings[] = ['warningcode' => 'populatebookchaptersyncfailed', 'item' => $title,
                'message' => get_string('populateerror_bookchapterssyncfailed', 'local_mcp')];
        }
    }

    /**
     * Rewrite the sequence of a section so its modules follow the requested order.
     *
     * course_modules.section already points at the section for every module handled by
     * create_module()/update_module(), so only the ordering (the comma separated cmid list stored
     * in course_sections.sequence) has to be rewritten. A single row update by numeric id keeps
     * this cross-database safe (no LIKE, no text comparison, no concatenation).
     *
     * @param int $sectionid course_sections.id (the row id, not the section number).
     * @param array<int,int> $orderedcmids Final cmids in the order requested by the schema.
     */
    protected static function reorder_section_modules(int $sectionid, array $orderedcmids): void {
        global $DB;

        $sequence = [];
        foreach ($orderedcmids as $cmid) {
            $cmid = (int) $cmid;
            if ($cmid > 0) {
                $sequence[] = $cmid;
            }
        }
        if (empty($sequence)) {
            return;
        }

        $DB->set_field('course_sections', 'sequence', implode(',', $sequence), ['id' => $sectionid]);
    }

    /**
     * Return a controlled failure payload for fatal infrastructure errors.
     */
    protected static function failure(string $warningcode, string $item, string $message): array {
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
