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
use core_question\local\bank\question_bank_helper;
use local_mcp\content_helper;
use local_mcp\local\quiz_xml_structure;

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
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import_xml extends external_api {
    /**
     * Define the parameters accepted by the import_xml web service.
     *
     * @return external_function_parameters Function parameters definition.
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'ID of the course to import questions into'),
            'xmlcontent' => new external_value(PARAM_RAW, 'Moodle XML question content (root element <quiz>)'),
            'categoryname' => new external_value(
                PARAM_TEXT,
                'Optional category name within the course question bank; when empty the default category is used',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Define the result structure returned by the import_xml web service.
     *
     * @return external_single_structure Function result structure.
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the import completed without errors'),
            'imported' => new external_value(PARAM_INT, 'Number of questions imported'),
            'skipped' => new external_value(PARAM_INT, 'Number of duplicate questions skipped (already present by name)'),
            'categoryid' => new external_value(PARAM_INT, 'ID of the question category questions were imported into'),
            'questionids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Question id'),
                'IDs of imported (or matched) questions',
                VALUE_DEFAULT,
                [],
            ),
            'warnings' => new external_warnings(),
        ]);
    }

    /**
     * Import questions from Moodle XML content into the course question bank.
     *
     * @param int $courseid Course ID.
     * @param string $xmlcontent Raw Moodle XML content to import.
     * @param string $categoryname Optional target category name inside the bank.
     * @return array {success, imported, skipped, categoryid, questionids, warnings} questionids holds
     *         freshly imported ids plus the ids of the questions reused from the category (duplicates).
     */
    public static function execute(int $courseid, string $xmlcontent, string $categoryname = ''): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => (int) $courseid,
            'xmlcontent' => is_string($xmlcontent) ? trim((string) $xmlcontent) : '',
            'categoryname' => is_string($categoryname) ? trim((string) $categoryname) : '',
        ]);
        $courseid = (int) $params['courseid'];
        $xmlcontent = (string) $params['xmlcontent'];
        $categoryname = (string) $params['categoryname'];
        if ($xmlcontent === '') {
            return self::failure('emptyxml', 'xmlcontent', get_string('importerror_emptyxml', 'local_mcp'));
        }

        // Verify the caller's token before any XML parsing or course lookup so an invalid token
        // never learns whether a course id exists.
        self::validate_context(\context_system::instance());

        // Well-formedness check so broken XML is reported as a warning, not an exception.
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $parseok = $dom->loadXML($xmlcontent, LIBXML_NONET);
        $libxmlevents = array_map(static fn(\LIBXMLError $e): string => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$parseok) {
            return self::failure('invalidxml', 'xmlcontent', implode(' ', array_filter($libxmlevents)));
        }

        $structfail = quiz_xml_structure::validate($dom);
        if ($structfail !== null) {
            return self::failure(
                (string) $structfail['code'],
                (string) $structfail['item'],
                (string) $structfail['message']
            );
        }

        // Resolve the course with a controlled failure instead of letting a raw exception escape.
        try {
            $course = get_course($courseid);
        } catch (\dml_missing_record_exception $e) {
            // Course does not exist: report it as an invalid course, not a database error.
            debugging('MCPImport course not found: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('courseinvalid', 'course', get_string('importerror_courseinvalid', 'local_mcp'));
        } catch (\dml_exception $e) {
            debugging('MCPImport course lookup DB failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('importfailed', 'course', get_string('importerror_db', 'local_mcp'));
        } catch (\moodle_exception $e) {
            // Moodle's own exceptions carry safe, user-facing messages.
            debugging('MCPImport course resolution failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('courseinvalid', 'course', get_string('importerror_courseinvalid', 'local_mcp'));
        }

        // Authorise the caller on the course BEFORE touching the question bank helper: with
        // $create = true the helper may create a mod_qbank instance, so a user without
        // moodle/question:add must be rejected while the request still has no side effects.
        $coursecontext = \context_course::instance($course->id);
        self::validate_context($coursecontext);
        require_capability('moodle/question:add', $coursecontext);

        // Resolve the system question bank (mod_qbank) module context: questions are written
        // there, so the same capability is re-checked against the actual target context.
        try {
            $cm = question_bank_helper::get_default_open_instance_system_type($course, true);
        } catch (\dml_exception $e) {
            debugging('MCPImport bank lookup DB failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('importfailed', 'questionbank', get_string('importerror_db', 'local_mcp'));
        } catch (\moodle_exception $e) {
            debugging('MCPImport bank resolution failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('nobankfound', 'questionbank', get_string('importerror_nobankfound', 'local_mcp'));
        }
        if ($cm === null) {
            return self::failure('nobankfound', 'questionbank', get_string('importerror_nobankfound', 'local_mcp'));
        }
        $modulecontext = \context_module::instance($cm->id);
        self::validate_context($modulecontext);
        require_capability('moodle/question:add', $modulecontext);

        try {
            return self::import_questions($course, $cm, $xmlcontent, (string) $categoryname);
        } catch (\dml_exception $e) {
            // Database failures may contain SQL and data: log the details, expose only a generic message.
            debugging('MCPImport DB failure during import: ' . $e->getMessage() . "\n" . $e->getTraceAsString(), DEBUG_DEVELOPER);
            return self::failure('importfailed', 'course', get_string('importerror_db', 'local_mcp'));
        } catch (\moodle_exception $e) {
            // Log the exception for developers, but return a generic localized message so
            // raw exception text never leaks into the web service response.
            debugging('MCPImport failure: ' . get_class($e) . ': "' . $e->getMessage()
                . '" @ ' . $e->getFile() . ':' . $e->getLine(), DEBUG_DEVELOPER);
            return self::failure(
                'importfailed',
                'course',
                get_string('importerror_invalidfile', 'local_mcp')
            );
        }
    }

    /**
     * Resolve the target category and run the qformat_xml import pipeline.
     *
     * @param \stdClass $course Course record.
     * @param \cm_info $cm The already-resolved mod_qbank course module (from get_default_open_instance_system_type()).
     * @param string $xmlcontent Validated XML content.
     * @param string $categoryname Optional category name within the bank.
     * @return array Import result payload.
     */
    protected static function import_questions(\stdClass $course, \cm_info $cm, string $xmlcontent, string $categoryname): array {
        // The question bank module context was resolved and capability-checked in execute().
        $context = \context_module::instance($cm->id);

        // Default target category; it receives questions that are not preceded by a
        // <question type="category"> element in the import file.
        $category = question_get_default_category($context->id, true);
        if (!$category) {
            return self::failure('nocategory', 'categoryname', get_string('importerror_nocategory', 'local_mcp'));
        }

        $categoryname = trim($categoryname);
        $droppedcategories = 0;

        try {
            $xdom = new \DOMDocument('1.0', 'UTF-8');
            $previouserrors = libxml_use_internal_errors(true);
            if (!$xdom->loadXML($xmlcontent, LIBXML_NONET)) {
                return self::failure('invalidxml', 'xmlcontent', get_string('importerror_invalidfile', 'local_mcp'));
            }

            $root = $xdom->documentElement;
            $catnodes = self::get_category_elements($xdom);
            if ($categoryname !== '') {
                // The caller-provided name always wins: drop any category element the file carries and
                // prepend exactly one node with the requested name. create_category_path() then resolves/
                // creates it under the bank context - permissions and events included, no direct DB writes.
                foreach ($catnodes as $catnode) {
                    $catnode->parentNode->removeChild($catnode);
                    $droppedcategories++;
                }

                // All category nodes were dropped; insert exactly one node with the requested name
                // before the first remaining child (or append to an otherwise empty document).
                try {
                    $newcat = self::build_category_element($xdom, trim($categoryname));
                    $firstchild = $root->firstChild;
                    if ($firstchild !== null) {
                        $root->insertBefore($newcat, $firstchild);
                    } else {
                        // Document has no children at all: appending keeps the structure valid.
                        $root->appendChild($newcat);
                    }
                } catch (\DOMException $e) {
                    // Fallback for edge cases where DOM manipulation fails.
                    throw new \moodle_exception('domerror', 'local_mcp');
                }
            }

            $warnings = [];
            if ($droppedcategories > 0) {
                $warnings[] = [
                    'warningcode' => 'llmcategoriesignored',
                    'item' => 'xmlcontent',
                    'message' => "Removed {$droppedcategories} category element(s) from the file: "
                        . 'the requested categoryname takes precedence.',
                ];
            }

            // Make the import idempotent: drop questions whose normalised name already exists in the
            // category they would be imported into. Only existing categories are considered - a fresh
            // path cannot hold duplicates yet, and unresolvable file-defined paths skip dedup safely.
            $contextid = (int) $context->id;
            $existingnamesbycatid = [];   // Catid => [normalisedname => questionid] loaded from the DB.
            $seenbeforebycatid = [];      // Catid => [normalisedname, ...] already accepted in this file.
            $duplicateskipped = 0;
            $skippedsample = [];
            $targetresolvedids = [];
            $reuseids = [];               // Questionid => true for skipped duplicates callers can still attach.

            $nodecandidates = iterator_to_array($root->childNodes, false);
            foreach ($nodecandidates as $node) {
                if (!($node instanceof \DOMElement) || strtolower((string) $node->nodeName) !== 'question') {
                    continue; // Text nodes and anything else are irrelevant here.
                }
                if (strtolower((string) $node->getAttribute('type')) === 'category') {
                    continue;
                }

                $name = self::extract_question_name($node);
                $normalized = self::normalize_name($name);

                // The last <question type="category"> before this node defines the target path (null = default).
                $catpath = null;
                for ($prev = $node->previousSibling; $prev !== null; $prev = $prev->previousSibling) {
                    if (
                        $prev instanceof \DOMElement && strtolower((string) $prev->nodeName) === 'question'
                            && strtolower((string) $prev->getAttribute('type')) === 'category'
                    ) {
                        $catpath = self::extract_category_name($prev);
                        break; // Only the nearest preceding category element matters.
                    }
                }

                if ($normalized === '') {
                    continue; // No usable name means no reliable duplicate key either.
                }

                $catid = self::find_existing_category_id($catpath, $contextid, (int) $category->id);
                if ($catid === null) {
                    continue; // New (or unresolvable) category: nothing to dedup against yet.
                }
                $targetresolvedids[$catid] = true;
                if (!isset($existingnamesbycatid[$catid])) {
                    $existingnamesbycatid[$catid] = self::load_existing_question_names($catid);
                    $seenbeforebycatid[$catid] = [];
                }
                if (isset($existingnamesbycatid[$catid][$normalized]) || isset($seenbeforebycatid[$catid][$normalized])) {
                    // The stored question is a valid target for a quiz slot even though the file
                    // node is dropped, otherwise re-importing the same file recreates an empty quiz.
                    if (isset($existingnamesbycatid[$catid][$normalized])) {
                        $reuseids[$existingnamesbycatid[$catid][$normalized]] = true;
                    }
                    // Drop the node so qformat never sees it; duplicates inside one request count once.
                    $root->removeChild($node);
                    $duplicateskipped++;
                    if (count($skippedsample) < 10 && $name !== '') {
                        $skippedsample[] = $name;
                    }
                } else {
                    $seenbeforebycatid[$catid][$normalized] = true;
                }
            }

            if ($duplicateskipped > 0) {
                $names = $skippedsample;
                if (count($skippedsample) >= 10) {
                    $names[] = '...';
                }
                $warnings[] = [
                    'warningcode' => 'duplicatequestionsskipped',
                    'item' => 'xmlcontent',
                    'message' => get_string('import_warning_dupnames', 'local_mcp', (object) [
                        'count' => $duplicateskipped,
                        'skipped' => implode('; ', $names),
                    ]),
                ];
            }

            if (self::first_question_node($root) === null) {
                if ($duplicateskipped > 0) {
                    // Everything was a duplicate (e.g. the same file imported twice): success without writes,
                    // but the existing questions are still reported so callers can attach them to a quiz.
                    return [
                        'success' => true,
                        'imported' => 0,
                        'skipped' => $duplicateskipped,
                        'categoryid' => count($targetresolvedids) > 0
                            ? (int) array_key_first($targetresolvedids)
                            : (int) $category->id,
                        'questionids' => array_map('intval', array_keys($reuseids)),
                        'warnings' => $warnings,
                    ];
                }
                // No real question nodes at all: only category elements or an empty <quiz>.
                return self::failure('noquestions', 'xmlcontent', get_string('importerror_noquestions', 'local_mcp'));
            }

            $xmlcontent = (string) $xdom->saveXML();
        } finally {
            libxml_clear_errors();
            if (isset($previouserrors)) {
                libxml_use_internal_errors($previouserrors);
            }
        }

        // Persist the XML in a temporary request directory and let qformat_xml read it from disk.
        $tmpdir = make_request_directory();
        $tmpfile = $tmpdir . '/mcp_questions_' . uniqid() . '.xml';
        if (file_put_contents($tmpfile, $xmlcontent) === false) {
            return self::failure('cannotwritetmp', 'xmlcontent', get_string('importerror_cannotwritetmp', 'local_mcp'));
        }

        try {
            $qformat = new \qformat_xml();
            $qformat->setCourse($course);
            // SetCategory() validates that the category lives in a CONTEXT_MODULE, which is satisfied here.
            $qformat->setCategory($category);
            $qformat->setContexts([$context]);
            $qformat->setFilename($tmpfile);
            $qformat->setRealfilename('mcp_questions.xml');
            $qformat->set_display_progress(false); // No echo output in web service context.
            $qformat->setCatfromfile(true);    // Use <question type="category"> elements from the file, if any.
            $qformat->setContextfromfile(0);  // Context is fixed to the course bank.
            $qformat->setStoponerror(false);  // Import as many questions as possible, report errors as warnings.

            // The format echoes notifications on errors; keep them out of the response body
            // but capture their text for the warnings list. The whole pipeline (preprocess,
            // process, postprocess) runs inside the buffer so no stray output leaks into the
            // JSON response; try/finally always releases the buffer.
            ob_start();
            try {
                $preprocessed = $qformat->importpreprocess();
                if (!$preprocessed) {
                    $result = false;
                    $postprocessed = false;
                } else {
                    $result = $qformat->importprocess();
                    $postprocessed = ($result !== false && count($qformat->questionids) > 0)
                        ? $qformat->importpostprocess()
                        : false;
                }
            } finally {
                $output = strip_tags((string) ob_get_clean());
            }

            if (!$preprocessed) {
                return self::failure('importfailed', 'xmlcontent', get_string('importerror_invalidfile', 'local_mcp'));
            }

            if ($result === false || count($qformat->questionids) === 0) {
                return self::failure('importfailed', 'xmlcontent', trim($output));
            }

            if (!$postprocessed) {
                return self::failure('importfailed', 'xmlcontent', get_string('importerror_invalidfile', 'local_mcp'));
            }

            // Warnings collected during normalisation/dedup (variable $warnings) are kept below.
            if (!empty(trim($output))) {
                // Some questions were skipped by the format; surface its messages as warnings.
                $warnings[] = ['warningcode' => 'importmessages', 'item' => 'xmlcontent', 'message' => trim($output)];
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
                'skipped' => $duplicateskipped,
                'categoryid' => (int) $qformat->category->id,
                // Return the actual question ids so callers (e.g. create_quiz) can attach them to an
                // activity: freshly imported questions first, then the reused duplicates of this file.
                'questionids' => array_values(array_unique(array_merge(
                    array_map('intval', $qformat->questionids),
                    array_map('intval', array_keys($reuseids))
                ))),
                'warnings' => $warnings,
            ];
        } finally {
            // Best-effort cleanup; a failed unlink/rmdir is logged for debugging only and must
            // never mask the import result. The suppression operator was removed on purpose:
            // failures are handled explicitly instead of being silenced.
            if (is_file($tmpfile) && !unlink($tmpfile)) {
                debugging('Could not remove temporary import file: ' . $tmpfile, DEBUG_DEVELOPER);
            }
            // Remove the temporary directory created by make_request_directory().
            if (is_dir($tmpdir) && !rmdir($tmpdir)) {
                debugging('Could not remove temporary import directory: ' . $tmpdir, DEBUG_DEVELOPER);
            }
        }
    }

    /**
     * Collect the <question type="category"> elements of a parsed document, in file order.
     *
     * @param \DOMDocument $xdom The already-parsed quiz document (must be a full DOMDocument:
     *                           DOMXPath cannot be built from a lone element).
     * @return list<\DOMElement> Matching category question nodes (possibly empty).
     */
    protected static function get_category_elements(\DOMDocument $xdom): array {
        $xpath = new \DOMXPath($xdom);
        $matches = $xpath->query('//question[@type="category"]');
        if ($matches === false) {
            // DOMXPath::query() returns false for an invalid expression; DOMNodeList cannot be
            // instantiated directly, so an empty list is the only safe fallback here.
            return [];
        }
        return iterator_to_array($matches, false);
    }

    /**
     * Build a detached <question type="category"> element for the given path name.
     * qformat_default::split_category_path() resolves '/'-delimited segments, so nested paths work as-is.
     *
     * @param \DOMDocument $xdom Document that will own the node.
     * @param string $name Category path name (e.g. "top" or "Course1/Quizzes").
     * @return \DOMElement The created element, ready for insertion.
     */
    protected static function build_category_element(\DOMDocument $xdom, string $name): \DOMElement {
        $catquestion = $xdom->createElement('question');
        $catquestion->setAttribute('type', 'category');
        $textnode = $xdom->createElement('text');
        $textnode->appendChild($xdom->createTextNode($name));
        $categorynode = $xdom->createElement('category');
        $categorynode->appendChild($textnode);
        $catquestion->appendChild($categorynode);
        return $catquestion;
    }

    /**
     * Find the first real question node (type != category) in document order.
     *
     * @param \DOMElement $root The <quiz> root element.
     * @return ?\DOMElement Matching element or null when nothing can be imported yet.
     */
    protected static function first_question_node(\DOMElement $root): ?\DOMElement {
        foreach ($root->childNodes as $node) {
            if (
                $node instanceof \DOMElement && strtolower((string) $node->nodeName) === 'question'
                    && strtolower($node->getAttribute('type')) !== 'category'
            ) {
                return $node;
            }
        }
        return null;
    }

    /**
     * Read the stored <name> of a question element.
     *
     * @param \DOMElement $qnode A &lt;question&gt; element (not a category).
     * @return string Raw name text, empty when absent.
     */
    protected static function extract_question_name(\DOMElement $qnode): string {
        $names = $qnode->getElementsByTagName('name');
        if ($names->length === 0) {
            return '';
        }
        return trim((string) $names->item(0)->textContent);
    }

    /**
     * Read the category path name declared by a <question type="category"> element.
     *
     * @param \DOMElement $catnode A category question node.
     * @return string Path name (may contain '/' separators), empty when absent.
     */
    protected static function extract_category_name(\DOMElement $catnode): string {
        $texts = $catnode->getElementsByTagName('text');
        if ($texts->length === 0) {
            return trim((string) $catnode->textContent);
        }
        return trim((string) $texts->item(0)->textContent);
    }

    /**
     * Normalise a question name for duplicate comparison: HTML stripped, whitespace collapsed.
     * Applied to both stored and incoming names so the keys are directly comparable.
     *
     * @param string $name Raw question name from XML or the database.
     * @return string Normalised key ('' when nothing usable remains).
     */
    protected static function normalize_name(string $name): string {
        $name = strip_tags($name);
        $name = preg_replace('~\s+~u', ' ', $name);
        return trim((string) $name);
    }

    /**
     * Resolve an existing category id for a file-declared path, mirroring the read-only parts of
     * qformat_default::create_category_path() (same splitting/cleaning and 'top' handling).
     *
     * @param ?string $catpath Path as declared in XML ('/'-delimited) or null for the default category.
     * @param int $contextid Question bank module context to search within.
     * @param int $defaultcatid Id of the already-created default category, used when $catpath is null.
     * @return ?int Existing category id, or null when the path does not exist yet (no duplicates possible).
     */
    protected static function find_existing_category_id(?string $catpath, int $contextid, int $defaultcatid): ?int {
        global $DB;

        if ($catpath === null || trim($catpath) === '') {
            return $defaultcatid > 0 ? $defaultcatid : null;
        }

        // Identical preprocessing to qformat_default::split_category_path().
        $names = preg_split('~(?<!/)/(?!/)~', str_replace('//', '/', $catpath));
        $cleaned = [];
        foreach ($names as $rawname) {
            $cleaned[] = clean_param(trim($rawname), PARAM_TEXT);
        }

        // Mirrors create_category_path(): everything lives under the special 'top' category.
        if (isset($cleaned[0]) && ($cleaned[0] !== 'top' || count($cleaned) < 3)) {
            array_unshift($cleaned, 'top');
        }

        $parent = null;
        foreach ($cleaned as $catname) {
            if ($parent === null) {
                $topcategory = question_get_top_category($contextid, false);
                if (
                    !$topcategory
                        || content_helper::collation_key((string) $topcategory->name) !== content_helper::collation_key($catname)
                ) {
                    return null;
                }
                $parent = (int) $topcategory->id;
                continue;
            }
            // Collation-parity match: MySQL 8.4 (utf8mb4_unicode_ci) compares names without
            // case and treats NBSP like a space, PostgreSQL 17 does neither. Fetch candidates
            // by numeric keys, compare in PHP through the shared collation key.
            $existing = null;
            $catnamekey = content_helper::collation_key($catname);
            foreach ($DB->get_records('question_categories', ['contextid' => $contextid, 'parent' => $parent]) as $candidate) {
                if (content_helper::collation_key((string) $candidate->name) === $catnamekey) {
                    $existing = $candidate;
                    break;
                }
            }
            if (!$existing) {
                return null; // Path segment missing: the category will be created fresh at import time.
            }
            $parent = (int) $existing->id;
        }
        return $parent;
    }

    /**
     * Load every question currently stored in a category keyed by its normalised name.
     *
     * @param int $catid Category id within the bank context.
     * @return array<string, int> Normalised duplicate key => question id (newest version wins).
     */
    protected static function load_existing_question_names(int $catid): array {
        global $DB;

        $sql = 'SELECT q.id, q.name
                  FROM {question_bank_entries} be
                  JOIN {question_versions} v ON v.questionbankentryid = be.id AND v.status IN (?, ?)
                  JOIN {question} q ON q.id = v.questionid
                 WHERE be.questioncategoryid = ?
              ORDER BY q.id DESC';
        // Count ready and hidden questions alike: importing a "duplicate" name against a hidden
        // question would still collide once that question becomes visible again.
        $rows = $DB->get_records_sql($sql, [
            \core_question\local\bank\question_version_status::QUESTION_STATUS_READY,
            \core_question\local\bank\question_version_status::QUESTION_STATUS_HIDDEN,
            $catid,
        ]);

        $names = [];
        foreach ($rows as $row) {
            $normalized = self::normalize_name((string) $row->name);
            if ($normalized === '' || isset($names[$normalized])) {
                continue; // Keep the newest question id for a duplicated name.
            }
            $names[$normalized] = (int) $row->id;
        }
        return $names;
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
            'skipped' => 0,
            'categoryid' => 0,
            'questionids' => [],
            'warnings' => [['warningcode' => $code, 'item' => $item, 'message' => $message]],
        ];
    }
}
