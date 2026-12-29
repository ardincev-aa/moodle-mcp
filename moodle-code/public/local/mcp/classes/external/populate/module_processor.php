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
 * Module creation/update processor extracted from populate_course.
 *
 * Holds the per-module plumbing (building the moduleinfo object, calling
 * add_moduleinfo()/update_moduleinfo(), delegating quiz work to quiz_helper and
 * book chapters to book_helper) and the section sequence rewrite. Behaviour is
 * identical to the former populate_course methods; populate_course keeps thin
 * delegating wrappers so its public/web-service contract does not change.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class module_processor {
    /**
     * Module types this web service is able to create.
     */
    public const SUPPORTED_MODS = ['label', 'page', 'book', 'quiz', 'resource', 'url', 'assign'];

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
    public static function create_module(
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
        $intro = ($module['intro'] ?? null) === null ? '' : (string) $module['intro'];
        $content = ($module['content'] ?? null) === null ? '' : (string) $module['content'];
        $visible = max(0, min(1, (int) ($module['visible'] ?? 1)));

        if ($modtype === 'label') {
            $labeltext = label_text::resolve($module, null);
            $intro = $labeltext;
            $content = $labeltext;
        }

        if ($modtype === 'quiz') {
            // Quiz creation is delegated to create_quiz so the quiz logic lives in one place.
            $questionids = array_values(array_map('intval', (array) ($module['questionids'] ?? [])));
            $maxgrade = (float) ($module['maxgrade'] ?? 10.0);

            return quiz_helper::create_quiz_module(
                $course,
                $section,
                $name,
                $intro,
                $questionids,
                $maxgrade,
                max(0, min(1, (int) ($module['visible'] ?? 1))),
                $warnings
            );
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
                // The resource_add_instance() function moves the files of draft area 'files' into mod_resource/content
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
            if ($modtype === 'assign') {
                // Map the schema fields onto the moduleinfo object read by assign_add_instance()
                // and its assignsubmission_* plugin settings.
                assign_helper::apply_module_fields($moduleinfo, $module);
            }
            // The add_moduleinfo() helper takes the moduleinfo object and the course record.
            $cm = add_moduleinfo($moduleinfo, $course);
        } catch (\required_capability_exception $e) {
            // A capability rejection must abort the request, not be downgraded to a warning.
            throw $e;
        } catch (\Throwable $e) {
            debugging('MCPPopulateCourse module creation failure (' . $modtype . '): ' . $e->getMessage(), DEBUG_DEVELOPER);
            $warnings[] = ['warningcode' => 'populatemodcreatefailed', 'item' => $name,
                'message' => get_string('populateerror_modcreatefailed', 'local_mcp')];
            return false;
        }

        // Insert chapters for book modules.
        if ($modtype === 'book' && isset($module['chapters']) && is_array($module['chapters'])) {
            book_helper::add_book_chapters((int) $cm->instance, (int) $course->id, $name, (array) $module['chapters'], $warnings);
        }

        return ['cmid' => (int) $cm->coursemodule, 'instance' => (int) $cm->instance];
    }

    /**
     * Build a moduleinfo object suitable for add_moduleinfo() for the supported module types.
     *
     * Only label, page and book are handled here; quiz is delegated to create_quiz. The common
     * fields below are the ones add_moduleinfo() reads unconditionally, the per-type fields are
     * the ones the *_add_instance() callbacks of the corresponding module require.
     *
     * @param string $modtype Module type (label, page, book, resource, url).
     * @param int $courseid Course id.
     * @param object $section Target section record.
     * @param string $name Module name.
     * @param string $intro Module intro (HTML).
     * @param string $content Module content (HTML), label/page only.
     * @param int $visible Module visibility (0 or 1).
     * @return object Moduleinfo object ready for add_moduleinfo().
     */
    public static function build_module_info(
        string $modtype,
        int $courseid,
        object $section,
        string $name,
        string $intro,
        string $content = '',
        int $visible = 1
    ): object {
        global $DB;

        // The add_moduleinfo() helper expects the modules.id (field 'module'), not just the module name.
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
                $moduleinfo->intro = label_text::resolve(
                    ['content' => $content, 'intro' => $intro, 'name' => $name],
                    null
                );
                $moduleinfo->introformat = FORMAT_HTML;
                break;

            case 'page':
                $moduleinfo->content = $content !== '' ? $content : $name;
                $moduleinfo->contentformat = FORMAT_HTML;
                $moduleinfo->display = 0;
                $moduleinfo->printheading = 1;
                $moduleinfo->printintro = 0;
                // The page_add_instance() function reads this field unconditionally.
                $moduleinfo->printlastmodified = 1;
                break;

            case 'book':
                // Chapters are inserted separately after the book instance exists.
                $moduleinfo->numbering = 0;
                $moduleinfo->navstyle = 1;
                $moduleinfo->customtitles = 0;
                break;

            case 'resource':
                // The resource_set_display_options() function reads these fields unconditionally as soon as the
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

            case 'assign':
                // Assignment-specific fields (duedate, grade, submission flags) are applied by
                // assign_helper::apply_module_fields() right before add_moduleinfo().
                break;
        }

        return $moduleinfo;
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
    public static function update_module(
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

        // Raw incoming values: null means "keep the current value from the database",
        // an explicit empty string means "clear the field" (see #57/#61/#62).
        $nameraw = $module['name'] ?? null;
        $introraw = $module['intro'] ?? null;
        $contentraw = $module['content'] ?? null;
        $externalurlraw = $module['externalurl'] ?? null;
        $displayraw = $module['display'] ?? null;
        $visibleraw = $module['visible'] ?? null;

        // Per-module metadata defaults: execute_parameters() declares defaults for every
        // optional field, so the array keys are always present here. The actual merge with
        // the stored values happens right after get_moduleinfo_data().

        if ($modtype === 'quiz') {
            // Quiz update is delegated to create_quiz so the quiz logic lives in one place.
            // Raw values are used as-is (null → default, '' → explicit value); no DB merge needed.
            $name = trim((string) ($nameraw ?? ''));
            if ($name === '') {
                $warnings[] = ['warningcode' => 'populatenamerequired', 'item' => '',
                    'message' => get_string('populateerror_namerequired', 'local_mcp')];
                return false;
            }
            $intro = $introraw === null ? null : (string) $introraw;
            $visible = $visibleraw === null ? -1 : max(0, min(1, (int) $visibleraw));

            $questionids = array_values(array_map('intval', (array) ($module['questionids'] ?? [])));
            $maxgrade = ($module['maxgrade'] ?? null) === null ? null : (float) $module['maxgrade'];

            return quiz_helper::update_quiz_module(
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

        // The get_cm() method hands back a read-only cm_info wrapper, while update_moduleinfo() writes the
        // raw course_modules row and reads $cm->modname; get_coursemodule_from_id() returns exactly
        // that shape (plain record + modname).
        $cm = get_coursemodule_from_id('', (int) $cm->id, 0, false, MUST_EXIST);

        try {
            // The get_moduleinfo_data() function returns array($cm, $context, $module, $data, $cw): unpack the
            // tuple so $data is the moduleinfo object (not the list itself). The third element is
            // the module DB record, so it must not shadow the schema $module array.
            [$cm, $context, $modulerecord, $data, $cw] = get_moduleinfo_data($cm, $course);

            // Current stored values, read strictly before any overwrite (see #57/#61/#62).
            $currentname = (string) $data->name;
            $currentintro = (string) $data->intro;
            $currentpage = (string) ($data->content ?? '');
            $currentexternalurl = (string) ($data->externalurl ?? '');
            $currentdisplay = (int) ($data->display ?? 0);

            // Merge semantics: null keeps the current value; '' clears the field.
            // Name: null/'' keeps the current name (name is never empty).
            if ($nameraw === null || $nameraw === '') {
                $name = $currentname;
            } else {
                $name = trim((string) $nameraw);
            }
            if ($name === '') {
                $warnings[] = ['warningcode' => 'populatenamerequired', 'item' => '',
                    'message' => get_string('populateerror_namerequired', 'local_mcp')];
                return false;
            }
            // Intro: null keeps current; '' clears (non-label types).
            $intro = $introraw === null ? $currentintro : (string) $introraw;
            // Content: null keeps current page text; '' clears (no $name fallback).
            if ($contentraw === null) {
                $content = $currentpage;
            } else {
                $content = (string) $contentraw;
            }
            // Externalurl: null/'' keeps current; populateurlrequired only if both are empty.
            if ($externalurlraw === null || $externalurlraw === '') {
                $externalurl = $currentexternalurl;
            } else {
                $externalurl = trim((string) $externalurlraw);
            }
            if ($modtype === 'url' && $externalurl === '') {
                // The url_update_instance() function stores externalurl as-is; an empty URL breaks the link.
                $warnings[] = ['warningcode' => 'populateurlrequired', 'item' => $name,
                    'message' => get_string('populateerror_urlrequired', 'local_mcp')];
                return false;
            }
            // Visible: null keeps current visibility; otherwise clamp to 0/1.
            $visible = $visibleraw === null ? (int) $cm->visible : max(0, min(1, (int) $visibleraw));
            // Display: null keeps current; otherwise clamp to 0..6.
            $display = $displayraw === null ? $currentdisplay : max(0, min(6, (int) $displayraw));

            $data->name = $name;
            $data->visible = $visible;

            if ($modtype === 'label') {
                $labeltext = label_text::resolve($module, $currentintro);
                $data->intro = $labeltext;
                $data->introformat = FORMAT_HTML;
                $data->introeditor = [
                    'text' => $labeltext,
                    'format' => FORMAT_HTML,
                    'itemid' => IGNORE_FILE_MERGE,
                ];
            } else {
                $data->intro = $intro;
                $data->introformat = FORMAT_HTML;
                // IGNORE_FILE_MERGE makes update_moduleinfo() keep the existing intro files
                // untouched (draft itemid 0 would wipe the mod_<name>/intro filearea).
                $data->introeditor = ['text' => $intro, 'format' => FORMAT_HTML, 'itemid' => IGNORE_FILE_MERGE];
            }

            if ($modtype === 'page') {
                // The page_update_instance() function rebuilds the serialised display options from these form
                // fields, so restore them from the stored displayoptions array instead of dropping them.
                $displayoptions = [];
                if (!empty($data->displayoptions)) {
                    // phpcs:ignore moodle.PHP.ForbiddenFunctions.Found
                    $storedoptions = unserialize((string) $data->displayoptions, ['allowed_classes' => false]);
                    if (is_array($storedoptions)) {
                        $displayoptions = $storedoptions;
                    }
                }
                $data->printintro = (int) ($displayoptions['printintro'] ?? 0);
                $data->printlastmodified = (int) ($displayoptions['printlastmodified'] ?? 1);
                $data->popupwidth = (int) ($displayoptions['popupwidth'] ?? 620);
                $data->popupheight = (int) ($displayoptions['popupheight'] ?? 450);
                // The page_update_instance() function reads the content from this field.
                $data->page = ['text' => $content, 'format' => FORMAT_HTML, 'itemid' => 0];
            } else if ($modtype === 'resource') {
                // A draftitemid of 0 makes resource_set_mainfile() skip the file move, so the
                // existing content survives; the cmid is preserved and the core increments revision.
                $data->files = (int) ($module['draftitemid'] ?? 0);
                $data->display = $display;
                $data->popupwidth = 620;
                $data->popupheight = 450;
            } else if ($modtype === 'url') {
                // The url_update_instance() function reads externalurl and display; url_fix_submitted_url()
                // normalises the value, so the raw URL is safe to pass through.
                $data->externalurl = $externalurl;
                $data->display = $display;
                $data->printintro = 0;
                $data->popupwidth = 620;
                $data->popupheight = 450;
            } else if ($modtype === 'assign') {
                // The assign::update_instance() method invokes assign_grade_item_update() via
                // update_gradebook(), so no explicit grade item call is needed here.
                assign_helper::apply_module_fields($data, $module);
            }

            // Drop locale formatted gradepass fields: get_moduleinfo_data() renders them with
            // format_float(); a comma decimal separator would break the numeric column.
            content_helper::strip_localised_grade_fields($data);
            [$cm2, $moduleinfo] = update_moduleinfo($cm, $data, $course);

            // Apply visibility change only when explicitly requested (null = keep current).
            // Use the clamped $visible (0..1), not the raw payload value, so an out-of-range
            // client value can never reach set_coursemodule_visible().
            if ($visibleraw !== null && (int) $visibleraw !== (int) $cm->visible) {
                set_coursemodule_visible((int) $cm->id, (int) $visible, 1, false);
            }
        } catch (\Throwable $e) {
            debugging('MCPPopulateCourse module update failure (' . $modtype . ', cmid ' . (int) $cm->id .
                '): ' . $e->getMessage(), DEBUG_DEVELOPER);
            $warnings[] = ['warningcode' => 'populatemodupdatefailed', 'item' => $name,
                'message' => get_string('populateerror_modupdatefailed', 'local_mcp')];
            return false;
        }

        // Re-synchronise chapters for book modules after the instance update.
        if ($modtype === 'book' && isset($module['chapters']) && is_array($module['chapters'])) {
            book_helper::sync_book_chapters((int) $cm->instance, (int) $course->id, $name, (array) $module['chapters'], $warnings);
        }

        return ['action' => 'updated', 'cmid' => (int) $cm->id];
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
     * @param array $orderedcmids Final cmids in the order requested by the schema.
     */
    public static function reorder_section_modules(int $sectionid, array $orderedcmids): void {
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

        // Direct numeric-keyed write (cross-DB safe): the caller rebuilds the course cache
        // afterwards; course-format section events/sortorder are intentionally not touched here.
        $DB->set_field('course_sections', 'sequence', implode(',', $sequence), ['id' => $sectionid]);
    }
}
