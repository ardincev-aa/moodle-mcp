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

/**
 * External function to read the structure (sections and modules) of a course.
 *
 * @package    local_mcp
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\external;

use context_course;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use core_external\external_warnings;
use dml_exception;
use local_mcp\content_helper;
use moodle_exception;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/lib.php');

/**
 * External function to read the structure (sections and modules) of a course.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_course_structure extends external_api {
    /**
     * Rough number of characters assumed for one quiz question slot, used only to
     * estimate how much text reading a quiz would return. It is deliberately coarse:
     * the exact body length can only be known after loading every question.
     */
    private const QUIZ_CHARS_PER_SLOT = 200;

    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'The course id to read the structure from'),
            'include_system' => new external_value(
                PARAM_BOOL,
                'Include system modules such as qbank',
                VALUE_DEFAULT,
                false
            ),
        ]);
    }
    /**
     * Returns description of method result value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the structure was read successfully'),
            'courseid' => new external_value(PARAM_INT, 'The course id that was requested'),
            'fullname' => new external_value(PARAM_TEXT, 'The full name of the course'),
            'shortname' => new external_value(PARAM_TEXT, 'The short name of the course'),
            'idnumber' => new external_value(PARAM_TEXT, 'The id number of the course (empty string if not set)'),
            'sections' => new external_multiple_structure(
                self::section_structure(),
                'List of visible course sections in display order'
            ),
            'warnings' => new external_warnings(),
        ]);
    }

    /**
     * Field structure describing a single section.
     *
     * @return external_single_structure
     */
    protected static function section_structure(): external_single_structure {
        return new external_single_structure([
            'sectionid' => new external_value(PARAM_INT, 'The id of the course_sections record'),
            'section' => new external_value(PARAM_INT, 'The section number (0 for the general section)'),
            'name' => new external_value(PARAM_TEXT, 'The display name of the section'),
            'summary' => new external_value(PARAM_RAW, 'Cleaned plain text summary of the section'),
            'visible' => new external_value(PARAM_INT, 'Whether the section is visible on the course page (1 visible, 0 hidden)'),
            'available' => new external_value(PARAM_BOOL, 'Whether the section is available (restrictions met)'),
            'modules' => new external_multiple_structure(
                self::module_structure(),
                'List of modules in this section'
            ),
        ]);
    }

    /**
     * Field structure describing a single course module.
     *
     * @return external_single_structure
     */
    protected static function module_structure(): external_single_structure {
        return new external_single_structure([
            'cmid' => new external_value(PARAM_INT, 'The id of the course module'),
            'modname' => new external_value(PARAM_ALPHAEXT, 'The machine name of the activity module type'),
            'name' => new external_value(PARAM_TEXT, 'The display name of the module'),
            'visible' => new external_value(PARAM_INT, 'Whether the module is visible on the course page (1 visible, 0 hidden)'),
            'uservisible' => new external_value(PARAM_BOOL, 'Whether the module is available to the current user'),
            'url' => new external_value(PARAM_RAW, 'External URL for url modules (empty for other module types)'),
            'supported' => new external_value(
                PARAM_BOOL,
                'Whether the content of this module can be extracted for quiz generation'
            ),
            'char_count_estimate' => new external_value(
                PARAM_INT,
                'Approximate number of characters in the module content (0 when unknown)'
            ),
            'idnumber' => new external_value(
                PARAM_TEXT,
                'Course module idnumber (empty string if not set)'
            ),
            'is_system' => new external_value(
                PARAM_BOOL,
                'Whether the module is a system module (qbank)'
            ),
        ]);
    }
    /**
     * Read the metadata, sections and modules of a course.
     *
     * @param int $courseid The course id to read the structure from.
     * @param bool $includesystem Whether system modules such as qbank are included.
     * @return array The result structure as defined by execute_returns().
     */
    public static function execute(int $courseid, bool $includesystem = false): array {
        global $DB;

        // The WS parameter is 'include_system' (with underscore) to match the Python client;
        // the PHP variable omits the underscore per Moodle's variable naming convention.
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'include_system' => $includesystem,
        ]);
        // Verify the caller's token before the course lookup so an invalid token never learns
        // whether a course id exists.
        self::validate_context(\context_system::instance());
        try {
            $course = get_course($params['courseid']);
        } catch (moodle_exception | dml_exception $e) {
            return self::failure(
                'structureerrorcourseinvalid',
                '',
                get_string('structureerror_courseinvalid', 'local_mcp')
            );
        }

        $context = context_course::instance($course->id);
        try {
            self::validate_context($context);
        } catch (moodle_exception $e) {
            // An inaccessible context is not a database failure, so it gets its own
            // warning code instead of being masked as a DB error.
            return self::failure(
                'structureerroraccessdenied',
                '',
                get_string('structureerroraccessdenied', 'local_mcp')
            );
        }

        // Enrolled participants do not hold moodle/course:view (that capability means
        // "view courses without participation"), so enrolment must grant read access too.
        if (!is_enrolled($context) && !has_capability('moodle/course:view', $context)) {
            return self::failure(
                'structureerroraccessdenied',
                '',
                get_string('structureerroraccessdenied', 'local_mcp')
            );
        }
        try {
            $modinfo = get_fast_modinfo($course);
            // Map section numbers of this course to their module ids, as given by core modinfo.
            $sectionmodules = $modinfo->get_sections();
            // Only the sections up to and including the last used one are part of the course.
            // The legacy course.numsections column is not maintained in Moodle 5.x, so the
            // authoritative last section number is taken from the course format instead.
            $lastsectionnumber = (int) course_get_format($course)->get_last_section_number();
        } catch (\Throwable $e) {
            debugging('local_mcp_get_course_structure modinfo failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure(
                'structureerrorreadfailed',
                '',
                get_string('structureerror_readfailed', 'local_mcp')
            );
        }

        $allsectioninfos = [];
        foreach ($modinfo->get_section_info_all() as $section) {
            // The general section (0) is kept: modules are often placed there and must
            // not be lost. Only negative (invalid) and orphan sections beyond the last
            // used section number are skipped.
            if ((int) $section->section < 0 || (int) $section->section > $lastsectionnumber) {
                continue;
            }
            $allsectioninfos[(int) $section->section] = $section;
        }

        // Sort remaining sections numerically by their section number (cross-DB safe).
        ksort($allsectioninfos);

        $sections = [];
        foreach ($allsectioninfos as $sectionnumber => $sectioninfo) {
            // A section that is hidden or restricted for the current user must not leak its
            // title, description or activities: such a section is reported with an empty name
            // and summary and without any modules. section_info::uservisible already accounts
            // for moodle/course:viewhiddensections and availability restrictions, so teachers
            // and managers keep the full picture while students get nothing.
            $sectionavailabletouser = !empty($sectioninfo->uservisible);

            // Collect the visible course modules of this section, in display order.
            $modules = [];
            $cmids = $sectionavailabletouser ? ($sectionmodules[$sectionnumber] ?? []) : [];
            foreach ($cmids as $cmid) {
                $cm = $modinfo->get_cm((int) $cmid);
                if ($cm === null) {
                    continue;
                }
                // Skip modules being deleted and everything unavailable to this user.
                if (!empty($cm->deletioninprogress) || !$cm->uservisible) {
                    continue;
                }
                // System modules (qbank) are hidden from the structure by default so the
                // agent sees only the course's own learning content.
                if ($cm->modname === 'qbank' && !$includesystem) {
                    continue;
                }
                $builtmodule = self::build_module_structure($cm, $includesystem);
                if ($builtmodule !== null) {
                    $modules[] = $builtmodule;
                }
            }

            // Derive the section name and clean its summary for the text payload.
            $sectionname = trim((string) $sectioninfo->name);
            $summarytext = content_helper::html_to_clean_text((string) $sectioninfo->summary);
            if (!$sectionavailabletouser) {
                $sectionname = '';
                $summarytext = '';
            } else if ($sectionname === '') {
                // Fall back to the default display name when the section has no custom name.
                $sectionname = get_section_name($course, $sectioninfo);
            }

            $sections[] = [
                'sectionid' => (int) $sectioninfo->id,
                'section' => $sectionnumber,
                'name' => $sectionname,
                'summary' => $summarytext,
                'visible' => (int) $sectioninfo->visible,
                'available' => self::is_section_available($sectioninfo),
                'modules' => $modules,
            ];
        }

        return [
            'success' => true,
            'courseid' => (int) $course->id,
            'fullname' => format_string($course->fullname, true, ['context' => $context]),
            'shortname' => format_string($course->shortname, true, ['context' => $context]),
            'idnumber' => format_string((string) $course->idnumber, true, ['context' => $context]),
            'sections' => $sections,
            'warnings' => [],
        ];
    }
    /**
     * Build the structure entry for a single course module.
     *
     * Modules that are not usable by the current user (not visible to them, or
     * failing their own view capability) return null and are omitted from the
     * section listing entirely.
     *
     * @param cm_info $cm The module info object of a course modules record.
     * @param bool $includesystem Whether system modules (qbank) are included in the result.
     * @return array|null Structure for this module, or null when it should be skipped.
     */
    protected static function build_module_structure(\cm_info $cm, bool $includesystem = false): ?array {
        global $DB;
        if (!$cm->uservisible) {
            return null;
        }

        // Gate on the module's own view capability, but only when such a capability is
        // actually registered for the module (label and forum have no mod/X:view), because
        // get_capability_info() returns null - not false - for an unknown capability.
        // Books expose mod/book:read (CONTEXT_MODULE) instead of a non-existent mod/book:view.
        $viewcap = ($cm->modname === 'book') ? 'mod/book:read' : 'mod/' . $cm->modname . ':view';
        if (
            !empty(get_capability_info($viewcap))
                && !has_capability($viewcap, $cm->context)
        ) {
            return null;
        }
        [$supported, $estimate] = self::evaluate_module_content_support($cm);
        // Idnumber is not part of the cached cm_info payload, so read it from the
        // course_modules record (DML API, cross-DB safe).
        $idnumber = (string) $DB->get_field('course_modules', 'idnumber', ['id' => $cm->id], IGNORE_MISSING);
        // Escape for parity with the course-level idnumber (the module idnumber is raw DB text).
        $idnumber = format_string($idnumber, true, ['context' => $cm->context]);
        return [
            'cmid' => (int) $cm->id,
            'modname' => (string) $cm->modname,
            'name' => content_helper::html_to_clean_text($cm->get_formatted_name()),
            'visible' => (int) $cm->visible,
            'uservisible' => (bool) $cm->uservisible,
            'url' => self::get_module_external_url($cm),
            'supported' => $supported,
            'char_count_estimate' => $estimate,
            'idnumber' => $idnumber,
            'is_system' => $cm->modname === 'qbank' && $includesystem,
        ];
    }
    /**
     * Resolve the external URL stored by a url module.
     *
     * @param cm_info $cm The course modules record of the module.
     * @return string The external URL, or an empty string for non-url modules.
     */
    protected static function get_module_external_url(\cm_info $cm): string {
        global $DB;
        if ($cm->modname !== 'url') {
            return '';
        }
        $externalurl = $DB->get_field('url', 'externalurl', ['id' => $cm->instance], IGNORE_MISSING);
        if (!is_string($externalurl)) {
            return '';
        }
        // Fold the normalized 'http://' placeholder to '' so the structure phase agrees
        // with the content phase (get_module_content reports urlmissing for it).
        return content_helper::normalize_external_url($externalurl);
    }
    /**
     * Determine whether a module's content is extractable and estimate its length.
     *
     * Only page, book, label, resource and quiz modules count as supported here; for
     * resources the verdict depends on whether the primary file has an extension
     * this plugin can parse (see content_helper::SUPPORTED_FILE_EXTS), and for quizzes
     * it additionally requires question-bank visibility - without it
     * get_module_content() would refuse to return the body anyway.
     *
     * The estimate is heuristic and never extracts or returns content. For page, book,
     * label, assign and url the stored body is read to measure its length (only the
     * minimal columns are selected); resource binaries are counted only for plain text
     * formats in-process. Extraction - and with it the pdftotext subprocess and
     * temporary file copies - happens in get_module_content().
     *
     * @param cm_info $cm The module info object to inspect.
     * @return array{0: bool, 1: int} A pair of [supported, char_count_estimate].
     */
    protected static function evaluate_module_content_support(\cm_info $cm): array {
        global $DB;

        switch ($cm->modname) {
            case 'page':
                $page = $DB->get_record('page', ['id' => $cm->instance], 'id, content', IGNORE_MISSING);
                if (!$page) {
                    return [false, 0];
                }
                return [true, mb_strlen(strip_tags($page->content))];

            case 'book':
                $estimate = 0;
                $chapters = $DB->get_records(
                    'book_chapters',
                    ['bookid' => $cm->instance, 'hidden' => 0],
                    '',
                    'id, content'
                );
                foreach ($chapters as $chapter) {
                    $estimate += mb_strlen(strip_tags($chapter->content));
                }
                return [true, (int) $estimate];
            case 'label':
                $label = $DB->get_record('label', ['id' => $cm->instance], 'id, intro', IGNORE_MISSING);
                if (!$label) {
                    return [false, 0];
                }
                return [true, mb_strlen(strip_tags((string) $label->intro))];

            case 'url':
                // A url module has no body of its own: the only content is the external
                // link, so it counts as supported when the URL is non-empty and the
                // estimate is the URL length (issue #41 follow-up).
                $externalurl = self::get_module_external_url($cm);
                if ($externalurl === '') {
                    return [false, 0];
                }
                return [true, mb_strlen($externalurl)];

            case 'resource':
                $file = self::get_resource_file($cm);
                if ($file === null) {
                    return [false, 0];
                }
                if (!content_helper::is_supported_file($file->get_filename())) {
                    return [false, 0];
                }
                // Estimate without extracting: a large binary (PDF, DOCX) can hold very
                // little text, so its length is unknown (0) until get_module_content()
                // actually runs the extractor. Plain text is counted in-process.
                return [true, self::estimate_resource_chars($file)];

            case 'quiz':
                // Reading a quiz body requires question-bank visibility, not just mod/quiz:view
                // (which only grants attempting the quiz). Without it get_module_content() would
                // answer with an accessdenied warning, so do not advertise the module as supported.
                $coursecontext = \context_course::instance((int) $cm->course);
                $canviewquestions = has_capability('mod/quiz:viewreports', $cm->context)
                    || has_capability('moodle/question:viewall', $coursecontext)
                    || has_capability('moodle/question:useall', $coursecontext);
                if (!$canviewquestions) {
                    return [false, 0];
                }

                // Cheap DML count instead of loading the quiz structure API: the estimate is only
                // a heuristic for the batch budget, and question bodies are read by
                // get_module_content(), not here.
                try {
                    $slotcount = (int) $DB->count_records('quiz_slots', ['quizid' => (int) $cm->instance]);
                } catch (\Throwable $e) {
                    debugging('Unable to count quiz slots for course module ' . $cm->id, DEBUG_DEVELOPER);
                    return [true, 0];
                }
                return [true, $slotcount * self::QUIZ_CHARS_PER_SLOT];

            case 'assign':
                // The assignment stores its description in the intro column; the estimate is
                // the cleaned intro length, mirroring what get_module_content() returns.
                $assign = $DB->get_record('assign', ['id' => $cm->instance], 'intro', IGNORE_MISSING);
                if (!$assign) {
                    return [false, 0];
                }
                return [true, mb_strlen(content_helper::html_to_clean_text((string) $assign->intro))];

            default:
                return [false, 0];
        }
    }

    /**
     * Cheap character estimate for a resource file, without running any extractor.
     *
     * Plain text formats are read in-process (one storage read, no subprocess and no
     * temporary copy). Binary formats are reported as unknown (0), because their real
     * length is only known after extraction, and extraction is deferred to
     * get_module_content().
     *
     * @param stored_file $file Content file attached to a resource module.
     * @return int Estimated character count, or 0 when the length is unknown.
     */
    protected static function estimate_resource_chars(\stored_file $file): int {
        $extension = strtolower((string) pathinfo((string) $file->get_filename(), PATHINFO_EXTENSION));
        if (!in_array($extension, ['txt', 'md', 'markdown', 'html', 'htm'], true)) {
            return 0;
        }
        if ((int) $file->get_filesize() > content_helper::MAX_RESOURCE_FILE_BYTES) {
            // Extraction would reject such a file as 'filetoolarge', so no usable text exists.
            return 0;
        }

        $content = (string) $file->get_content();
        if ($extension === 'html' || $extension === 'htm') {
            // Same cleaning step get_module_content() applies, minus the file handling.
            $content = content_helper::html_to_clean_text($content);
        }
        return mb_strlen($content);
    }

    /**
     * Resolve the primary file attached to a resource module.
     *
     * @param cm_info $cm The course modules record of a resource activity.
     * @return stored_file|null The first content file, or null when there is none.
     */
    protected static function get_resource_file(\cm_info $cm): ?\stored_file {
        global $DB;

        try {
            // The primary resource attachment lives in the module's own files area.
            $fs = get_file_storage();
            $files = $fs->get_area_files(
                $cm->context->id,
                'mod_resource',
                'content',
                0,
                'sortorder, filepath, filename'
            );
        } catch (moodle_exception | dml_exception $e) {
            return null;
        }

        foreach ($files as $file) {
            if (!$file->is_directory()) {
                return $file;
            }
        }
        return null;
    }
    /**
     * Check whether a course section is currently available to the user.
     *
     * Mirrors core's own availability check so that restricted sections (for
     * example, condition-restricted ones) report 'available' => false rather
     * than being silently treated as visible. The 'available' flag on the
     * section_info record (computed by modinfo against the current user and
     * restriction system) is authoritative; presence of availabilityjson alone
     * does not mean the section is blocked.
     *
     * @param object $sectioninfo The course_section_info record of the section to check.
     * @return bool True when no active restriction blocks this section.
     */
    protected static function is_section_available(object $sectioninfo): bool {
        return (bool) $sectioninfo->available;
    }

    /**
     * Build a failure payload for structure read errors.
     *
     * @param string $code The warning code (alphanumeric only).
     * @param string $item The item the warning relates to (empty here).
     * @param string $message Human readable warning message.
     * @return array Failure result matching execute_returns().
     */
    protected static function failure(string $code, string $item, string $message): array {
        return [
            'success' => false,
            'courseid' => 0,
            'fullname' => '',
            'shortname' => '',
            'idnumber' => '',
            'sections' => [],
            'warnings' => [[
                'warningcode' => $code,
                'item' => $item,
                'message' => $message,
            ]],
        ];
    }
}
