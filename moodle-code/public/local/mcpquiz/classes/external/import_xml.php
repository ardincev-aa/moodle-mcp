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

namespace local_mcpquiz\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use core_external\external_warnings;
use core_question\local\bank\question_bank_helper;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/question/format.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');

/**
 * Web service function to import questions from Moodle XML content.
 *
 * The questions are imported with the built-in qformat_xml handler into the
 * system question bank (mod_qbank) of the given course, which is created on
 * demand. Direct SQL access to mdl_question* tables is avoided entirely.
 *
 * @package    local_mcpquiz
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import_xml extends external_api {

    /** @return external_function_parameters Function parameters definition. */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'ID of the course to import questions into'),
            'xmlcontent' => new external_value(PARAM_RAW, 'Moodle XML question content (root element <quiz>)'),
            'categoryname' => new external_value(PARAM_TEXT,
                'Optional category name within the course question bank; when empty the default category is used',
                VALUE_DEFAULT, ''),
        ]);
    }

    /** @return external_single_structure Function result structure. */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the import completed without errors'),
            'imported' => new external_value(PARAM_INT, 'Number of questions imported'),
            'categoryid' => new external_value(PARAM_INT, 'ID of the question category questions were imported into'),
            'warnings' => new external_warnings(),
        ]);
    }

    /**
     * Import questions from Moodle XML content into the course question bank.
     *
     * @param int $courseid Course ID.
     * @param string $xmlcontent Raw Moodle XML content to import.
     * @param string $categoryname Optional target category name inside the bank.
     * @return array {success, imported, categoryid, warnings}
     */
    public static function execute(int $courseid, string $xmlcontent, string $categoryname = ''): array {
        self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'xmlcontent' => $xmlcontent,
            'categoryname' => $categoryname,
        ]);

        // Basic content sanity: empty input is rejected before any side effects.
        $xmlcontent = trim($xmlcontent);
        if ($xmlcontent === '') {
            return self::failure('emptyxml', 'xmlcontent', get_string('importerror_emptyxml', 'local_mcpquiz'));
        }

        // Well-formedness check so broken XML is reported as a warning, not an exception.
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $parseok = $dom->loadXML($xmlcontent);
        $libxmlevents = array_map(static fn(\LIBXMLError $e): string => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$parseok) {
            return self::failure('invalidxml', 'xmlcontent', implode(' ', array_filter($libxmlevents)));
        }

        $course = get_course($courseid); // Throws a controlled moodle_exception for unknown course IDs.
        $context = \context_course::instance($course->id);
        self::validate_context($context);
        require_capability('moodle/question:add', $context);

        try {
            return self::import_questions($course, $xmlcontent, $categoryname);
        } catch (\Exception $e) {
            // Any unexpected failure (bank creation rights, DB issues) is a controlled result.
            return self::failure('importfailed', 'course', $e->getMessage());
        }
    }

    /**
     * Resolve the target category and run the qformat_xml import pipeline.
     *
     * @param \stdClass $course Course record.
     * @param string $xmlcontent Validated XML content.
     * @param string $categoryname Optional category name within the bank.
     * @return array Import result payload.
     */
    protected static function import_questions(\stdClass $course, string $xmlcontent, string $categoryname): array {
        global $DB;

        // The system question bank instance (mod_qbank) of the course is created on first use.
        $cm = question_bank_helper::get_default_open_instance_system_type($course, true);
        if ($cm === null) {
            return self::failure('nobankfound', 'questionbank', get_string('importerror_nobankfound', 'local_mcpquiz'));
        }
        $context = \context_module::instance($cm->id);

        // Resolve the target category: by name (creating it when needed) or the bank default.
        if ($categoryname !== '') {
            require_capability('moodle/question:managecategory', $context);
            // Search for a named category anywhere under this context (not just root level).
            $existing = $DB->get_record('question_categories', [
                'contextid' => $context->id,
                'name' => $categoryname,
            ], '*', IGNORE_MULTIPLE);
            if ($existing) {
                $category = $existing;
            } else {
                // Mirror the creation pattern used by qformat_default::create_category_path().
                $topcategory = question_get_top_category($context->id, true);
                $record = new \stdClass();
                $record->parent = $topcategory->id ?? 0;
                $record->sortorder = 999;
                $record->name = s($categoryname);
                $record->info = '';
                $record->contextid = $context->id;
                $record->stamp = make_unique_id_code();
                // idnumber intentionally not set to preserve NULL (unique constraint on contextid+idnumber)
                $record->id = $DB->insert_record('question_categories', $record);
                // qformat_default::setCategory() reads category->contextid, so the full
                // record (with id and contextid) must be passed through.
                $category = $record;
            }
        } else {
            $category = question_get_default_category($context->id, true);
        }
        if (!$category) {
            return self::failure('nocategory', 'categoryname', get_string('importerror_nocategory', 'local_mcpquiz'));
        }

        // Persist the XML in a temporary request directory and let qformat_xml read it from disk.
        $tmpdir = make_request_directory();
        $tmpfile = $tmpdir . '/mcpquiz_questions_' . uniqid() . '.xml';
        if (file_put_contents($tmpfile, $xmlcontent) === false) {
            return self::failure('cannotwritetmp', 'xmlcontent', get_string('importerror_cannotwritetmp', 'local_mcpquiz'));
        }

        try {
            $qformat = new \qformat_xml();
            $qformat->setCourse($course);
            // setCategory() validates that the category lives in a CONTEXT_MODULE, which is satisfied here.
            $qformat->setCategory($category);
            $qformat->setContexts([$context]);
            $qformat->setFilename($tmpfile);
            $qformat->setRealfilename('mcpquiz_questions.xml');
            $qformat->set_display_progress(false); // No echo output in web service context.
            $qformat->catfromfile = 0;     // Category comes from parameters only, never from the file.
            $qformat->contextfromfile = 0; // Context is fixed to the course bank.
            $qformat->stoponerror = false; // Import as many questions as possible, report errors as warnings.

            if (!$qformat->importpreprocess()) {
                return self::failure('importfailed', 'xmlcontent', get_string('importerror_invalidfile', 'local_mcpquiz'));
            }

            // The format echoes notifications on errors; keep them out of the response body
            // but capture their text for the warnings list.
            ob_start();
            $result = $qformat->importprocess();
            $output = strip_tags((string) ob_get_clean());

            if ($result === false || count($qformat->questionids) === 0) {
                return self::failure('importfailed', 'xmlcontent', trim($output));
            }

            if (!$qformat->importpostprocess()) {
                return self::failure('importfailed', 'xmlcontent', get_string('importerror_invalidfile', 'local_mcpquiz'));
            }

            // Log the import into this category, same as question/bank/importquestions/import.php.
            $event = \core\event\questions_imported::create([
                'contextid' => $qformat->category->contextid,
                'other' => ['format' => 'xml', 'categoryid' => $qformat->category->id],
            ]);
            $event->trigger();

            return [
                'success' => true,
                'imported' => count($qformat->questionids),
                'categoryid' => (int) $qformat->category->id,
                'warnings' => [],
            ];
        } finally {
            @unlink($tmpfile);
            // Remove the temporary directory created by make_request_directory().
            if (is_dir($tmpdir)) {
                @rmdir($tmpdir);
            }
        }
    }

    /**
     * Build a failed import result carrying a single warning.
     *
     * @param string $code Warning code, safe for client apps to match on.
     * @param string $item Name of the item the warning relates to.
     * @param string $message Untranslated english message explaining the warning.
     * @return array Import result payload with success=false.
     */
    protected static function failure(string $code, string $item, string $message): array {
        return [
            'success' => false,
            'imported' => 0,
            'categoryid' => 0,
            'warnings' => [['warningcode' => $code, 'item' => $item, 'message' => $message]],
        ];
    }
}