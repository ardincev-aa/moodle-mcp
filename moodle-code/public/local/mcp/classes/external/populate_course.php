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
 * Supports two modes: 'replace' removes every existing module in the touched sections before
 * creating the requested ones (idempotent corporate course builds), 'append' only adds modules.
 * Section resolution is done by exact name comparison inside PHP so it behaves identically on
 * PostgreSQL and MySQL/MariaDB. Quiz creation is delegated to create_quiz::execute() instead of
 * duplicating its logic here, and per-item failures (module delete/create, unsupported mod) are
 * reported as warnings rather than aborting the whole population run.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class populate_course extends external_api {

    /**
     * Module types this web service is able to create.
     */
    protected const SUPPORTED_MODS = ['label', 'page', 'book', 'quiz'];

    /** @return external_function_parameters Function parameters definition. */
    public static function execute_parameters(): external_function_parameters {
        $modulestructure = new external_single_structure([
            'modname' => new external_value(PARAM_ALPHA, 'Activity type to create: label|page|book|quiz'),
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
        ]);
    }

    /** @return external_single_structure Function result structure. */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the run completed without fatal errors'),
            'courseid' => new external_value(PARAM_INT, 'ID of the populated course'),
            'sectionsprocessed' => new external_value(PARAM_INT, 'Number of sections processed from the request'),
            'modulescreated' => new external_value(PARAM_INT, 'Number of modules successfully created'),
            'modulesdeleted' => new external_value(PARAM_INT, 'Number of existing modules deleted (replace mode)'),
            'warnings' => new external_warnings(),
        ]);
    }

    /**
     * Populate a course with sections and activities according to the provided schema.
     *
     * @param int $courseid Course ID.
     * @param string $mode 'replace' or 'append'.
     * @param array $sections List of section definition arrays.
     * @return array {success, courseid, sectionsprocessed, modulescreated, modulesdeleted, warnings}
     */
    public static function execute(int $courseid, string $mode = 'replace', array $sections = []): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => (int) $courseid,
            'mode' => in_array($mode, ['replace', 'append'], true) ? $mode : 'replace',
            'sections' => is_array($sections) ? array_values($sections) : [],
        ]);
        // Everything below works on the validated payload so defaults are always present.
        $courseid = (int) $params['courseid'];
        $mode = (string) $params['mode'];
        $sections = (array) $params['sections'];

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
        $modulesdeleted = 0;

        foreach ((array) $sections as $index => $rawsection) {
            $name = isset($rawsection['name']) ? (string) $rawsection['name'] : '';
            $summary = isset($rawsection['summary']) ? (string) $rawsection['summary'] : '';
            $visible = isset($rawsection['visible']) ? max(0, min(1, (int) $rawsection['visible'])) : 1;
            $modules = isset($rawsection['modules']) && is_array($rawsection['modules']) ? $rawsection['modules'] : [];

            $sectionnum = (int) ($rawsection['sectionnum'] ?? -1);
            $section = self::resolve_section($sectionnum, $name, $allsections);
            if ($section === false && $sectionnum >= 0) {
                // An explicit section number that does not exist: report it instead of guessing.
                $warnings[] = ['warningcode' => 'populatesectionnotfound', 'item' => 'sections[' . $index . ']',
                    'message' => get_string('populateerror_sectionnotfound', 'local_mcp')];
                continue;
            }
            $issectionnew = false;
            if ($section === false) {
                // Unresolved section (sectionnum -1 without a name match): create a new one at the end.
                try {
                    // course_create_section() returns the new course_sections record, not just its id.
                    $newsection = course_create_section($courseid);
                } catch (\moodle_exception $e) {
                    error_log('MCPPopulateCourse section creation failure (course ' . $courseid . '): ' . $e->getMessage());
                    return self::failure('populatedb', 'sections[' . $index . ']', get_string('populateerror_db', 'local_mcp'));
                }
                if (empty($newsection->id) || empty($newsection->section)) {
                    error_log('MCPPopulateCourse section creation returned an incomplete record (course ' . $courseid . ')');
                    return self::failure('populatedb', 'sections[' . $index . ']', get_string('populateerror_db', 'local_mcp'));
                }
                $section = clone $newsection;
                $issectionnew = true;
            }

            // Write the section metadata only when it actually differs from the request.
            if ($issectionnew || ($name !== '' && trim((string) $section->name) !== $name)
                    || (int) $section->visible !== $visible) {
                $sectiondata = (object) [
                    'summaryformat' => FORMAT_HTML,
                    'visible' => $issectionnew ? 1 : $visible,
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
                    return self::failure('populatedb', 'sections[' . $index . ']', get_string('populateerror_db', 'local_mcp'));
                }
            }

            // Refresh the section list so later entries resolve the section we have just touched.
            try {
                $allsections = self::load_sections($courseid);
            } catch (\dml_exception $e) {
                error_log('MCPPopulateCourse sections reload DB failure: ' . $e->getMessage());
                return self::failure('populatedb', 'sections[' . $index . ']', get_string('populateerror_db', 'local_mcp'));
            }

            // Replace mode: wipe every module currently living in this section.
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

                foreach ((array) $sectioncminfo as $cmid) {
                    try {
                        course_delete_module((int) $cmid);
                        $modulesdeleted++;
                    } catch (\moodle_exception $e) {
                        error_log('MCPPopulateCourse module delete failure (cmid ' . $cmid . '): ' . $e->getMessage());
                        $warnings[] = ['warningcode' => 'populatemoddeletefailed', 'item' => 'cmid:' . (int) $cmid,
                            'message' => get_string('populateerror_moddeletefailed', 'local_mcp')];
                    }
                }
            }

            // Create the requested modules in schema order.
            foreach ($modules as $mindex => $module) {
                try {
                    $created = self::create_module($course, (object) $section, is_array($module) ? $module : [], $warnings);
                } catch (\Throwable $e) {
                    error_log('MCPPopulateCourse module handling failure in sections[' . $index . '][' . $mindex .
                        ']: ' . $e->getMessage());
                    return self::failure('populatedb', 'sections[' . $index . '][modules][' . $mindex . ']',
                        get_string('populateerror_db', 'local_mcp'));
                }
                if ($created) {
                    $modulescreated++;
                }
            }
        }

        // One cache rebuild for the whole run keeps the course view consistent afterwards.
        try {
            rebuild_course_cache($courseid, true);
        } catch (\Throwable $e) {
            error_log('MCPPopulateCourse course cache rebuild failure: ' . $e->getMessage());
        }

        // Report the number of sections that exist in the course after this run.
        try {
            $sectionsprocessed = count($DB->get_records('course_sections', ['course' => (int) $courseid]));
        } catch (\dml_exception $e) {
            error_log('MCPPopulateCourse sections counter DB failure: ' . $e->getMessage());
            return self::failure('populatedb', 'sections', get_string('populateerror_db', 'local_mcp'));
        }

        return ['success' => true, 'courseid' => (int) $courseid, 'sectionsprocessed' => $sectionsprocessed,
            'modulescreated' => $modulescreated, 'modulesdeleted' => $modulesdeleted, 'warnings' => $warnings];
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
     * Tries an exact section number first; falls back to matching on name within the course.
     * When neither strategy finds a usable section, the caller decides what to do: sectionnum -1
     * triggers creation of a new section via course_create_section(), any other value is reported
     * as a warning because the requested section simply does not exist.
     */
    protected static function resolve_section(int $sectionnum, string $name, array $allsections): object|false {
        // 1) Exact numeric match (most explicit).
        if ($sectionnum >= 0) {
            foreach ($allsections as $s) {
                if ((int) $s->section === $sectionnum) {
                    return clone $s;
                }
            }
        }

        // 2) Fallback: name match (case-insensitive trim). Works for append mode where the caller knows the heading.
        if ($name !== '') {
            $needle = mb_strtolower(trim($name));
            foreach ($allsections as $s) {
                if (mb_strtolower(trim((string) $s->name)) === $needle) {
                    return clone $s;
                }
            }
        }

        return false;
    }

    /**
     * Create a single module (activity/resource) inside the given section.
     *
     * Delegates quiz creation to create_quiz::execute(). Supports page, label and book modules.
     */
    protected static function create_module(object $course, object $section, array $module, array &$warnings): bool {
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

        // Per-module metadata is read from the validated payload: execute_parameters() declares
        // defaults for every optional field, so the array keys are always present here.
        $intro = (string) ($module['intro'] ?? '');
        $content = (string) ($module['content'] ?? '');
        $visible = max(0, min(1, (int) ($module['visible'] ?? 1)));

        if ($modtype === 'quiz') {
            // Quiz creation is delegated to create_quiz so the quiz logic lives in one place.
            $questionids = array_values(array_map('intval', (array) ($module['questionids'] ?? [])));
            $maxgrade = (float) ($module['maxgrade'] ?? 10.0);

            try {
                \local_mcp\external\create_quiz::execute(
                    (int) $course->id, $name, $intro, (int) $section->section, $questionids, (float) $maxgrade);
                return true;
            } catch (\Throwable $e) {
                error_log('MCPPopulateCourse quiz delegation failure: ' . $e->getMessage());
                $warnings[] = ['warningcode' => 'populatequizfailed', 'item' => $name,
                    'message' => get_string('populateerror_quizcreationfailed', 'local_mcp')];
                return false;
            }
        }

        try {
            $moduleinfo = self::build_module_info($modtype, (int) $course->id, (object) $section,
                $name, $intro, $content, $visible);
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
            self::add_book_chapters((int) $cm->instance, $name, (array) $module['chapters'], $warnings);
        }

        return true;
    }

    /**
     * Build a moduleinfo object suitable for add_moduleinfo() for the supported module types.
     *
     * Only label, page and book are handled here; quiz is delegated to create_quiz. The common
     * fields below are the ones add_moduleinfo() reads unconditionally, the per-type fields are
     * the ones the *_add_instance() callbacks of the corresponding module require.
     */
    protected static function build_module_info(string $modtype, int $courseid, object $section, string $name,
        string $intro, string $content = '', int $visible = 1): object {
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
        }

        return $moduleinfo;
    }

    /**
     * Insert chapters into a book and bump its revision number.
     */
    protected static function add_book_chapters(int $bookid, string $title, array $chapters, array &$warnings): void {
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

            // Bump the book revision so the new chapters are picked up immediately.
            if ($pagenum > 0) {
                // Same approach as core book_update_instance(): read the counter and write it back.
                $book = $DB->get_record('book', ['id' => $bookid], 'id,revision', MUST_EXIST);
                $DB->set_field('book', 'revision', (int) $book->revision + 1, ['id' => $book->id]);
            }
        } catch (\moodle_exception $e) {
            // \dml_exception extends \moodle_exception, so this also covers database failures.
            error_log('MCPPopulateCourse add_book_chapters failure (book id=' . $bookid . '): ' . $e->getMessage());
            $warnings[] = ['warningcode' => 'populatebookchaptersfailed', 'item' => $title,
                'message' => get_string('populateerror_bookchaptersfailed', 'local_mcp')];
        }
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
            'modulesdeleted' => 0,
            'warnings' => [['warningcode' => $warningcode, 'item' => $item, 'message' => $message]],
        ];
    }

}