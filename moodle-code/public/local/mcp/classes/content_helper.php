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

namespace local_mcp;

/**
 * Content extraction and cleaning helper for course materials reading (steps A/B).
 *
 * Stateless utility class shared by the get_course_structure / get_module_content web
 * services: it converts module content into clean plain text/Markdown without any
 * heavyweight dependencies. Docx parsing is done with ZipArchive + DOMDocument from
 * PHP core; PDF extraction shells out to poppler's pdftotext (guarded by a cached
 * availability probe and escapeshellarg() for safe quoting).
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class content_helper {
    /**
     * File extensions whose content can be extracted as text by this helper.
     *
     * @var list<string>
     */
    public const SUPPORTED_FILE_EXTS = ['txt', 'md', 'markdown', 'html', 'htm', 'docx', 'pdf'];

    /**
     * Maximum resource file size (15 MB) accepted for text extraction.
     * Anything larger is rejected with the 'filetoolarge' warning instead of
     * being copied into temporary storage and parsed.
     */
    public const MAX_RESOURCE_FILE_BYTES = 15 * 1024 * 1024;

    /** @var ?bool Cached pdftotext availability, resolved once per request. */
    protected static $pdftotextavailable = null;

    /**
     * Convert an HTML fragment to clean plain text.
     *
     * Strips markup that html_to_text() does not remove on its own (style blocks,
     * script bodies and comments are echoed as visible noise otherwise) plus inline
     * base64 data URIs which can be huge and meaningless in a text payload.
     *
     * @param string $html Raw HTML content.
     * @return string Cleaned plain text, trimmed; '' when nothing remains.
     */
    public static function html_to_clean_text(string $html): string {
        global $CFG;

        require_once($CFG->libdir . '/weblib.php');

        // Drop style/script bodies entirely so their CSS/JS never leaks into the text.
        $cleaned = preg_replace('~<style\b[^>]*>.*?</style>~is', '', $html);
        $cleaned = preg_replace('~<script\b[^>]*>.*?</script>~is', '', $cleaned);
        // Strip HTML comments (including the opening/closing markers).
        $cleaned = preg_replace('~<!--.*?-->~s', '', $cleaned);
        // Inline base64 payloads are opaque and can be megabytes large.
        $cleaned = preg_replace('~data:[^;\"\'\s]*;base64,[A-Za-z0-9+/=\r\n]+~i', '[data]', $cleaned);

        $text = html_to_text($cleaned, 0, false);
        return trim((string) $text);
    }

    /**
     * Convert an HTML fragment to a safe HTML fragment, keeping the markup.
     *
     * Applies the same regex cleaning as html_to_clean_text() (style blocks, script
     * bodies, HTML comments and inline base64 data URIs), and additionally strips inline
     * event handlers (onclick=..., onerror=...) and dangerous URI schemes (javascript:,
     * vbscript:) from tag attributes. It skips html_to_text(), so the returned value
     * still carries the remaining tags and attributes. Used by the raw_html read path of
     * get_module_content (issue #69).
     *
     * @param string $html Raw HTML content.
     * @return string Cleaned HTML markup, trimmed; '' when nothing remains.
     */
    public static function html_to_safe_fragment(string $html): string {
        // Drop style/script bodies entirely so their CSS/JS never leaks into the output.
        $cleaned = preg_replace('~<style\b[^>]*>.*?</style>~is', '', $html);
        $cleaned = preg_replace('~<script\b[^>]*>.*?</script>~is', '', $cleaned);
        // Strip HTML comments (including the opening/closing markers).
        $cleaned = preg_replace('~<!--.*?-->~s', '', $cleaned);
        // Inline base64 payloads are opaque and can be megabytes large.
        $cleaned = preg_replace(
            '~data:[^;\'"\s]*;base64,[A-Za-z0-9+/=\r\n]+~i',
            '[data]',
            $cleaned
        );
        // Defence in depth for raw_html reads: strip inline event handlers (onclick=...,
        // onerror=...) and dangerous URI schemes (javascript:, vbscript:) from attributes.
        // Only tag interiors are processed so visible text is preserved.
        $cleaned = preg_replace_callback(
            '~<[^>]*>~s',
            static function (array $matches): string {
                $tag = preg_replace(
                    '~\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i',
                    '',
                    $matches[0]
                );
                return (string) preg_replace('~\b(?:javascript|vbscript)\s*:~i', '', (string) $tag);
            },
            (string) $cleaned
        );

        return trim((string) $cleaned);
    }

    /**
     * Check whether a filename has an extension this helper can extract text from.
     *
     * @param string $filename Original file name including its extension.
     * @return bool True when the (case-insensitive) extension is supported.
     */
    public static function is_supported_file(string $filename): bool {
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        return in_array($ext, self::SUPPORTED_FILE_EXTS, true);
    }

    /**
     * Normalise a human readable name to the equality semantics of utf8mb4_unicode_ci.
     *
     * Single collation key shared by every name deduplication path (course categories,
     * question categories, course shortnames) so the plugin behaves identically on
     * MySQL 8.4 (case-insensitive, PAD SPACE, U+00A0 = space) and on case-sensitive
     * PostgreSQL 17. Punctuation stays significant; internal whitespace is collapsed
     * to single spaces (issue #41: " qa  wiki stage " must match "QA Wiki Stage"),
     * because MySQL PAD SPACE only ignores trailing spaces, not doubled ones.
     *
     * @param string $name Raw name to normalise.
     * @return string Comparison key matching the production collation.
     */
    public static function collation_key(string $name): string {
        $name = str_replace(["\u{00A0}", "\u{200B}", "\u{FEFF}"], ' ', $name);
        $name = preg_replace('/\s+/u', ' ', $name);
        return \core_text::strtolower(trim((string) $name));
    }

    /**
     * Normalise a stored external URL of a url module, folding the empty placeholder.
     *
     * The url module normalises an empty link to 'http://' via url_fix_submitted_url() in
     * url_add_instance()/url_update_instance(), so the raw column never holds an empty string.
     * Both the structure phase (get_course_structure) and the content phase
     * (get_module_content) must treat that placeholder as "no URL" to stay consistent, so
     * every caller goes through this single helper instead of re-implementing the check.
     *
     * @param string|null $url Raw externalurl column value (may be null for a missing row).
     * @return string Trimmed URL, or '' when the value is empty or the 'http://'/'https://' placeholder.
     */
    public static function normalize_external_url(?string $url): string {
        $url = trim((string) $url);
        if ($url === '' || in_array(\core_text::strtolower($url), ['http://', 'https://'], true)) {
            return '';
        }
        return $url;
    }

    /**
     * Drop locale formatted grade fields before update_moduleinfo().
     *
     * get_moduleinfo_data() renders grade_item.gradepass (and gradepass_<itemname>) via
     * format_float(), which is locale aware ("0,00" on a Russian site). update_moduleinfo()
     * then writes that string back into the numeric grade_items.gradepass column and
     * PostgreSQL rejects the comma with a dml_write_exception. None of our flows change
     * gradepass, so the fields are dropped before the update.
     *
     * @param object $data Module data object built for update_moduleinfo().
     * @return void
     */
    public static function strip_localised_grade_fields(object $data): void {
        foreach (array_keys(get_object_vars($data)) as $field) {
            if (preg_match('/gradepass(?:_|$)/', (string) $field)) {
                unset($data->$field);
            }
        }
    }

    /**
     * Extract paragraph text from a .docx file without any composer dependency.
     *
     * A docx is a ZIP archive; the main document body lives in word/document.xml where
     * text runs are stored as <w:t> elements inside paragraphs (<w:p>). Every non-empty
     * paragraph becomes one line and empty paragraphs separate them with blank lines.
     *
     * @param string $filepath Path to a readable .docx file on disk.
     * @return ?string Extracted plain text joined with blank lines; null when the
     *                 archive cannot be opened or parsed for any reason.
     */
    public static function extract_docx_text(string $filepath): ?string {
        try {
            $zip = new \ZipArchive();
            if ($zip->open($filepath) !== true) {
                return null;
            }

            $docxml = $zip->getFromName('word/document.xml');
            $zip->close();

            if (!is_string($docxml) || $docxml === '') {
                return null;
            }

            // The document.xml lives in the w namespace, which DOMDocument cannot handle as XML.
            // Prepend the required namespace declarations so the same file parses correctly.
            if (strpos($docxml, '<w:') !== false && strpos($docxml, 'xmlns:w=') === false) {
                $docxml = preg_replace(
                    '~<w:document\b~',
                    '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"',
                    $docxml,
                    1,
                );
            }

            $dom = new \DOMDocument();
            if (!@$dom->loadXML($docxml, LIBXML_NONET)) {
                return null;
            }

            $paragraphs = [];
            foreach ($dom->getElementsByTagName('p') as $paranode) {
                // Each <w:p> holds zero or more runs; concatenate all text nodes of the paragraph.
                $runs = [];
                foreach ($paranode->getElementsByTagName('t') as $textnode) {
                    $runs[] = (string) $textnode->textContent;
                }
                $line = trim(implode('', $runs));
                if ($line !== '') {
                    // Blank lines between paragraphs keep the visual structure readable.
                    $paragraphs[] = $line;
                }
            }

            return empty($paragraphs) ? null : implode("\n\n", $paragraphs);
        } catch (\Throwable $e) {
            // Any failure (corrupt archive, memory limit, disabled ZipArchive): report gracefully.
            debugging('MCP content_helper docx parse failure: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
    }

    /**
     * Check whether poppler's pdftotext binary is installed on this server.
     *
     * The result is cached per request because the probe spawns a subprocess and every
     * PDF resource in one batch would otherwise re-check it repeatedly.
     *
     * @return bool True when 'pdftotext' can be executed via sh -c.
     */
    public static function is_pdftotext_available(): bool {
        if (self::$pdftotextavailable === null) {
            // The exec() function may be disabled via php.ini disable_functions; in that case
            // PDF text cannot be extracted and the probe must report "unavailable" instead of failing.
            if (!function_exists('exec')) {
                self::$pdftotextavailable = false;
                return false;
            }
            $output = [];
            $exitcode = 0;
            exec('command -v pdftotext 2>/dev/null', $output, $exitcode);
            self::$pdftotextavailable = ($exitcode === 0 && trim((string) ($output[0] ?? '')) !== '');
        }
        return (bool) self::$pdftotextavailable;
    }

    /**
     * Extract plain text from a PDF file using poppler's pdftotext.
     *
     * Both paths are quoted with escapeshellarg() so user-controlled filenames can never
     * inject shell commands. The generated .txt is written into the per-request directory
     * under an unpredictable name and removed in a finally block, so no stray files remain
     * on disk; the caller still removes its own temp source copy.
     *
     * @param string $filepath Path to a readable PDF file on disk.
     * @return array {text: string, warning: ?string} Alphanumeric warning code or null
     *               when extraction succeeded; 'pdftotextfailed' otherwise.
     */
    public static function extract_pdf_text(string $filepath): array {
        // Pdftotext needs an explicit output path; write it into the per-request directory
        // under an unpredictable name so a predictable sibling of the source file is never used.
        $requestdir = make_request_directory();
        $outputpath = $requestdir . '/pdftotext-' . uniqid('', true) . '.txt';

        try {
            $inputpath = realpath($filepath);
            if ($inputpath === false) {
                return ['text' => '', 'warning' => 'pdftotextfailed'];
            }
            $cmd = 'pdftotext -enc UTF-8 ' . escapeshellarg($inputpath) . ' '
                . escapeshellarg($outputpath) . ' 2>&1';

            $stdout = [];
            $exitcode = 0;
            exec($cmd, $stdout, $exitcode);

            // Pdftotext always writes the extracted text into $outputpath; $stdout only ever
            // carries diagnostics (stderr is redirected into it), so an empty $stdout is NOT a
            // failure signal. The exit code and the existence of the output file are.
            if ($exitcode !== 0 || !is_file($outputpath)) {
                return ['text' => '', 'warning' => 'pdftotextfailed'];
            }

            // Read the generated text; the finally block below removes it in every case.
            $text = @file_get_contents($outputpath);
            if ($text === false) {
                return ['text' => '', 'warning' => 'pdftotextfailed'];
            }

            return ['text' => (string) $text, 'warning' => null];
        } finally {
            @unlink($outputpath);
            if (is_dir($requestdir)) {
                @rmdir($requestdir);
            }
        }
    }

    /**
     * Extract text content from a stored resource file.
     *
     * Dispatches on the file extension: plain formats are read as-is (HTML is cleaned),
     * docx/pdf are parsed through temporary copies. Every failure mode returns an
     * alphanumeric warning code instead of throwing, so batch reading stays resilient:
     * one unreadable resource never aborts the whole module list.
     *
     * @param \stored_file $file File record loaded from the file storage API.
     * @return array {text: string, format: string, warning: ?string} format is
     *               'markdown' for HTML content, 'text' otherwise; warning is null on
     *               success or one of: filetoolarge, docxparse, pdftotextmissing,
     *               pdftotextfailed, pdfempty, unsupportedfile.
     */
    public static function extract_resource_text(\stored_file $file): array {
        // Guard against absurd payloads before touching temporary storage at all.
        if ((int) $file->get_filesize() > self::MAX_RESOURCE_FILE_BYTES) {
            return ['text' => '', 'format' => 'text', 'warning' => 'filetoolarge'];
        }

        $extension = strtolower((string) pathinfo((string) $file->get_filename(), PATHINFO_EXTENSION));

        switch ($extension) {
            case 'txt':
            case 'md':
            case 'markdown':
                return ['text' => (string) $file->get_content(), 'format' => 'text', 'warning' => null];

            case 'html':
            case 'htm':
                return [
                    'text' => self::html_to_clean_text((string) $file->get_content()),
                    'format' => 'markdown',
                    'warning' => null,
                ];

            case 'docx':
                // Copy into temporary storage so ZipArchive can open it by real path.
                $tmppath = self::copy_to_temp_string($file);
                if ($tmppath === null) {
                    return ['text' => '', 'format' => 'text', 'warning' => 'docxparse'];
                }
                try {
                    $text = self::extract_docx_text($tmppath);
                } finally {
                    @unlink($tmppath); // Always clean up, including on unexpected failures.
                }
                if ($text === null) {
                    return ['text' => '', 'format' => 'text', 'warning' => 'docxparse'];
                }
                return ['text' => $text, 'format' => 'text', 'warning' => null];

            case 'pdf':
                if (!self::is_pdftotext_available()) {
                    return ['text' => '', 'format' => 'text', 'warning' => 'pdftotextmissing'];
                }
                $tmppath = self::copy_to_temp_string($file);
                if ($tmppath === null) {
                    // Not a binary problem, but the copy failed: report it as a generic pdf failure.
                    return ['text' => '', 'format' => 'text', 'warning' => 'pdftotextfailed'];
                }
                try {
                    $result = self::extract_pdf_text($tmppath);
                } finally {
                    // The extracted .txt is removed inside extract_pdf_text; the source copy goes here.
                    @unlink($tmppath);
                }
                if ($result['warning'] !== null) {
                    return ['text' => '', 'format' => 'text', 'warning' => $result['warning']];
                }
                // Pdftotext emits one form feed (\x0C) per page even when the page has no
                // glyphs, so control characters must be ignored when deciding "no text at all".
                if (trim(str_replace("\f", '', (string) $result['text'])) === '') {
                    // Valid PDF but no text layer: most likely a scanned document.
                    return ['text' => '', 'format' => 'text', 'warning' => 'pdfempty'];
                }
                return ['text' => (string) $result['text'], 'format' => 'text', 'warning' => null];

            default:
                // Should not happen when is_supported_file() was checked first, but keep it safe.
                return ['text' => '', 'format' => 'text', 'warning' => 'unsupportedfile'];
        }
    }

    /**
     * Copy a stored file into temporary storage and validate the result is a usable path.
     *
     * @param \stored_file $file File record to copy.
     * @return ?string Absolute temp path, or null when copying failed or returned non-string junk.
     */
    protected static function copy_to_temp_string(\stored_file $file): ?string {
        $tmppath = $file->copy_content_to_temp();
        return (is_string($tmppath) && $tmppath !== '') ? $tmppath : null;
    }
}
