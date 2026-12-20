<?php
// This file is part of Moodle - http://moodle.org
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

use core_external\external_api;
use core_external\tests\externallib_testcase;
use local_mcp\content_helper;
use local_mcp\external\get_course_structure;
use local_mcp\external\get_module_content;
use local_mcp\external\import_xml;

defined('MOODLE_INTERNAL') || die();

/**
 * Integration tests for local_mcp: get_module_content web service and content_helper.
 *
 * @package    local_mcp
 * @category   test
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(get_module_content::class)]
final class content_test extends externallib_testcase {
    /**
     * Sample valid Moodle XML payload with two multichoice questions.
     *
     * @return string
     */
    private function get_sample_xml(): string {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<quiz>
  <question type="multichoice">
    <name><text>PHPUnit Question 1</text></name>
    <questiontext format="html"><text><![CDATA[<p>What is 2 + 2?</p>]]></text></questiontext>
    <defaultgrade>1.0000000</defaultgrade>
    <single>true</single>
    <answer fraction="100" format="html"><text><![CDATA[<p>4</p>]]></text></answer>
    <answer fraction="0" format="html"><text><![CDATA[<p>5</p>]]></text></answer>
  </question>
  <question type="multichoice">
    <name><text>PHPUnit Question 2</text></name>
    <questiontext format="html"><text><![CDATA[<p>Capital of France?</p>]]></text></questiontext>
    <defaultgrade>2.0000000</defaultgrade>
    <single>true</single>
    <answer fraction="100" format="html"><text><![CDATA[<p>Paris</p>]]></text></answer>
    <answer fraction="0" format="html"><text><![CDATA[<p>Berlin</p>]]></text></answer>
  </question>
</quiz>
XML;
    }


    /**
     * Create a page module via the PHPUnit data generator.
     *
     * @param object $course The course record to add the page to.
     * @return object Generated page instance with cmid set by the generator.
     */
    private function create_page_module(object $course): object {
        return $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'P1',
            'content' => '<p>Page text</p>',
            'contentformat' => FORMAT_HTML,
        ]);
    }


    /**
     * Create a label module via the PHPUnit data generator.
     *
     * @param object $course The course record to add the label to.
     * @return object Generated label instance with cmid set by the generator.
     */
    private function create_label_module(object $course): object {
        return $this->getDataGenerator()->create_module('label', [
            'course' => $course->id,
            'intro' => '<p>Label text</p>',
            'introformat' => FORMAT_HTML,
        ]);
    }


    /**
     * Create a book module with one visible chapter via the PHPUnit data generator.
     *
     * @param object $course The course record to add the book to.
     * @return object Generated book instance (with cmid).
     */
    private function create_book_with_chapter(object $course): object {
        global $DB;

        $book = $this->getDataGenerator()->create_module('book', [
            'course' => $course->id,
            'name' => 'B1',
        ]);
        $DB->insert_record('book_chapters', [
            'bookid' => $book->id,
            'pagenum' => 1,
            'subchapter' => 0,
            'title' => 'Ch1',
            'content' => '<p>Body</p>',
            'contentformat' => FORMAT_HTML,
            'hidden' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        return $book;
    }


    /**
     * Create a resource module with an attached draft file via the PHPUnit data generator.
     *
     * @param object $course   The course record to add the resource to.
     * @param string $content  File body to attach as text content.
     * @param string $filename Name of the attached draft file (extension drives parsing).
     * @return object Generated resource instance with cmid set by the generator.
     */
    private function create_resource_with_file(object $course, string $content, string $filename): object {
        global $USER;

        $fs = get_file_storage();
        $itemid = file_get_unused_draft_itemid();
        $fs->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $filename,
        ], $content);

        return $this->getDataGenerator()->create_module('resource', [
            'course' => $course->id,
            'files' => $itemid,
        ]);
    }


    /**
     * Build a minimal but structurally valid PDF document with a single page.
     *
     * @param string $stream Content stream operators drawn on the page ('' = no text layer).
     * @return string Raw PDF bytes including a correct xref table.
     */
    private function build_minimal_pdf(string $stream = ''): string {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] ' .
                '/Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream",
        ];

        // Every xref entry must point at the exact byte offset of its "N 0 obj" marker.
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xrefoffset = strlen($pdf);
        $size = count($objects) + 1;
        $pdf .= "xref\n0 " . $size . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= "trailer\n<< /Size " . $size . " /Root 1 0 R >>\nstartxref\n" . $xrefoffset . "\n%%EOF\n";

        return $pdf;
    }


    /**
     * Find a module entry by cmid inside the cleaned get_course_structure result.
     *
     * @param array  $result Cleaned structure payload from execute().
     * @param int    $cmid   The course module id to look for.
     * @return array|null The matching module entry, or null when absent.
     */
    private function find_structured_module(array $result, int $cmid): ?array {
        foreach ($result['sections'] as $section) {
            foreach ($section['modules'] as $mod) {
                if ((int) $mod['cmid'] === $cmid) {
                    return $mod;
                }
            }
        }
        return null;
    }


    /**
     * Create a url module via the PHPUnit data generator.
     *
     * @param object $course The course record to add the url to.
     * @param string $externalurl The external URL to store on the module.
     * @return object Generated url instance with cmid set by the generator.
     */
    private function create_url_module(object $course, string $externalurl): object {
        return $this->getDataGenerator()->create_module('url', [
            'course' => $course->id,
            'name' => 'U1',
            'externalurl' => $externalurl,
        ]);
    }


    /**
     * Find the single module entry by cmid inside a cleaned get_module_content result.
     *
     * @param array $result Cleaned content payload from execute().
     * @param int   $cmid   The course module id to look for.
     * @return array|null The matching module result, or null when absent.
     */
    private function find_content_module(array $result, int $cmid): ?array {
        foreach ($result['modules'] as $mod) {
            if ((int) $mod['cmid'] === $cmid) {
                return $mod;
            }
        }
        return null;
    }


    /**
     * Test get_module_content reads page, book chapters and label content together.
     */
    public function test_get_module_content_page_book_label(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $page = $this->create_page_module($course);
        $book = $this->create_book_with_chapter($course);
        $label = $this->create_label_module($course);

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [$page->cmid, $book->cmid, $label->cmid])
        );

        $this->assertTrue($res['success']);

        $pagemod = $this->find_content_module($res, (int) $page->cmid);
        $this->assertNotNull($pagemod);
        $this->assertSame('markdown', $pagemod['format']);
        $this->assertStringContainsString('Page text', $pagemod['content']);

        $bookmod = $this->find_content_module($res, (int) $book->cmid);
        $this->assertNotNull($bookmod);
        $this->assertSame('markdown', $bookmod['format']);
        $this->assertStringContainsString('Ch1', $bookmod['content'], 'Book chapter title must be included.');
        $this->assertStringContainsString('Body', $bookmod['content'], 'Book chapter body must be included.');

        $labelmod = $this->find_content_module($res, (int) $label->cmid);
        $this->assertNotNull($labelmod);
        $this->assertSame('markdown', $labelmod['format']);
        $this->assertStringContainsString('Label text', $labelmod['content']);

        // Overall format contract: every extracted module reports markdown, never truncated.
        foreach ([$pagemod, $bookmod, $labelmod] as $mod) {
            $this->assertSame('markdown', $mod['format']);
            $this->assertFalse($mod['truncated'], 'Server-side truncation must be disabled.');
        }
    }


    /**
     * Test get_module_content returns a module name containing '&' unescaped
     * (W4/W6: no double format_string encoding in format_module_name()).
     */
    public function test_get_module_content_module_name_ampersand(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module(
            'page',
            [
                'course' => $course->id,
                'name' => 'A & B',
                'content' => '<p>Page text</p>',
                'contentformat' => FORMAT_HTML,
            ]
        );

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $page->cmid])
        );
        $this->assertTrue($res['success']);

        $mod = $this->find_content_module($res, (int) $page->cmid);
        $this->assertNotNull($mod, 'The page module must be listed in the content result.');
        $this->assertSame(
            'A & B',
            $mod['name'],
            'Ampersand must not be double-encoded (&amp;/&amp;amp;).'
        );
    }


    /**
     * Test get_module_content reads a .txt resource file verbatim.
     */
    public function test_get_module_content_resource_txt(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $resmod = $this->create_resource_with_file($course, 'hello world', 'notes.txt');

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $resmod->cmid])
        );
        $this->assertTrue($res['success']);

        $mod = $this->find_content_module($res, (int) $resmod->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('text', $mod['format']);
        $this->assertSame('hello world', $mod['content'], 'txt resource must return its raw content.');
    }


    /**
     * Test get_module_content extracts text from a minimal .docx resource.
     */
    public function test_get_module_content_resource_docx(): void {
        global $USER;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();

        // Build a minimal valid .docx in memory via ZipArchive.
        $tmppath = tempnam(sys_get_temp_dir(), 'mcp_docx_test_');
        $zip = new \ZipArchive();
        // ZipArchive::open() returns true on success (an int is only an error code).
        $this->assertTrue(
            $zip->open($tmppath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true,
            'Minimal docx fixture must be created successfully.'
        );
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?>' .
            '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?>' .
            '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">' .
            '<w:body><w:p><w:t>DocxText</w:t></w:p></w:body></w:document>');
        $zip->close();

        // Attach the built file through a draft item, then create the resource.
        $fs = get_file_storage();
        $itemid = file_get_unused_draft_itemid();
        $fs->create_file_from_pathname([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => 'doc.docx',
        ], $tmppath);

        $resmod = $this->getDataGenerator()->create_module('resource', [
            'course' => $course->id,
            'files' => $itemid,
        ]);
        @unlink($tmppath);

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $resmod->cmid])
        );
        $this->assertTrue($res['success']);

        $mod = $this->find_content_module($res, (int) $resmod->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('text', $mod['format']);
        $this->assertStringContainsString('DocxText', $mod['content'], 'docx body text must be extracted.');
    }


    /**
     * Test get_module_content degrades gracefully for an unreadable PDF resource.
     *
     * The stub is only a PDF header, so it is not a valid document: with poppler
     * installed the extraction fails ('pdftotextfailed') or, for a valid PDF without a
     * text layer, yields 'pdfempty'; without poppler the plugin reports
     * 'pdftotextmissing'. All three are graceful degradations, so the test only pins
     * the environment-dependent branch and checks the shared contract (empty content,
     * single alphanumeric warning, success = true).
     */
    public function test_get_module_content_resource_pdf(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        // PDF stub with only a header line: not a real document, but enough for the parser.
        $resmod = $this->create_resource_with_file($course, "%PDF-1.4\n", 'stub.pdf');

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $resmod->cmid])
        );
        $this->assertTrue($res['success'], 'A problematic PDF must surface as a warning, not an error.');

        $mod = $this->find_content_module($res, (int) $resmod->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('', $mod['content'], 'Unreadable PDF must not leak garbage into the content.');

        $codes = array_column((array) ($mod['warnings'] ?? []), 'warningcode');
        $this->assertCount(1, $codes, 'Exactly one pdf warning is expected per module.');
        if (content_helper::is_pdftotext_available()) {
            // The pdftotext tool is installed: the stub produces an extraction failure or,
            // for a valid PDF without text layer, an empty document.
            $this->assertContains(
                $codes[0],
                ['pdftotextfailed', 'pdfempty'],
                'An unreadable PDF must warn pdftotextfailed or pdfempty when pdftotext exists.'
            );
        } else {
            $this->assertSame('pdftotextmissing', $codes[0], 'Missing poppler should warn pdftotextmissing.');
        }
    }


    /**
     * Test get_module_content extracts the text layer of a valid PDF.
     *
     * Regression test for the bug where an empty pdftotext stdout (poppler writes the text
     * into the output file, not stdout) was treated as a failure, so every successful
     * extraction degraded to 'pdftotextfailed'.
     */
    public function test_get_module_content_resource_pdf_text_layer(): void {
        if (!content_helper::is_pdftotext_available()) {
            $this->markTestSkipped('poppler-utils (pdftotext) is not installed in this environment.');
        }
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $stream = "BT /F1 24 Tf 72 700 Td (Hello MCP PDF) Tj ET\n";
        $resmod = $this->create_resource_with_file($course, $this->build_minimal_pdf($stream), 'textlayer.pdf');

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $resmod->cmid])
        );
        $this->assertTrue($res['success']);

        $mod = $this->find_content_module($res, (int) $resmod->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('text', $mod['format']);
        $this->assertStringContainsString(
            'Hello MCP PDF',
            $mod['content'],
            'A PDF with a text layer must be extracted instead of reported as failed.'
        );
        $this->assertSame(
            [],
            array_column((array) ($mod['warnings'] ?? []), 'warningcode'),
            'A successful PDF extraction must not produce warnings.'
        );
    }


    /**
     * Test get_module_content reports 'pdfempty' for a valid PDF without a text layer.
     *
     * pdftotext emits one form feed (\x0C) per page even when nothing was drawn, so the
     * emptiness check has to ignore form feeds instead of returning them as content.
     */
    public function test_get_module_content_resource_pdf_without_text_layer(): void {
        if (!content_helper::is_pdftotext_available()) {
            $this->markTestSkipped('poppler-utils (pdftotext) is not installed in this environment.');
        }
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        // Valid document with an empty content stream: no glyphs on the page.
        $resmod = $this->create_resource_with_file($course, $this->build_minimal_pdf(''), 'noblanktext.pdf');

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $resmod->cmid])
        );
        $this->assertTrue($res['success']);

        $mod = $this->find_content_module($res, (int) $resmod->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('', $mod['content'], 'Page form feeds must not be returned as content.');
        $this->assertSame(['pdfempty'], array_column((array) ($mod['warnings'] ?? []), 'warningcode'));
    }


    /**
     * Test get_module_content reports an unknown cmid with a cmnotfound warning.
     */
    public function test_get_module_content_unknown_cmid(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [999999])
        );
        $this->assertTrue($res['success'], 'Unknown module ids are reported per-module, not as a hard error.');

        $mod = $this->find_content_module($res, 999999);
        $this->assertNotNull($mod);
        $codes = array_column((array) ($mod['warnings'] ?? []), 'warningcode');
        $this->assertSame(['cmnotfound'], $codes);
    }


    /**
     * Test get_module_content reads a url module: the external URL is returned
     * verbatim with no per-module warnings (issue #42).
     */
    public function test_get_module_content_url(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $urlmod = $this->create_url_module($course, 'https://docs.example.com/guide');

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $urlmod->cmid])
        );
        $this->assertTrue($res['success']);

        $mod = $this->find_content_module($res, (int) $urlmod->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('url', $mod['modname']);
        $this->assertSame('https://docs.example.com/guide', $mod['content']);
        $this->assertSame('text', $mod['format']);
        $this->assertFalse($mod['truncated']);
        $this->assertSame([], $mod['warnings'], 'A readable url module must not produce warnings.');
    }


    /**
     * Test get_module_content reports the urlmissing warning for a url module
     * whose external URL is empty.
     */
    public function test_get_module_content_url_empty_url_warns(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $urlmod = $this->create_url_module($course, '');

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $urlmod->cmid])
        );
        $this->assertTrue($res['success']);

        $mod = $this->find_content_module($res, (int) $urlmod->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('', $mod['content']);
        $codes = array_column((array) ($mod['warnings'] ?? []), 'warningcode');
        $this->assertSame(['urlmissing'], $codes);
    }


    /**
     * W1: a url module whose externalurl holds the normalized 'http://' placeholder
     * (written by url_add_instance()/url_fix_submitted_url()) must be treated as
     * "no URL" consistently by both phases: get_course_structure reports an empty url
     * with supported=false and estimate 0, and get_module_content raises urlmissing.
     */
    public function test_url_placeholder_http_folds_to_empty_in_both_phases(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $urlmod = $this->create_url_module($course, 'http://');
        // Force the exact placeholder so the test does not depend on generator normalisation.
        $DB->set_field('url', 'externalurl', 'http://', ['id' => (int) $urlmod->id]);

        $structure = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute((int) $course->id)
        );
        $module = $this->find_structured_module($structure, (int) $urlmod->cmid);
        $this->assertNotNull($module, 'The url module must be listed in the structure.');
        $this->assertSame('', $module['url'], 'The http:// placeholder must fold to an empty url in the structure.');
        $this->assertFalse((bool) $module['supported'], 'A url module with only a placeholder must not be supported.');
        $this->assertSame(0, (int) $module['char_count_estimate'], 'A placeholder url must report a zero estimate.');

        $content = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $urlmod->cmid])
        );
        $mod = $this->find_content_module($content, (int) $urlmod->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('', $mod['content']);
        $codes = array_column((array) ($mod['warnings'] ?? []), 'warningcode');
        $this->assertSame(['urlmissing'], $codes);
    }


    /**
     * Test that every warningcode returned by both web services is alphanumeric only.
     */
    public function test_new_warning_codes_alphanumeric(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        // Mix of readable modules plus unknown id and a PDF stub to force warnings.
        $page = $this->create_page_module($course);
        $resmod = $this->create_resource_with_file($course, 'body', 'file.pdf');

        $structres = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute((int) $course->id)
        );
        $contentres = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $page->cmid, (int) $resmod->cmid, 999999])
        );

        // Collect codes from both top-level warning lists and every per-module warnings list.
        $codes = [];
        foreach ([$structres['warnings'] ?? [], $contentres['warnings'] ?? []] as $list) {
            foreach ($list as $w) {
                $codes[] = (string) $w['warningcode'];
            }
        }
        foreach (($contentres['modules'] ?? []) as $mod) {
            foreach ((array) ($mod['warnings'] ?? []) as $w) {
                $codes[] = (string) $w['warningcode'];
            }
        }

        // At least the unknown cmid path should have produced a code.
        $this->assertNotEmpty($codes, 'Expected at least one warning code across both services.');
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression(
                '/^[a-zA-Z0-9]+$/',
                $code,
                "warningcode '{$code}' must contain only letters and digits (PARAM_ALPHANUM)."
            );
        }

        // A healthy course structure read should stay warning-free.
        $this->assertSame(
            [],
            array_column((array) $structres['warnings'], 'warningcode'),
            'get_course_structure on a valid course must not emit warnings.'
        );
    }


    /**
     * Test that get_module_content reads a quiz: question slots are rendered as Markdown with
     * titles, qtypes, marks and [✓]/[ ] answer markers in slot order.
     */
    public function test_get_module_content_quiz(): void {
        global $DB, $CFG;

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        // Import two questions through the plugin's own XML importer: they get stable, known
        // titles and answer texts that we can later look for in the quiz rendering.
        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $this->get_sample_xml(), 'Quiz Content Category')
        );
        $this->assertTrue($importres['success']);
        $questionids = array_map('intval', (array) $importres['questionids']);
        $this->assertCount(2, $questionids);

        // A quiz activity with two slots carrying the imported questions.
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course]);
        $quizid = (int) $quiz->id;
        foreach ($questionids as $qid) {
            $this->assertNotSame(
                false,
                quiz_add_quiz_question($qid, $quiz),
                'Each imported question must be attachable to the quiz.'
            );
        }
        $this->assertCount(2, $DB->get_records('quiz_slots', ['quizid' => $quizid]));

        $result = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute($courseid, [(int) $quiz->cmid])
        );
        $this->assertTrue($result['success']);

        $mod = $this->find_content_module($result, (int) $quiz->cmid);
        $this->assertNotNull($mod, 'The quiz module must be reported in the batch result.');
        $this->assertSame('markdown', $mod['format']);
        $this->assertFalse((bool) $mod['truncated']);
        $this->assertEmpty($mod['warnings'], 'Reading a quiz with viewreports must not warn.');

        // Both questions rendered with their known titles; the heading numbering reflects the
        // slot order, which follows the underlying question order rather than import order.
        $content = (string) $mod['content'];
        $this->assertStringContainsString('PHPUnit Question 1', $content);
        $this->assertStringContainsString('PHPUnit Question 2', $content);

        // The qtype and two-decimal mark appear in the heading of each question; slots 1..2 exist.
        $this->assertMatchesRegularExpression(
            '/###\s*1\.\s*\S[^#]*\s*\[multichoice\]\s*\(\s*[\d.]+\s*\)/',
            $content,
            'The first heading must carry the slot number, qtype and mark.'
        );
        $this->assertMatchesRegularExpression(
            '/###\s*2\.\s*\S[^#]*\s*\[multichoice\]\s*\(\s*[\d.]+\s*\)/',
            $content,
            'The second heading must carry the slot number, qtype and mark.'
        );

        // Correct answers are marked [✓], wrong ones [ ] — with their (trimmed) fractions.
        $this->assertStringContainsString('[✓]', $content);
        $this->assertStringContainsString('[ ]', $content);
        $this->assertStringContainsString('- [✓] 4 (1)', $content);
        $this->assertStringContainsString('- [ ] 5 (0)', $content);
    }


    /**
     * Test that get_module_content keeps the words of a question name apart and renders the
     * answer options of a truefalse question.
     *
     * Names may carry inline markup (legacy XML exports, third-party importers): stripping the
     * tags must not glue the words together. qtype_truefalse keeps its options outside the
     * generic answers list, so its True/False options must still be listed with exactly one [✓].
     */
    public function test_get_module_content_quiz_truefalse_and_name_spaces(): void {
        global $DB, $CFG;

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        // One imported multichoice question; its stored name is then overwritten with inline
        // markup, which is the legacy shape that used to lose the word separator.
        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $this->get_sample_xml(), 'Quiz Spaces Category')
        );
        $this->assertTrue($importres['success']);
        $questionids = array_map('intval', (array) $importres['questionids']);
        $this->assertCount(2, $questionids);

        $mcquestionid = $questionids[0];
        $DB->set_field('question', 'name', 'Мультивыбор<br>со словами', ['id' => $mcquestionid]);
        \question_bank::notify_question_edited($mcquestionid);
        // In Moodle 4.0+ the category lives on question_bank_entries, not on question.
        $entryid = $DB->get_field(
            'question_versions',
            'questionbankentryid',
            ['questionid' => $mcquestionid],
            MUST_EXIST
        );
        $category = $DB->get_field(
            'question_bank_entries',
            'questioncategoryid',
            ['id' => $entryid],
            MUST_EXIST
        );

        // A truefalse question in the same category: the generator keeps the name as given, so
        // the markup reaches the database and the rendering has to cope with it.
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $tfquestion = $generator->create_question('truefalse', 'true', [
            'name' => 'Утверждение<br>с пробелами',
            'category' => $category,
        ]);
        $tfquestionid = (int) $tfquestion->id;

        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course]);
        foreach ([$mcquestionid, $tfquestionid] as $qid) {
            $this->assertNotSame(
                false,
                quiz_add_quiz_question($qid, $quiz),
                'Both questions must be attachable to the quiz.'
            );
        }

        $result = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute($courseid, [(int) $quiz->cmid])
        );
        $mod = $this->find_content_module($result, (int) $quiz->cmid);
        $this->assertNotNull($mod, 'The quiz module must be reported in the batch result.');
        $content = (string) $mod['content'];

        // 1. Words stay apart in both names and the glued legacy variants are gone.
        $this->assertStringContainsString('Мультивыбор со словами', $content);
        $this->assertStringNotContainsString('Мультивыборсо', $content);
        $this->assertStringContainsString('Утверждение с пробелами', $content);
        $this->assertStringNotContainsString('Утверждениес', $content);

        // 2. The truefalse question is its own block with both options listed.
        $tfblock = '';
        foreach (preg_split('/^### /m', $content) as $block) {
            if (str_contains($block, '[truefalse]')) {
                $tfblock = $block;
            }
        }
        $this->assertNotSame('', $tfblock, 'The truefalse question must be rendered as its own block.');
        $this->assertSame(
            1,
            substr_count($tfblock, '[✓]'),
            'Exactly one truefalse option must be marked as correct.'
        );
        $this->assertStringContainsString(
            '- [✓] ' . get_string('true', 'qtype_truefalse') . ' (1)',
            $tfblock
        );
        $this->assertStringContainsString(
            '- [ ] ' . get_string('false', 'qtype_truefalse') . ' (0)',
            $tfblock
        );
    }


    /**
     * Test that a student without mod/quiz:viewreports or question:viewall|useall gets an
     * accessdenied warning and empty content for a quiz module.
     */
    public function test_get_module_content_quiz_accessdenied_for_student(): void {
        global $CFG;

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();

        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute((int) $course->id, $this->get_sample_xml(), 'Quiz Access Category')
        );
        $this->assertTrue($importres['success']);
        $questionids = array_map('intval', (array) $importres['questionids']);

        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course]);
        foreach ($questionids as $qid) {
            quiz_add_quiz_question($qid, $quiz);
        }
        $cmid = (int) $quiz->cmid;

        // A plain student in the course: no viewreports, no question:viewall|useall.
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, (int) $course->id, 'student');
        $this->setUser($student);

        $result = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [$cmid])
        );
        // The batch itself succeeds; the module is reported with a warning.
        $this->assertTrue($result['success']);

        $mod = $this->find_content_module($result, $cmid);
        $this->assertNotNull($mod, 'The quiz module must still be listed for a student.');
        $this->assertSame('', (string) $mod['content'], 'No quiz content may leak to a student.');

        $codes = array_column((array) $mod['warnings'], 'warningcode');
        $this->assertContains(
            'accessdenied',
            $codes,
            'A student without review rights must get an accessdenied warning.'
        );
    }

    /**
     * Test get_module_content extracts .html as cleaned markdown text and .md verbatim.
     */
    public function test_get_module_content_resource_html_and_md(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $html = $this->create_resource_with_file($course, '<p>Hello <b>World</b></p>', 'page.html');
        $md = $this->create_resource_with_file($course, "# Title

Body text", 'readme.md');

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $html->cmid, (int) $md->cmid])
        );
        $this->assertTrue($res['success']);

        $htmlmod = $this->find_content_module($res, (int) $html->cmid);
        $this->assertNotNull($htmlmod);
        $this->assertSame('markdown', $htmlmod['format']);
        $this->assertStringContainsString('Hello', (string) $htmlmod['content']);
        $this->assertStringContainsStringIgnoringCase('World', (string) $htmlmod['content']);
        $this->assertStringNotContainsString('<b>', (string) $htmlmod['content']);

        $mdmod = $this->find_content_module($res, (int) $md->cmid);
        $this->assertNotNull($mdmod);
        $this->assertSame('text', $mdmod['format']);
        $this->assertSame("# Title

Body text", (string) $mdmod['content']);
    }

    /**
     * Test get_module_content reports 'unsupportedfile' for a resource with an unknown extension.
     */
    public function test_get_module_content_resource_unsupported_file(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $resmod = $this->create_resource_with_file($course, 'binary-ish', 'archive.zip');

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $resmod->cmid])
        );
        $this->assertTrue($res['success']);

        $mod = $this->find_content_module($res, (int) $resmod->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('', (string) $mod['content']);
        $this->assertSame('unsupportedfile', $mod['warnings'][0]['warningcode']);
    }

    /**
     * Test get_module_content reports 'filetoolarge' for a resource above the 15 MB limit.
     */
    public function test_get_module_content_resource_file_too_large(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $payload = str_repeat('a', content_helper::MAX_RESOURCE_FILE_BYTES + 1);
        $resmod = $this->create_resource_with_file($course, $payload, 'huge.txt');
        unset($payload);

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $resmod->cmid])
        );
        $this->assertTrue($res['success']);

        $mod = $this->find_content_module($res, (int) $resmod->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('', (string) $mod['content']);
        $this->assertSame('filetoolarge', $mod['warnings'][0]['warningcode']);
    }

    /**
     * Test get_module_content denies access to a course the user is not enrolled in.
     */
    public function test_get_module_content_accessdenied_for_unenrolled_user(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $pagmod = $this->create_page_module($course);

        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $pagmod->cmid])
        );
        $this->assertFalse((bool) $res['success']);
        $this->assertSame('contenterroraccessdenied', $res['warnings'][0]['warningcode']);
    }

    /**
     * Test get_module_content reads an assignment intro and metadata as markdown.
     */
    public function test_get_module_content_assign(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', [
            'course' => $course->id,
            'name' => 'A1',
            'intro' => '<p>Do the assignment</p>',
            'introformat' => FORMAT_HTML,
            'grade' => 50,
            'duedate' => 1893456000,
        ]);

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $assign->cmid])
        );
        $this->assertTrue($res['success']);

        $mod = $this->find_content_module($res, (int) $assign->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('markdown', $mod['format']);
        $this->assertStringContainsString('Do the assignment', (string) $mod['content']);
        $this->assertStringContainsString('Max grade', (string) $mod['content']);
    }

    /**
     * content_helper::strip_localised_grade_fields() drops locale formatted gradepass fields.
     */
    public function test_content_helper_strips_localised_grade_fields(): void {
        $data = (object) [
            'gradepass' => '0,00',
            'gradepass_attempts' => '5,00',
            'grademax' => '10',
            'name' => 'Тест',
        ];

        content_helper::strip_localised_grade_fields($data);

        $this->assertFalse(property_exists($data, 'gradepass'));
        $this->assertFalse(property_exists($data, 'gradepass_attempts'));
        $this->assertTrue(property_exists($data, 'grademax'));
        $this->assertTrue(property_exists($data, 'name'));
    }

    /**
     * extract_pdf_text() writes its output into the request directory and removes it (audit finding #2).
     */
    public function test_extract_pdf_text_uses_request_directory_and_cleans_up(): void {
        $dir = make_request_directory();
        $stub = $dir . '/stub-not-a-real.pdf';
        file_put_contents($stub, 'this is not a pdf');

        try {
            $result = content_helper::extract_pdf_text($stub);
        } finally {
            @unlink($stub);
        }

        $this->assertSame('pdftotextfailed', $result['warning']);
        $this->assertSame([], glob($dir . '/pdftotext-*.txt'));
    }

    /**
     * Task 2 regression: get_module_content gates book modules on mod/book:read.
     */
    public function test_get_module_content_book_requires_read_capability(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $book = $this->create_book_with_chapter($course);
        $context = \context_course::instance($course->id);

        // Negative user: moodle/course:view only, no mod/book:read.
        $nobookroleid = create_role('No book read', 'nobookread', 'Can view course but not read books');
        assign_capability('moodle/course:view', CAP_ALLOW, $nobookroleid, $context->id, true);
        $nobook = $this->getDataGenerator()->create_user();
        role_assign($nobookroleid, $nobook->id, $context->id);

        // Positive user: moodle/course:view + mod/book:read.
        $readerroleid = create_role('Book reader', 'bookreader', 'Can view course and read books');
        assign_capability('moodle/course:view', CAP_ALLOW, $readerroleid, $context->id, true);
        assign_capability('mod/book:read', CAP_ALLOW, $readerroleid, $context->id, true);
        $reader = $this->getDataGenerator()->create_user();
        role_assign($readerroleid, $reader->id, $context->id);

        accesslib_clear_all_caches_for_unit_testing();

        $this->setUser($nobook);
        $denied = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $book->cmid])
        );
        $this->assertTrue($denied['success']);
        $deniedmod = $this->find_content_module($denied, (int) $book->cmid);
        $this->assertNotNull($deniedmod);
        $this->assertSame(
            ['cmhidden'],
            array_column((array) ($deniedmod['warnings'] ?? []), 'warningcode'),
            'A user without mod/book:read must get the cmhidden warning for a book.'
        );
        $this->assertSame('', $deniedmod['content']);

        $this->setUser($reader);
        $allowed = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $book->cmid])
        );
        $this->assertTrue($allowed['success']);
        $allowedmod = $this->find_content_module($allowed, (int) $book->cmid);
        $this->assertNotNull($allowedmod);
        $this->assertNotContains(
            'cmhidden',
            array_column((array) ($allowedmod['warnings'] ?? []), 'warningcode'),
            'A user with mod/book:read must not get the cmhidden warning for a book.'
        );
        $this->assertStringContainsString('Body', (string) $allowedmod['content']);
    }

    /**
     * content_helper::html_to_safe_fragment() keeps markup but strips dangerous bodies.
     */
    public function test_content_helper_html_to_safe_fragment_keeps_markup(): void {
        $html = '<p>Text <img src="@@PLUGINFILE@@/x.png" alt="X"></p>'
            . '<script>alert(1)</script>'
            . '<style>p{color:red}</style>'
            . '<!-- hidden -->'
            . '<a href="data:image/png;base64,AAAA">link</a>';

        $result = content_helper::html_to_safe_fragment($html);

        $this->assertStringContainsString('<p>Text <img src="@@PLUGINFILE@@/x.png" alt="X"></p>', $result);
        $this->assertStringNotContainsString('<script', $result);
        $this->assertStringNotContainsString('alert(1)', $result);
        $this->assertStringNotContainsString('<style', $result);
        $this->assertStringNotContainsString('color:red', $result);
        $this->assertStringNotContainsString('<!--', $result);
        $this->assertStringNotContainsString('base64', $result);
        $this->assertStringContainsString('[data]', $result);
        $this->assertStringContainsString('<a href="[data]">link</a>', $result);
    }

    /**
     * content_helper::html_to_safe_fragment() returns '' for empty input.
     */
    public function test_content_helper_html_to_safe_fragment_empty(): void {
        $this->assertSame('', content_helper::html_to_safe_fragment(''));
        $this->assertSame('', content_helper::html_to_safe_fragment('   '));
    }

    /**
     * raw_html returns the page markup with format 'html'.
     */
    public function test_get_module_content_raw_html_page(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'PHTML',
            'content' => '<div><p>Page <img src="@@PLUGINFILE@@/x.png" alt="X"></p></div>',
            'contentformat' => FORMAT_HTML,
        ]);

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $page->cmid], true)
        );
        $this->assertTrue($res['success']);
        $mod = $this->find_content_module($res, (int) $page->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('html', $mod['format']);
        $this->assertStringContainsString('<div><p>Page ', (string) $mod['content']);
        $this->assertStringContainsString('src="@@PLUGINFILE@@/x.png"', (string) $mod['content']);
    }

    /**
     * raw_html returns the label markup with format 'html'.
     */
    public function test_get_module_content_raw_html_label(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $label = $this->getDataGenerator()->create_module('label', [
            'course' => $course->id,
            'intro' => '<span class="badge">Label</span> <b>text</b>',
            'introformat' => FORMAT_HTML,
        ]);

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $label->cmid], true)
        );
        $this->assertTrue($res['success']);
        $mod = $this->find_content_module($res, (int) $label->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('html', $mod['format']);
        $this->assertStringContainsString('<span class="badge">Label</span>', (string) $mod['content']);
    }

    /**
     * raw_html renders book chapters as <h2>/<h3> headings with HTML bodies.
     */
    public function test_get_module_content_raw_html_book(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $book = $this->create_book_with_chapter($course);

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $book->cmid], true)
        );
        $this->assertTrue($res['success']);
        $mod = $this->find_content_module($res, (int) $book->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('html', $mod['format']);
        $this->assertStringContainsString('<h2>Ch1</h2>', (string) $mod['content']);
        $this->assertStringContainsString('<p>Body</p>', (string) $mod['content']);
    }

    /**
     * raw_html strips script/style bodies and keeps inline markup.
     */
    public function test_get_module_content_raw_html_strips_script_and_style(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'PSCRIPT',
            'content' => '<p>Safe</p><script>alert(1)</script><style>p{color:red}</style>',
            'contentformat' => FORMAT_HTML,
        ]);

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $page->cmid], true)
        );
        $mod = $this->find_content_module($res, (int) $page->cmid);
        $this->assertNotNull($mod);
        $this->assertStringContainsString('<p>Safe</p>', (string) $mod['content']);
        $this->assertStringNotContainsString('alert(1)', (string) $mod['content']);
        $this->assertStringNotContainsString('color:red', (string) $mod['content']);
    }

    /**
     * raw_html strips inline event handlers and dangerous URI schemes from attributes.
     */
    public function test_get_module_content_raw_html_strips_event_handlers_and_javascript_urls(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'PONERROR',
            'content' => '<p>Safe</p>'
                . '<img src="x.png" onerror="alert(1)" alt="i">'
                . '<a href="javascript:alert(2)">js</a>'
                . '<a href="vbscript:msgbox(1)">vb</a>',
            'contentformat' => FORMAT_HTML,
        ]);

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $page->cmid], true)
        );
        $mod = $this->find_content_module($res, (int) $page->cmid);
        $this->assertNotNull($mod);
        $this->assertSame('html', $mod['format']);
        $content = (string) $mod['content'];
        $this->assertStringContainsString('<p>Safe</p>', $content);
        $this->assertStringNotContainsString('onerror', $content);
        $this->assertStringNotContainsString('javascript:', $content);
        $this->assertStringNotContainsString('vbscript:', $content);
    }

    /**
     * Default call (raw_html=false) keeps the Markdown/text output unchanged.
     */
    public function test_get_module_content_default_format_unchanged(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $page = $this->create_page_module($course);
        $book = $this->create_book_with_chapter($course);

        $res = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $page->cmid, (int) $book->cmid])
        );
        $this->assertTrue($res['success']);
        $pagemod = $this->find_content_module($res, (int) $page->cmid);
        $bookmod = $this->find_content_module($res, (int) $book->cmid);
        $this->assertNotNull($pagemod);
        $this->assertNotNull($bookmod);
        $this->assertSame('markdown', $pagemod['format']);
        $this->assertStringContainsString('Page text', (string) $pagemod['content']);
        $this->assertStringNotContainsString('<p>', (string) $pagemod['content']);
        $this->assertSame('markdown', $bookmod['format']);
        $this->assertStringContainsString('## Ch1', (string) $bookmod['content']);
    }
}
