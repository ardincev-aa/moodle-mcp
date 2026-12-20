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
 * External function to read the cleaned content of selected course modules.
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
 * External function to read the cleaned text/Markdown content of course modules.
 *
 * This is phase B of the two-phase course reading flow: the caller first gets the
 * section/module tree from get_course_structure (with char_count_estimate per module)
 * and then requests the actual content for a batch of cmids. The batch stays resilient:
 * an unreadable or unsupported module never aborts the whole request, it is reported
 * through per-module warnings instead.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_module_content extends external_api {
    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'The course id to read module content from'),
            'cmids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Id of a course module to read the content of'),
                'IDs of course modules to read',
                VALUE_DEFAULT,
                []
            ),
            'raw_html' => new external_value(
                PARAM_BOOL,
                'Return the raw HTML markup of HTML-body modules (page, label, book chapters) instead of cleaned text/Markdown',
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
            'success' => new external_value(PARAM_BOOL, 'Whether the course could be read successfully'),
            'courseid' => new external_value(PARAM_INT, 'The course id that was requested'),
            'modules' => new external_multiple_structure(
                self::module_content_structure(),
                'List of module content results in the order they were requested'
            ),
            'warnings' => new external_warnings('Course-level warnings (e.g. an unreadable course)'),
        ]);
    }

    /**
     * Field structure describing the extracted content of a single course module.
     *
     * @return external_single_structure
     */
    protected static function module_content_structure(): external_single_structure {
        return new external_single_structure([
            'cmid' => new external_value(PARAM_INT, 'The id of the course module'),
            'modname' => new external_value(PARAM_ALPHAEXT, 'The machine name of the activity module type (empty when not found)'),
            'name' => new external_value(PARAM_TEXT, 'The display name of the module'),
            'content' => new external_value(PARAM_RAW, 'Cleaned plain text/Markdown content of the module (empty on failure)'),
            // Format values are constrained by PARAM_ALPHA; truncation itself is client-side only.
            'format' => new external_value(PARAM_ALPHA, 'Content format: one of text|markdown|html', VALUE_DEFAULT, 'text'),
            'truncated' => new external_value(PARAM_BOOL, 'Whether the content was truncated (always false on the server side)'),
            'warnings' => new external_warnings('Per-module warnings describing why no/less content could be extracted'),
        ]);
    }

    /**
     * Read the cleaned content of the requested course modules.
     *
     * @param int $courseid The course id to read module content from.
     * @param array $cmids Course module ids whose content should be returned.
     * @param bool $rawhtml Return raw HTML markup for page/label/book instead of cleaned text.
     * @return array The result structure as defined by execute_returns().
     */
    public static function execute(int $courseid, array $cmids = [], bool $rawhtml = false): array {
        global $DB;

        // The WS parameter name stays 'raw_html' (PHP variable names cannot contain underscores).
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'cmids' => $cmids,
            'raw_html' => $rawhtml,
        ]);
        $rawhtml = !empty($params['raw_html']);

        // De-duplicate requested ids while keeping their order.
        $requestedcmids = [];
        foreach ($params['cmids'] as $cmid) {
            $cmid = (int) $cmid;
            if ($cmid > 0 && !in_array($cmid, $requestedcmids, true)) {
                $requestedcmids[] = $cmid;
            }
        }

        // Verify the caller's token before the course lookup so an invalid token never learns
        // whether a course id exists.
        self::validate_context(\context_system::instance());
        try {
            $course = get_course($params['courseid']);
        } catch (moodle_exception | dml_exception $e) {
            return self::failure('contenterror_courseinvalid', '', get_string('contentwarning_coursenotfound', 'local_mcp'));
        }

        $context = context_course::instance($course->id);
        try {
            self::validate_context($context);
        } catch (moodle_exception $e) {
            return self::failure('contenterror_accessdenied', '', get_string('contentwarning_accessdenied', 'local_mcp'));
        }

        // Enrolled participants do not hold moodle/course:view (that capability means
        // "view courses without participation"), so enrolment must grant read access too.
        if (!is_enrolled($context) && !has_capability('moodle/course:view', $context)) {
            return self::failure('contenterror_accessdenied', '', get_string('contentwarning_accessdenied', 'local_mcp'));
        }

        try {
            $modinfo = get_fast_modinfo($course);
        } catch (moodle_exception | dml_exception $e) {
            debugging('local_mcp_get_module_content modinfo failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::failure('contenterror_readfailed', '', get_string('contenterror_readfailed', 'local_mcp'));
        }
        $modules = [];

        foreach ($requestedcmids as $cmid) {
            // Keep the per-module outcome self-contained: content + warnings or empty + warning.
            [$content, $format] = ['', 'text'];
            $warnings = [];

            try {
                $cm = $modinfo->get_cm($cmid);
            } catch (\Throwable $e) {
                // Some backends throw instead of returning null for an unknown module id.
                $cm = null;
            }

            if ($cm === null) {
                $warnings[] = self::warning('cmnotfound', (string) $cmid, get_string('contentwarning_cmnotfound', 'local_mcp'));
                $modules[] = self::module_result($cmid, '', '', '', 'text', $warnings);
                continue;
            }

            // Note: cm_info::uservisible does not take section visibility into account, so a
            // module placed in a hidden/restricted section would otherwise leak its content here.
            $sectioninfo = $cm->get_section_info();
            $sectionhidden = $sectioninfo !== null && empty($sectioninfo->uservisible);

            if (!empty($cm->deletioninprogress) || !$cm->uservisible || $sectionhidden) {
                // Hidden or restricted modules are reported but never read: content stays empty.
                // When the whole section is inaccessible, its title must not leak either.
                $modules[] = self::module_result(
                    (int) $cm->id,
                    (string) $cm->modname,
                    $sectionhidden ? '' : self::format_module_name($cm),
                    '',
                    'text',
                    [self::warning('cmhidden', (string) $cmid, get_string('contentwarning_cmhidden', 'local_mcp'))]
                );
                continue;
            }

            // Gate on the module's own view capability when one is registered for it.
            // Books expose mod/book:read (CONTEXT_MODULE) instead of a non-existent mod/book:view.
            $viewcap = ($cm->modname === 'book') ? 'mod/book:read' : 'mod/' . $cm->modname . ':view';
            if (!empty(get_capability_info($viewcap)) && !has_capability($viewcap, $cm->context)) {
                $warnings[] = self::warning('cmhidden', (string) $cmid, get_string('contentwarning_cmhidden', 'local_mcp'));
                $modules[] = self::module_result(
                    (int) $cm->id,
                    (string) $cm->modname,
                    self::format_module_name($cm),
                    '',
                    'text',
                    $warnings
                );
                continue;
            }

            // Dispatch content extraction by module type. Failures never throw out of this loop:
            // they surface as per-module warnings so the batch keeps working.
            switch ($cm->modname) {
                case 'page':
                    $page = $DB->get_record('page', ['id' => $cm->instance], '*', IGNORE_MISSING);
                    if ($page) {
                        if ($rawhtml) {
                            $content = content_helper::html_to_safe_fragment((string) $page->content);
                            $format = 'html';
                        } else {
                            $content = content_helper::html_to_clean_text((string) $page->content);
                            $format = 'markdown';
                        }
                    } else {
                        $warnings[] = self::warning(
                            'cmnotfound',
                            (string) $cmid,
                            get_string('contentwarning_cmnotfound', 'local_mcp')
                        );
                    }
                    break;

                case 'book':
                    [$content, $format] = self::read_book_chapters($cm, $rawhtml);
                    break;

                case 'label':
                    $label = $DB->get_record('label', ['id' => $cm->instance], '*', IGNORE_MISSING);
                    if ($label) {
                        if ($rawhtml) {
                            $content = content_helper::html_to_safe_fragment((string) $label->intro);
                            $format = 'html';
                        } else {
                            $content = content_helper::html_to_clean_text((string) $label->intro);
                            $format = 'markdown';
                        }
                    } else {
                        $warnings[] = self::warning(
                            'cmnotfound',
                            (string) $cmid,
                            get_string('contentwarning_cmnotfound', 'local_mcp')
                        );
                    }
                    break;

                case 'resource':
                    [$content, $format, $reswarning] = self::read_resource($cm);
                    if ($reswarning !== null) {
                        // Map the helper's warning onto its human-readable lang string.
                        $warnings[] = self::warning(
                            $reswarning['code'],
                            (string) $cmid,
                            get_string('contentwarning_' . $reswarning['key'], 'local_mcp')
                        );
                    }
                    break;

                case 'quiz':
                    // Note: 'mod/quiz:view' only grants attempting the quiz, not reading its
                    // questions/answers, so question-bank visibility is required as well.
                    $canviewquestions = has_capability('mod/quiz:viewreports', $cm->context)
                        || has_capability('moodle/question:viewall', $context)
                        || has_capability('moodle/question:useall', $context);
                    if (!$canviewquestions) {
                        $warnings[] = self::warning(
                            'accessdenied',
                            (string) $cmid,
                            get_string('contentwarning_accessdenied', 'local_mcp')
                        );
                        break;
                    }
                    [$content, $format] = self::read_quiz($cm);
                    break;

                case 'url':
                    // A url module has no body of its own: the only readable content is the
                    // external link itself, so it is returned verbatim (issue #42). This
                    // mirrors get_course_structure(), which already reports url modules as
                    // supported with the URL length as the character estimate.
                    $externalurl = self::read_external_url($cm);
                    if ($externalurl === '') {
                        // Missing url record or an empty externalurl: nothing to read.
                        $warnings[] = self::warning(
                            'urlmissing',
                            (string) $cmid,
                            get_string('contentwarning_urlmissing', 'local_mcp')
                        );
                    } else {
                        $content = $externalurl;
                        $format = 'text';
                    }
                    break;

                case 'assign':
                    // Assignment content is the cleaned intro plus a short metadata block
                    // (grade, due date, submission types); see read_assign().
                    [$content, $format] = self::read_assign($cm);
                    break;

                default:
                    // Forum and everything else has no single text body to read.
                    $warnings[] = self::warning(
                        'unsupportedmod',
                        (string) $cmid,
                        get_string('contentwarning_unsupportedmod', 'local_mcp')
                    );
                    break;
            }

            $modules[] = self::module_result(
                (int) $cm->id,
                (string) $cm->modname,
                self::format_module_name($cm),
                $content,
                $format,
                $warnings
            );
        }

        return [
            'success' => true, // The course itself is readable; per-module issues are warnings.
            'courseid' => (int) $course->id,
            'modules' => $modules,
            'warnings' => [],
        ];
    }

    /**
     * Extract the content of a resource module from its first file attachment.
     *
     * The primary attachment lives in the module's own 'content' area; only supported
     * text-extractable extensions are read (checked again defensively even though the
     * structure phase already filters them). All heavy lifting is delegated to
     * content_helper::extract_resource_text(), which returns its outcome as a warning
     * code instead of throwing.
     *
     * @param \core_course\cm_info $cm The course module record of a resource activity.
     * @return array{0: string, 1: string, 2: ?array} [content, format, reswarning];
     *          reswarning is null on success or ['code' => string, 'key' => string].
     */
    protected static function read_resource(\core_course\cm_info $cm): array {
        // Resolve the primary resource attachment (first non-directory file in 'content').
        try {
            $fs = get_file_storage();
            $files = $fs->get_area_files(
                $cm->context->id,
                'mod_resource',
                'content',
                0,
                'sortorder, filepath, filename'
            );
        } catch (moodle_exception | dml_exception $e) {
            // Never surface a raw exception; report it as a generic read failure.
            return ['', 'text', self::resource_warning_mapping('filemissing')];
        }

        $file = null;
        foreach ($files as $storedfile) {
            if (!$storedfile->is_directory()) {
                $file = $storedfile; // First attached file is the resource body.
                break;
            }
        }
        if ($file === null) {
            return ['', 'text', self::resource_warning_mapping('filemissing')]; // No attachment at all.
        }

        if (!content_helper::is_supported_file((string) $file->get_filename())) {
            return ['', 'text', self::resource_warning_mapping('unsupportedfile')];
        }

        // Note: the content helper returns an associative array with text, format and
        // warning keys, not a list.
        $extracted = content_helper::extract_resource_text($file);
        if (!empty($extracted['warning'])) {
            // The helper already returns alphanumeric codes; pass them through as-is.
            return ['', 'text', self::resource_warning_mapping((string) $extracted['warning'])];
        }

        return [
            (string) ($extracted['text'] ?? ''),
            (string) ($extracted['format'] ?? 'text'),
            null,
        ];
    }

    /**
     * Read the external URL of a url module from its own table record.
     *
     * The url table stores the link in the externalurl column; a missing record or an
     * empty value both mean "nothing to read" and are reported as an empty string so
     * the caller can raise a per-module warning instead of failing the whole batch.
     *
     * @param \core_course\cm_info $cm The course module record of a url activity.
     * @return string The external URL, or '' when the record is missing or the URL is empty.
     */
    protected static function read_external_url(\core_course\cm_info $cm): string {
        global $DB;

        $urlrecord = $DB->get_record('url', ['id' => $cm->instance], 'externalurl', IGNORE_MISSING);
        if ($urlrecord === false) {
            return '';
        }

        // Delegate the placeholder folding ('http://'/'https://' → '') to the shared helper
        // so the content phase stays consistent with the structure phase.
        return content_helper::normalize_external_url((string) $urlrecord->externalurl);
    }

    /**
     * Assemble the Markdown summary of an assignment from its settings and intro.
     *
     * The body is a small metadata block (maximum grade, due date, submissions start)
     * followed by the cleaned intro text; enabled submission plugins are listed when
     * present. A missing assign record yields an empty body instead of throwing.
     *
     * @param \core_course\cm_info $cm The course module record of an assign activity.
     * @return array{0: string, 1: string} [content, format]; markdown format.
     */
    protected static function read_assign(\core_course\cm_info $cm): array {
        global $DB;

        $assign = $DB->get_record('assign', ['id' => $cm->instance], '*', IGNORE_MISSING);
        if (!$assign) {
            return ['', 'markdown'];
        }

        $blocks = [];
        if ((float) $assign->grade > 0) {
            $blocks[] = get_string(
                'assigncontent_maxgrade',
                'local_mcp',
                format_float((float) $assign->grade, 2, false, true)
            );
        }
        if ((int) $assign->duedate > 0) {
            $blocks[] = get_string('assigncontent_duedate', 'local_mcp', userdate((int) $assign->duedate));
        }
        if ((int) $assign->allowsubmissionsfromdate > 0) {
            $blocks[] = get_string(
                'assigncontent_allowfrom',
                'local_mcp',
                userdate((int) $assign->allowsubmissionsfromdate)
            );
        }

        // The value column is TEXT, so compare it through sql_compare_text() to stay
        // cross-database safe (PostgreSQL vs MySQL).
        $types = $DB->get_fieldset_select(
            'assign_plugin_config',
            'plugin',
            'assignment = ? AND subtype = ? AND name = ? AND ' . $DB->sql_compare_text('value') . ' = ?',
            [(int) $cm->instance, 'assignsubmission', 'enabled', '1']
        );
        if (!empty($types)) {
            $blocks[] = get_string(
                'assigncontent_submissiontypes',
                'local_mcp',
                implode(', ', array_map('strval', $types))
            );
        }

        $intro = content_helper::html_to_clean_text((string) $assign->intro);
        if ($intro !== '') {
            $blocks[] = $intro;
        }

        return [trim(implode("\n\n", $blocks)), 'markdown'];
    }

    /**
     * Build the external warning pair for a resource read failure.
     *
     * The lang string key mirrors the code directly ('contentwarning_' . key), so codes
     * must stay alphanumeric to satisfy both PARAM_ALPHANUM and get_string().
     *
     * @param string $code Alphanumeric warning code.
     * @return array{code: string, key: string} Warning code plus lang string suffix.
     */
    protected static function resource_warning_mapping(string $code): array {
        return ['code' => $code, 'key' => $code];
    }

    /**
     * Assemble the cleaned Markdown body of a book from its chapters.
     *
     * Chapters are read in ascending pagenum order and rendered as '## Title' headings
     * (subchapters get one more '#'), each followed by its cleaned plain text content,
     * so an LLM can navigate long books the same way it reads page modules.
     *
     * @param \core_course\cm_info $cm The course module record of a book activity.
     * @param bool $rawhtml Return raw HTML markup (<h2>/<h3> + chapter HTML) instead of Markdown.
     * @return array{0: string, 1: string} [content, format]; chapters in pagenum order.
     */
    protected static function read_book_chapters(\core_course\cm_info $cm, bool $rawhtml = false): array {
        global $DB;

        // Sort explicitly by page number to stay cross-DB safe and deterministic.
        $chapters = $DB->get_records('book_chapters', ['bookid' => $cm->instance], 'pagenum ASC');
        if (empty($chapters)) {
            return ['', $rawhtml ? 'html' : 'markdown']; // Empty book: no error, just nothing to read yet.
        }

        $blocks = [];
        foreach ($chapters as $chapter) {
            // Hidden chapters are skipped so the text body matches what readers see.
            if (!empty($chapter->hidden)) {
                continue;
            }
            $title = self::clean_inline_text((string) $chapter->title);
            if ($rawhtml) {
                $tag = !empty($chapter->subchapter) ? 'h3' : 'h2';
                if ($title !== '') {
                    $blocks[] = '<' . $tag . '>' . $title . '</' . $tag . '>';
                }
                $body = content_helper::html_to_safe_fragment((string) $chapter->content);
            } else {
                $headinglevel = !empty($chapter->subchapter) ? '###' : '##';
                if ($title !== '') {
                    $blocks[] = $headinglevel . ' ' . $title;
                }
                $body = content_helper::html_to_clean_text((string) $chapter->content);
            }
            if ($body !== '') {
                $blocks[] = $body;
            }
        }

        return [trim(implode("\n\n", $blocks)), $rawhtml ? 'html' : 'markdown'];
    }

    /**
     * Assemble the cleaned Markdown body of a quiz from its question slots.
     *
     * Slots are read in quiz order through the mod_quiz structure API (no direct SQL on the
     * question tables). Random and description slots carry no static question and are
     * skipped; a question that cannot be loaded (deleted or broken bank entry) is skipped
     * too, so one bad record never aborts the whole batch.
     *
     * @param \core_course\cm_info $cm The course module record of a quiz activity.
     * @return array{0: string, 1: string} [content, format]; questions in slot order.
     */
    protected static function read_quiz(\core_course\cm_info $cm): array {
        try {
            $structure = \mod_quiz\quiz_settings::create((int) $cm->instance)->get_structure();
            $slots = $structure->get_slots();
        } catch (\Throwable $e) {
            // A quiz whose settings cannot be loaded is reported like an empty body.
            return ['', 'markdown'];
        }

        $blocks = [];
        $number = 0;
        foreach ($slots as $slot) {
            $number++;
            $questionid = (int) ($slot->questionid ?? 0);
            if ($questionid <= 0) {
                continue; // Description or random slot: no static question to read.
            }
            try {
                // Note: load_question() returns a question_definition instance whose answer
                // options are exposed via its $answers property (each entry carries
                // ->answer and ->fraction), not via an options->answers array.
                $question = \question_bank::load_question($questionid);
            } catch (\Throwable $e) {
                // Deleted/broken question: skip it instead of failing the batch.
                continue;
            }
            $blocks[] = self::format_question($question, $number, (float) ($slot->maxmark ?? 0));
        }

        return [trim(implode("\n\n", $blocks)), 'markdown'];
    }

    /**
     * Render a single quiz question as a Markdown block.
     *
     * The block starts with the slot number, question type, title and mark, then the cleaned
     * question text, then every answer option prefixed with '[✓]' when it is correct
     * (fraction > 0) so an LLM can reason about the quiz the way a teacher reads it.
     *
     * @param \question_definition|\stdClass $question The loaded question (definition instance or raw data).
     * @param int $number Position of the question inside the quiz (1-based slot number).
     * @param float $maxmark Maximum mark the question is worth in this quiz.
     * @return string Markdown block describing the question.
     */
    protected static function format_question($question, int $number, float $maxmark): string {
        $qtype = 'unknown';
        try {
            $qtype = (string) $question->qtype->name();
        } catch (\Throwable $e) {
            $qtype = 'unknown';
        }

        $title = self::clean_inline_text((string) $question->name);
        $heading = '### ' . $number . '.';
        if ($title !== '') {
            $heading .= ' ' . $title;
        }
        $heading .= ' [' . $qtype . '] (' . format_float($maxmark, 2, false, true) . ')';

        $lines = [$heading];

        $text = content_helper::html_to_clean_text((string) $question->questiontext);
        if ($text !== '') {
            $lines[] = $text;
        }

        if ($qtype === 'truefalse') {
            // Note: qtype_truefalse keeps its options outside $question->answers: the definition
            // carries trueanswerid/falseanswerid, so the two rows are read by id.
            $answers = self::truefalse_answers($question);
        } else {
            $answers = $question->options->answers ?? null;
            if (!is_array($answers)) {
                // Note: question_definition exposes loaded answers via its $answers property.
                $answers = $question->answers ?? null;
            }
        }
        if (is_array($answers) && !empty($answers)) {
            foreach ($answers as $answer) {
                $answertext = self::clean_inline_text((string) ($answer->answer ?? ''));
                if ($answertext === '') {
                    continue;
                }
                $fraction = (float) ($answer->fraction ?? 0);
                $marker = $fraction > 0 ? '[✓]' : '[ ]';
                $lines[] = '- ' . $marker . ' ' . $answertext
                    . ' (' . format_float($fraction, 2, false, true) . ')';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Load the two answer options of a truefalse question.
     *
     * qtype_truefalse stores its options in the question_truefalse table and only exposes the
     * answer ids (trueanswerid/falseanswerid) plus the rightanswer flag on the definition, so
     * the generic $question->answers branch finds nothing. The option rows are read through the
     * DML API (no raw SQL) and the fractions are derived from rightanswer, which keeps the
     * marker correct even for legacy rows whose stored fraction was never refreshed.
     *
     * @param \question_definition|\stdClass $question Loaded truefalse question definition.
     * @return array Answer rows (stdClass with answer/fraction), the true option first.
     */
    protected static function truefalse_answers($question): array {
        global $DB;

        $trueid = (int) ($question->trueanswerid ?? 0);
        $falseid = (int) ($question->falseanswerid ?? 0);
        if ($trueid <= 0 || $falseid <= 0) {
            return [];
        }

        try {
            $records = $DB->get_records_list('question_answers', 'id', [$trueid, $falseid]);
        } catch (\Throwable $e) {
            return [];
        }

        $rightanswer = !empty($question->rightanswer);
        $answers = [];
        foreach ([[$trueid, $rightanswer], [$falseid, !$rightanswer]] as [$answerid, $iscorrect]) {
            if (!isset($records[$answerid])) {
                continue;
            }
            $answer = $records[$answerid];
            $answer->fraction = $iscorrect ? 1.0 : 0.0;
            $answers[] = $answer;
        }

        return $answers;
    }

    /**
     * Flatten a snippet of inline HTML into a single line of plain text.
     *
     * strip_tags() alone glues words together when the markup itself was the word separator
     * (for example a question name saved as 'Термин<br>определение'): the tag is dropped with no
     * replacement. Here every tag becomes a space, entities are decoded and runs of whitespace
     * (including non-breaking spaces) collapse to one space, so names and answer options keep
     * their words apart while staying on a single Markdown line.
     *
     * @param string $html Text that may contain inline HTML.
     * @return string Single-line plain text without leading/trailing whitespace.
     */
    protected static function clean_inline_text(string $html): string {
        if ($html === '') {
            return '';
        }

        $text = preg_replace('~<[^>]*>~u', ' ', $html);
        $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Note: \s does not match NBSP or the zero-width space in PCRE, so they are normalised first.
        $text = str_replace(["\xC2\xA0", "\xE2\x80\x8B"], ' ', $text);
        $text = preg_replace('~\s+~u', ' ', $text);

        return trim((string) $text);
    }

    /**
     * Build one entry of the modules result list.
     *
     * @param int $cmid The course module id.
     * @param string $modname Machine name of the activity module type ('' when unknown).
     * @param string $name Display name of the module.
     * @param string $content Cleaned content (empty on failure).
     * @param string $format One of text|markdown.
     * @param array $warnings Per-module warning list.
     * @return array Result row matching module_content_structure().
     */
    protected static function module_result(
        int $cmid,
        string $modname,
        string $name,
        string $content,
        string $format,
        array $warnings
    ): array {
        return [
            'cmid' => $cmid,
            'modname' => $modname,
            'name' => $name,
            'content' => $content,
            'format' => $format,
            'truncated' => false, // Truncation happens on the MCP client side only.
            'warnings' => $warnings,
        ];
    }

    /**
     * Format a module name for the API payload in a way that never leaks raw HTML.
     *
     * @param \core_course\cm_info $cm The module info object to read the name from.
     * @return string Cleaned display name, empty when unavailable.
     */
    protected static function format_module_name(\core_course\cm_info $cm): string {
        try {
            return content_helper::html_to_clean_text($cm->get_formatted_name());
        } catch (\Throwable $e) {
            // A broken module record must not break the whole batch.
            return '';
        }
    }

    /**
     * Build a single warning entry for external_warnings().
     *
     * @param string $code Alphanumeric warning code (no underscores: PARAM_ALPHANUM).
     * @param string $item The item the warning relates to.
     * @param string $message Human readable warning message.
     * @return array Warning entry ready to be appended to a warnings list.
     */
    protected static function warning(string $code, string $item, string $message): array {
        return [
            'warningcode' => $code,
            'item' => $item,
            'message' => $message,
        ];
    }

    /**
     * Build a failure payload for course-level read errors.
     *
     * @param string $code Warning code (underscores are stripped: PARAM_ALPHANUM safe).
     * @param string $item The item the warning relates to (empty here).
     * @param string $message Human readable warning message.
     * @return array Failure result matching execute_returns().
     */
    protected static function failure(string $code, string $item, string $message): array {
        return [
            'success' => false,
            'courseid' => 0,
            'modules' => [],
            'warnings' => [[
                'warningcode' => str_replace('_', '', $code),
                'item' => $item,
                'message' => $message,
            ]],
        ];
    }
}
