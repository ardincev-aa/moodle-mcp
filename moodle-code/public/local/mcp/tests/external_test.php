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
use local_mcp\external\create_quiz;
use local_mcp\external\delete_empty_sections;
use local_mcp\external\ensure_course;
use local_mcp\external\find_courses;
use local_mcp\external\find_or_create_category;
use local_mcp\external\get_course_structure;
use local_mcp\external\get_module_content;
use local_mcp\external\import_xml;
use local_mcp\external\populate_course;
use local_mcp\external\upload_draft_file;

defined('MOODLE_INTERNAL') || die();

/**
 * Integration tests for local_mcp external web services.
 *
 * @package    local_mcp
 * @category   test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(import_xml::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(create_quiz::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(get_course_structure::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(get_module_content::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(find_or_create_category::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(ensure_course::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(populate_course::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(delete_empty_sections::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(find_courses::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(upload_draft_file::class)]
final class external_test extends externallib_testcase {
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
     * Test importing valid XML, deduplicating identical questions, and creating a quiz from them.
     */
    public function test_import_and_create_quiz_end_to_end(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $xml = $this->get_sample_xml();

        // 1. Initial import into a custom category.
        $importres = import_xml::execute((int) $course->id, $xml, 'Lecture 1');
        $importres = external_api::clean_returnvalue(import_xml::execute_returns(), $importres);

        $this->assertTrue($importres['success']);
        $this->assertSame(2, $importres['imported']);
        $this->assertCount(2, $importres['questionids']);

        // 2. Duplicate import must skip already existing questions in the same category.
        $dupres = import_xml::execute((int) $course->id, $xml, 'Lecture 1');
        $dupres = external_api::clean_returnvalue(import_xml::execute_returns(), $dupres);

        $this->assertTrue($dupres['success']);
        $this->assertSame(0, $dupres['imported']);
        $this->assertSame(2, $dupres['skipped']);
        // Issue #12: skipped duplicates must still be reported so a recreated quiz keeps its questions.
        $firstids = array_map('intval', (array) $importres['questionids']);
        $dupids = array_map('intval', (array) $dupres['questionids']);
        sort($firstids);
        sort($dupids);
        $this->assertSame(
            $firstids,
            $dupids,
            'A fully duplicated import must return the ids of the already stored questions.'
        );

        // 3. Create a quiz activity and attach the imported questions.
        $quizres = create_quiz::execute(
            (int) $course->id,
            'Automated PHPUnit Quiz',
            '<p>Generated by test</p>',
            1,
            $importres['questionids'],
            10.0
        );
        $quizres = external_api::clean_returnvalue(create_quiz::execute_returns(), $quizres);

        $this->assertTrue($quizres['success']);
        $this->assertSame(2, $quizres['addedcount']);
        $this->assertGreaterThan(0, $quizres['quizid']);
        $this->assertGreaterThan(0, $quizres['cmid']);
        $this->assertStringContainsString('/mod/quiz/view.php?id=' . $quizres['cmid'], $quizres['url']);

        // Verify database records for quiz slots and recomputed sumgrades (1.0 + 2.0 = 3.0).
        $quizrecord = $DB->get_record('quiz', ['id' => $quizres['quizid']], '*', MUST_EXIST);
        $this->assertEqualsWithDelta(3.0, (float) $quizrecord->sumgrades, 0.001);
        $this->assertEqualsWithDelta(10.0, (float) $quizrecord->grade, 0.001);
        $this->assertSame(2, $DB->count_records('quiz_slots', ['quizid' => $quizres['quizid']]));
    }

    /**
     * Test import_xml error handling on invalid XML and nonexistent course.
     */
    public function test_import_xml_failures(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();

        $badxml = import_xml::execute((int) $course->id, '<quiz><broken>', '');
        $badxml = external_api::clean_returnvalue(import_xml::execute_returns(), $badxml);
        $this->assertFalse($badxml['success']);
        $this->assertSame(0, $badxml['imported']);

        $badcourse = import_xml::execute(999999, $this->get_sample_xml(), '');
        $badcourse = external_api::clean_returnvalue(import_xml::execute_returns(), $badcourse);
        $this->assertFalse($badcourse['success']);
    }

    /**
     * Test create_quiz handles nonexistent course and missing capabilities properly.
     */
    public function test_create_quiz_permissions_and_errors(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $badcourse = create_quiz::execute(999999, 'Invalid Course Quiz', '', 1, [], 10.0);
        $badcourse = external_api::clean_returnvalue(create_quiz::execute_returns(), $badcourse);
        $this->assertFalse($badcourse['success']);

        // Student user without manageactivities / addinstance capabilities must be rejected.
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        create_quiz::execute((int) $course->id, 'Unauthorized Quiz', '', 1, [], 10.0);
    }

    /**
     * Test import_xml rejects users without question:add capability.
     *
     * The capability is checked on the course context before the question bank helper
     * is called, so an unauthorised request must not create a mod_qbank instance.
     */
    public function test_import_xml_permissions(): void {
        global $DB;
        $this->resetAfterTest(true);

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $banksbefore = $DB->count_records('qbank');

        try {
            import_xml::execute((int) $course->id, $this->get_sample_xml(), '');
            $this->fail('A student without moodle/question:add must be rejected.');
        } catch (\required_capability_exception $e) {
            // Expected: the course-level capability check fails before any side effect.
            $this->assertSame('nopermissions', $e->errorcode);
        }

        $this->assertSame(
            $banksbefore,
            $DB->count_records('qbank'),
            'A rejected import must not create a question bank instance as a side effect.'
        );
    }

    /**
     * Test create_quiz rejects an empty quiz name with a structured warning.
     */
    public function test_create_quiz_rejects_empty_name(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();

        $res = create_quiz::execute((int) $course->id, '   ', '', 1, [], 10.0);
        $res = external_api::clean_returnvalue(create_quiz::execute_returns(), $res);

        $this->assertFalse($res['success']);
        $this->assertSame('createquizfailed', $res['warnings'][0]['warningcode']);
        $this->assertSame('name', $res['warnings'][0]['item']);
    }

    /**
     * Test create_quiz rejects attaching a question the user is not allowed to use
     * (from another course's question bank), reporting it as a warning.
     */
    public function test_create_quiz_rejects_foreign_question(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $coursea = $this->getDataGenerator()->create_course();
        $courseb = $this->getDataGenerator()->create_course();

        // Import a question into course B's bank as admin.
        $importres = import_xml::execute((int) $courseb->id, $this->get_sample_xml(), 'Foreign');
        $importres = external_api::clean_returnvalue(import_xml::execute_returns(), $importres);
        $this->assertTrue($importres['success']);
        $this->assertNotEmpty($importres['questionids']);
        $foreignqid = $importres['questionids'][0];

        // A teacher enrolled only in course A must not be able to use course B's question.
        $teacher = $this->getDataGenerator()->create_and_enrol($coursea, 'editingteacher');
        $this->setUser($teacher);

        $res = create_quiz::execute((int) $coursea->id, 'Quiz with foreign question', '', 1, [$foreignqid], 10.0);
        $res = external_api::clean_returnvalue(create_quiz::execute_returns(), $res);

        $this->assertTrue($res['success']);
        $this->assertSame(0, $res['addedcount']);
        $this->assertNotEmpty($res['warnings']);
        $this->assertSame('createquizerrorquestionadd', $res['warnings'][0]['warningcode']);
    }

    /**
     * Test that every returned warningcode is alphanumeric only (PARAM_ALPHANUM),
     * including the renamed category-drop warning code.
     */
    public function test_import_warning_codes_have_no_underscore(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();

        // A file with a <question type="category"> node plus a requested categoryname
        // triggers the "categories ignored" warning (llmcategoriesignored).
        $xml = str_replace(
            '<quiz>',
            '<quiz><question type="category"><category><text>Ignored/Path</text></category></question>',
            $this->get_sample_xml()
        );

        $res = import_xml::execute((int) $course->id, $xml, 'Target Category');
        $res = external_api::clean_returnvalue(import_xml::execute_returns(), $res);

        $this->assertTrue($res['success']);
        $codes = array_column($res['warnings'], 'warningcode');
        $this->assertContains('llmcategoriesignored', $codes);
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression(
                '/^[a-zA-Z0-9]+$/',
                $code,
                "warningcode '{$code}' must contain only letters and digits"
            );
        }
    }

    // ---------------------------------------------------------------------
    // Module creation helpers (PHPUnit data generator only, per TASKS.md).
    // ---------------------------------------------------------------------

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

    // ---------------------------------------------------------------------
    // Step 6: integration tests for get_course_structure / get_module_content.
    // ---------------------------------------------------------------------

    /**
     * Test get_course_structure returns course metadata, non-empty sections and
     * a supported page module with a positive char count estimate.
     */
    public function test_get_course_structure_basic(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course([
            'fullname' => 'Structure Test Course',
            'idnumber' => 'CS <b>101</b> & "X"',
        ]);
        $page = $this->create_page_module($course);

        $res = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute((int) $course->id)
        );

        $this->assertTrue($res['success']);
        $this->assertSame('Structure Test Course', $res['fullname']);
        // Idnumber must be passed through format_string (HTML entities escaped).
        $this->assertStringNotContainsString('<b>', $res['idnumber']);
        $this->assertStringContainsString('&amp;', $res['idnumber']);
        $this->assertNotEmpty($res['sections'], 'Course should report at least one section.');

        // The page module must appear with supported=true and a positive estimate.
        $found = $this->find_structured_module($res, (int) $page->cmid);
        $this->assertNotNull($found, 'Created page module must be listed in the structure.');
        $this->assertSame('page', $found['modname']);
        $this->assertTrue($found['supported']);
        $this->assertGreaterThan(
            0,
            (int) $found['char_count_estimate'],
            'Page with content should report a positive char count estimate.'
        );

        // A second module type proves the tree is not page-specific.
        $label = $this->create_label_module($course);
        $res2 = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute((int) $course->id)
        );
        $foundlabel = $this->find_structured_module($res2, (int) $label->cmid);
        $this->assertNotNull($foundlabel, 'Created label module must be listed in the structure.');
    }

    /**
     * Test get_course_structure hides system qbank modules by default and exposes
     * them with is_system=true when include_system is requested.
     */
    public function test_get_course_structure_hides_qbank_by_default(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        // Create the system module explicitly: PHPUnit courses have newsitems=0, so
        // section 0 has no auto-created modules.
        $qbankcm = $this->getDataGenerator()->create_module(
            'qbank',
            ['course' => $courseid, 'section' => 0, 'idnumber' => 'QBANK-1']
        );
        $qbankcmid = (int) $qbankcm->cmid;

        // Default call: the qbank module must be filtered out of the structure.
        $res = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute($courseid)
        );
        $this->assertTrue($res['success']);
        $this->assertNull(
            $this->find_structured_module($res, $qbankcmid),
            'The qbank module must be hidden from the structure by default.'
        );

        // Explicit include_system: the module appears with is_system=true and its idnumber.
        $res2 = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute($courseid, true)
        );
        $this->assertTrue($res2['success']);
        $found = $this->find_structured_module($res2, $qbankcmid);
        $this->assertNotNull($found, 'The qbank module must appear when include_system is set.');
        $this->assertSame('qbank', $found['modname']);
        $this->assertTrue($found['is_system']);
        $this->assertSame('QBANK-1', $found['idnumber']);

        // A regular module reports is_system=false and its own idnumber.
        $page = $this->create_page_module($course);
        $res3 = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute($courseid, true)
        );
        $foundpage = $this->find_structured_module($res3, (int) $page->cmid);
        $this->assertNotNull($foundpage, 'The page module must appear in the structure.');
        $this->assertFalse($foundpage['is_system']);
    }

    /**
     * Test get_course_structure hides modules that are not uservisible for a student.
     */
    public function test_get_course_structure_hides_unavailable(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        // Hidden module: should be invisible to the student.
        $hiddenpage = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'Hidden Page',
            'visible' => 0,
            'contentformat' => FORMAT_HTML,
        ]);
        // Visible module: should be reported to the student.
        $visiblepage = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'Visible Page',
            'visible' => 1,
            'contentformat' => FORMAT_HTML,
        ]);

        $this->setUser($student);
        $res = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute((int) $course->id)
        );
        $this->assertTrue($res['success']);

        $hiddenfound = $this->find_structured_module($res, (int) $hiddenpage->cmid);
        $this->assertNull($hiddenfound, 'Hidden module must not be listed for a student.');

        $visiblefound = $this->find_structured_module($res, (int) $visiblepage->cmid);
        $this->assertNotNull($visiblefound, 'Visible module must be listed for a student.');
    }

    /**
     * Test get_course_structure does not leak names/summaries of hidden sections.
     */
    public function test_get_course_structure_hides_hidden_section_details(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        // Create section 2, then hide it and give it a recognisable name and summary.
        $section = $this->getDataGenerator()->create_course_section([
            'course' => $course->id,
            'section' => 2,
        ]);
        $DB->update_record('course_sections', (object) [
            'id' => (int) $section->id,
            'name' => 'Secret Topic',
            'summary' => '<p>Secret summary text</p>',
            'summaryformat' => FORMAT_HTML,
            'visible' => 0,
        ]);
        rebuild_course_cache($course->id, true);

        // A visible activity inside the hidden section must stay hidden from students too.
        $hiddenpage = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'Hidden Page In Hidden Section',
            'content' => '<p>Secret body</p>',
            'contentformat' => FORMAT_HTML,
        ], ['section' => 2]);

        $this->setUser($student);
        $res = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute((int) $course->id)
        );
        $this->assertTrue($res['success']);

        $hiddensection = null;
        foreach ($res['sections'] as $sectionentry) {
            if ((int) $sectionentry['section'] === 2) {
                $hiddensection = $sectionentry;
            }
        }
        $this->assertNotNull($hiddensection, 'The hidden section itself must still be reported.');
        $this->assertSame('', $hiddensection['name'], 'A hidden section name must not leak to students.');
        $this->assertSame('', $hiddensection['summary'], 'A hidden section summary must not leak to students.');
        $this->assertSame(0, $hiddensection['visible']);
        $this->assertNull(
            $this->find_structured_module($res, (int) $hiddenpage->cmid),
            'Modules of a hidden section must not be listed for a student.'
        );

        // The same activity must not become readable by asking for its cmid directly:
        // cm_info::uservisible ignores section visibility, so access must be re-checked.
        $contentres = external_api::clean_returnvalue(
            get_module_content::execute_returns(),
            get_module_content::execute((int) $course->id, [(int) $hiddenpage->cmid])
        );
        $this->assertTrue($contentres['success']);
        $contentmod = $this->find_content_module($contentres, (int) $hiddenpage->cmid);
        $this->assertNotNull($contentmod);
        $this->assertSame(
            '',
            $contentmod['content'],
            'Content of an activity inside a hidden section must not be readable by a student.'
        );
        $this->assertSame(
            '',
            $contentmod['name'],
            'The name of an activity inside a hidden section must not leak to a student.'
        );
        $this->assertSame(['cmhidden'], array_column((array) ($contentmod['warnings'] ?? []), 'warningcode'));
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
            // pdftotext is installed: the stub produces either an extraction failure or,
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
     * Test find_or_create_category is idempotent: creating the same named category twice
     * returns the identical categoryid with created=true only on the first call, and no
     * duplicate rows are stored in the database.
     */
    public function test_find_or_create_category_idempotent(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // First call creates the category (created=true).
        $first = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Integration Category')
        );
        $this->assertTrue($first['success']);
        $this->assertTrue((bool) $first['created'], 'First call must create the category.');
        $categoryid = (int) $first['categoryid'];

        // Second call with identical name + empty parent must find, not duplicate.
        $second = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Integration Category')
        );
        $this->assertTrue($second['success']);
        $this->assertFalse((bool) $second['created'], 'Second call must not recreate the category.');
        $this->assertSame($categoryid, (int) $second['categoryid']);

        // Exactly one top-level row with this name exists in the DB.
        $rows = $DB->get_records_select('course_categories', 'name = ?', ['MCP Integration Category']);
        $this->assertCount(1, $rows, 'Category must exist exactly once regardless of call count.');
    }

    /**
     * Test find_or_create_category resolves a child under an explicitly named parent and
     * reports a structured failure with the 'parentnotfound' warning code when the requested
     * parent does not exist.
     */
    public function test_find_or_create_category_with_parent(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // Create the parent category first so it exists for lookup.
        $parent = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Parent Category')
        );
        $this->assertTrue($parent['success']);
        $parentid = (int) $parent['categoryid'];

        // Child resolves under the parent.
        $child = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Child Category', 'MCP Parent Category')
        );
        $this->assertTrue($child['success']);
        $parentidofchild = (int) $DB->get_field('course_categories', 'parent', ['id' => (int) $child['categoryid']]);
        $this->assertSame(
            $parentid,
            $parentidofchild,
            'Child category must be stored under the resolved parent.'
        );

        // A non-existent parent produces a structured failure with 'parentnotfound'.
        $missing = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Child Category', 'No Such Parent')
        );
        $this->assertFalse((bool) $missing['success']);
        $codes = array_column($missing['warnings'], 'warningcode');
        $this->assertContains('parentnotfound', (array) $codes);
    }

    /**
     * Test find_or_create_category refuses callers lacking moodle/category:manage: neither an
     * existing category name nor creation is allowed, so the caller cannot probe or create rows.
     */
    public function test_find_or_create_category_requires_capability(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // An existing category that the unprivileged user must not be able to resolve.
        $existing = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Secret Category')
        );
        $this->assertTrue($existing['success']);
        $existingid = (int) $existing['categoryid'];

        // Role that explicitly prevents moodle/category:manage at system context.
        $roleid = $this->getDataGenerator()->create_role(['shortname' => 'mcpnocatmanage']);
        $systemcontext = \context_system::instance();
        \assign_capability('moodle/category:manage', CAP_PREVENT, $roleid, $systemcontext->id);

        $user = $this->getDataGenerator()->create_user();
        \role_assign($roleid, $user->id, $systemcontext->id);
        // A second role assignment is not needed: authenticated users may read the site,
        // but the prevented capability blocks both lookup and creation.
        $this->setUser($user);

        // Probing an existing category name must fail without disclosing its id.
        $found = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Secret Category')
        );
        $this->assertFalse($found['success']);
        $this->assertSame(0, (int) $found['categoryid']);
        $this->assertFalse((bool) $found['created']);
        $this->assertSame('categoryaccessdenied', $found['warnings'][0]['warningcode']);

        // Attempting to create a new category must also be denied and must not insert a row.
        $created = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Forbidden New Category')
        );
        $this->assertFalse($created['success']);
        $this->assertSame(0, (int) $created['categoryid']);
        $this->assertFalse((bool) $created['created']);
        $this->assertSame('categoryaccessdenied', $created['warnings'][0]['warningcode']);
        $this->assertFalse(
            $DB->record_exists('course_categories', ['name' => 'MCP Forbidden New Category']),
            'A denied caller must not create categories.'
        );
        $this->assertTrue(
            $DB->record_exists('course_categories', ['id' => $existingid]),
            'The existing category must remain untouched.'
        );
    }

    /**
     * Test populate_course creates modules in append mode and then wipes them when the same
     * section is repopulated in replace mode, verifying module counts on the course.
     */
    public function test_populate_course_append_then_replace(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        // course_modules.section stores the course_sections.id, so resolve it once as a number.
        $sectionid = (int) $DB->get_field(
            'course_sections',
            'id',
            ['course' => $courseid, 'section' => 0],
            MUST_EXIST
        );

        // Append mode: create a page and a label, resolved into section 0 (default).
        $appendres = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'append', [[
                'sectionnum' => 0,
                'modules' => [
                    ['modname' => 'page', 'name' => 'Page A', 'content' => '<p>Body A</p>', 'visible' => 1],
                    ['modname' => 'label', 'name' => 'Label A', 'intro' => '<p>Note A</p>', 'visible' => 1],
                ],
            ]])
        );
        $this->assertTrue($appendres['success']);
        $this->assertGreaterThanOrEqual(
            2,
            (int) $appendres['modulescreated'],
            'Append mode must create both requested modules.'
        );

        // Both created modules are persisted in the target section.
        $countafterappend = $DB->count_records('course_modules', ['course' => $courseid, 'section' => $sectionid]);
        $this->assertGreaterThanOrEqual(2, (int) $countafterappend);

        // Replace mode on the same section wipes the modules left by append.
        $replaceres = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [
                    ['modname' => 'page', 'name' => 'Page B', 'content' => '<p>Body B</p>', 'visible' => 1],
                ],
            ]])
        );
        $this->assertTrue($replaceres['success']);
        $this->assertGreaterThanOrEqual(
            2,
            (int) $replaceres['modulesdeleted'],
            'Replace mode must delete the modules left in the section from the previous run.'
        );

        // After replacement exactly one module remains in that section.
        $remaining = $DB->count_records('course_modules', ['course' => $courseid, 'section' => $sectionid]);
        $this->assertSame(
            1,
            (int) $remaining,
            'Replace mode must leave exactly the single newly requested module in the section.'
        );

        // An unsupported modname is reported as a warning without a hard failure.
        $unsupported = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'append', [[
                'sectionnum' => 0,
                'modules' => [['modname' => 'forum', 'name' => 'Forum X']],
            ]])
        );
        $this->assertTrue($unsupported['success']);
    }

    /**
     * Test ensure_course create-then-update semantics: creating with visible=0 reports
     * created=true and visible=0, while a subsequent update on the same shortname reports
     * created=false and deliberately leaves the stored visibility flag untouched.
     */
    public function test_ensure_course_create_then_update_preserves_visible(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // Category is required for course creation; resolve one first.
        $cat = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Ensure Course Target')
        );
        $this->assertTrue($cat['success']);

        // Create a hidden course (visible=0).
        $created = external_api::clean_returnvalue(
            ensure_course::execute_returns(),
            ensure_course::execute('mcp-visible-1', 'MCP Visible Course', (int) $cat['categoryid'], '', 0)
        );
        $this->assertTrue($created['success']);
        $this->assertTrue((bool) $created['created'], 'First call must create the course.');
        $courseid = (int) $created['courseid'];
        $this->assertSame(0, (int) $created['visible'], 'Newly created course must be hidden.');

        // Update fullname and pass visible=1: update path ignores the visibility flag.
        $updated = external_api::clean_returnvalue(
            ensure_course::execute_returns(),
            ensure_course::execute('mcp-visible-1', 'MCP Visible Course Renamed', (int) $cat['categoryid'], '', 1)
        );
        $this->assertTrue($updated['success']);
        $this->assertFalse((bool) $updated['created'], 'Second call must find the existing course.');
        $this->assertSame(
            0,
            (int) $updated['visible'],
            'Update path must not change the stored visibility flag even when visible=1 is passed.'
        );

        // Confirm both fullname and untouched visibility on the persisted record.
        $record = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $this->assertSame('MCP Visible Course Renamed', (string) $record->fullname);
        $this->assertSame(0, (int) $record->visible);
    }

    /**
     * Test populate_course warning codes are alphanumeric (PARAM_ALPHANUM friendly) and that a
     * request with an unsupported modname yields the 'populateunsupportedmod' warning without aborting.
     */
    public function test_populate_course_alphanumeric_warning_codes(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();

        // A bogus modname triggers the unsupported-module warning; the run still succeeds.
        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute((int) $course->id, 'append', [[
                'sectionnum' => 0,
                'modules' => [['modname' => 'forum', 'name' => 'Unsupported Thing']],
            ]])
        );
        $this->assertTrue($result['success']);

        // Collect every warning code and assert it is alphanumeric (matches PARAM_ALPHANUM regex).
        foreach ($result['warnings'] as $warning) {
            $code = (string) ($warning['warningcode'] ?? '');
            $this->assertMatchesRegularExpression(
                '/^[a-zA-Z0-9]+$/',
                $code,
                'Every warning code must satisfy the PARAM_ALPHANUM pattern without underscores.'
            );
        }

        // The unsupported module surfaces exactly once with its dedicated code.
        $codes = array_column($result['warnings'], 'warningcode');
        $this->assertContains(
            'populateunsupportedmod',
            (array) $codes,
            'A request for an unknown modname must emit the populateunsupportedmod warning.'
        );
    }

    /**
     * Test that section names are correctly set when creating or updating sections.
     */
    public function test_populate_course_section_names(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course(['fullname' => 'Section Name Test Course']);
        $courseid = (int) $course->id;

        // 1. Test creating a new section with a specific name in append mode.
        $res = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'append', [[
                'sectionnum' => -1,
                'name' => 'Custom Section Name',
                'summary' => 'A custom summary',
                'visible' => 1,
                'modules' => [],
            ]])
        );
        $this->assertTrue($res['success']);
        $this->assertSame(1, $res['sectionsprocessed']);

        // Verify the section name in DB.
        $sections = $DB->get_records('course_sections', ['course' => $courseid]);
        $found = false;
        foreach ($sections as $s) {
            if (trim((string)$s->name) === 'Custom Section Name') {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'The section name "Custom Section Name" was not found in the database.');

        // 2. Test updating an existing section name.
        // First, create another section.
        $res2 = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'append', [[
                'sectionnum' => -1,
                'name' => 'Old Name',
                'visible' => 1,
                'modules' => [],
            ]])
        );
        $this->assertTrue($res2['success']);

        // Now update it.
        $res3 = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'append', [[
                'sectionnum' => -1, // This might create a NEW one if we don't know the section number.
                                     // Let's use sectionnum from the previous one if possible.
                'name' => 'New Name',
                'visible' => 1,
                'modules' => [],
            ]])
        );
        // Actually, resolve_section with -1 and name match should find it if we use the same name.
        // But we want to change the name.
        // Let's try to find the section number of 'Old Name'.
        $old_section = $DB->get_record('course_sections', ['course' => $courseid, 'name' => 'Old Name']);
        $this->assertNotEmpty($old_section);

        $res4 = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'append', [[
                'sectionnum' => (int)$old_section->section,
                'name' => 'Updated Name',
                'visible' => 1,
                'modules' => [],
            ]])
        );
        $this->assertTrue($res4['success']);

        // Verify the update.
        $updated_section = $DB->get_record('course_sections', ['id' => $old_section->id]);
        $this->assertSame('Updated Name', trim((string)$updated_section->name));
    }


    /**
     * Test ensure_course moves an existing course into another category when the caller holds
     * moodle/course:changecategory, and the new category is persisted on the course record.
     */
    public function test_ensure_course_moves_course_between_categories(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $sourcecat = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Move Source Category')
        );
        $targetcat = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Move Target Category')
        );
        $this->assertTrue($sourcecat['success']);
        $this->assertTrue($targetcat['success']);

        $created = external_api::clean_returnvalue(
            ensure_course::execute_returns(),
            ensure_course::execute('mcp-move-1', 'MCP Move Course', (int) $sourcecat['categoryid'], '', 1)
        );
        $this->assertTrue($created['success']);
        $courseid = (int) $created['courseid'];
        $this->assertSame(
            (int) $sourcecat['categoryid'],
            (int) $DB->get_field('course', 'category', ['id' => $courseid])
        );

        // A second call with a different category moves the course (admin holds changecategory).
        $moved = external_api::clean_returnvalue(
            ensure_course::execute_returns(),
            ensure_course::execute('mcp-move-1', 'MCP Move Course', (int) $targetcat['categoryid'], '', 1)
        );
        $this->assertTrue($moved['success']);
        $this->assertFalse((bool) $moved['created']);
        $this->assertSame(
            (int) $targetcat['categoryid'],
            (int) $DB->get_field('course', 'category', ['id' => $courseid]),
            'ensure_course must move the course into the requested category.'
        );

        // The course context must be relocated under the target category context as well: only
        // move_courses() calls context::update_moved(), update_course() leaves the path stale.
        $targetctx = \context_coursecat::instance((int) $targetcat['categoryid']);
        $movedpath = \context_course::instance($courseid)->path;
        $this->assertSame(
            $targetctx->path . '/',
            substr($movedpath, 0, strlen($targetctx->path) + 1),
            'ensure_course must relocate the course context under the target category.'
        );
    }

    /**
     * Test ensure_course refuses to move a course when the caller may update it but lacks
     * moodle/course:changecategory: the request fails with a controlled warning and the
     * stored category stays untouched.
     */
    public function test_ensure_course_category_change_requires_capability(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $sourcecat = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Locked Source Category')
        );
        $targetcat = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Locked Target Category')
        );
        $this->assertTrue($sourcecat['success']);
        $this->assertTrue($targetcat['success']);

        $course = $this->getDataGenerator()->create_course(['category' => (int) $sourcecat['categoryid']]);
        $courseid = (int) $course->id;
        $coursectx = \context_course::instance($courseid);

        // Custom role: may update the course, must not move it between categories.
        $roleid = $this->getDataGenerator()->create_role(['shortname' => 'mcpcourseupdate']);
        \assign_capability('moodle/course:update', CAP_ALLOW, $roleid, $coursectx->id);
        \assign_capability('moodle/course:changecategory', CAP_PREVENT, $roleid, $coursectx->id);

        // Enrol so require_login() inside validate_context() succeeds; the role is assigned here.
        $user = $this->getDataGenerator()->create_and_enrol($course, 'mcpcourseupdate');
        $this->setUser($user);

        // Sanity check: without a category change the same user may update the course.
        $samecategory = external_api::clean_returnvalue(
            ensure_course::execute_returns(),
            ensure_course::execute(
                (string) $course->shortname,
                'MCP Locked Renamed',
                (int) $sourcecat['categoryid'],
                '',
                1
            )
        );
        $this->assertTrue(
            $samecategory['success'],
            'A user holding moodle/course:update must be able to update course metadata.'
        );

        // Moving the course is denied because moodle/course:changecategory is prevented.
        $result = external_api::clean_returnvalue(
            ensure_course::execute_returns(),
            ensure_course::execute(
                (string) $course->shortname,
                'MCP Locked Renamed',
                (int) $targetcat['categoryid'],
                '',
                1
            )
        );

        $this->assertFalse($result['success']);
        $this->assertSame('courseaccessdenied', $result['warnings'][0]['warningcode']);
        $this->assertSame(
            (int) $sourcecat['categoryid'],
            (int) $DB->get_field('course', 'category', ['id' => $courseid]),
            'A denied category change must not move the course.'
        );
    }

    /**
     * Test ensure_course resolves shortnames through the shared collation key: a course stored as
     * 'MCPCollationShort' is reused when the caller sends 'mcpCOLLATIONshort'. PostgreSQL compares
     * shortname case-sensitively while MySQL does not, so the matching row must be picked in PHP.
     */
    public function test_ensure_course_shortname_collation_parity(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $category = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Collation Category')
        );
        $this->assertTrue($category['success']);
        $categoryid = (int) $category['categoryid'];

        $course = $this->getDataGenerator()->create_course([
            'shortname' => 'MCPCollationShort',
            'fullname' => 'MCP Collation Original',
            'category' => $categoryid,
        ]);
        $courseid = (int) $course->id;

        // Same category, different letter case: the existing course must be reused, not duplicated.
        $result = external_api::clean_returnvalue(
            ensure_course::execute_returns(),
            ensure_course::execute('mcpCOLLATIONshort', 'MCP Collation Renamed', $categoryid, '', 1)
        );
        $this->assertTrue($result['success']);
        $this->assertFalse((bool) $result['created'], 'A collation-equal shortname must not create a course.');
        $this->assertSame($courseid, (int) $result['courseid']);
        $this->assertSame(
            1,
            (int) $DB->count_records_select(
                'course',
                $DB->sql_like('shortname', ':needle', false, false),
                ['needle' => '%collationshort%']
            ),
            'The collation-equal lookup must not insert a second course.'
        );

        // The stored shortname keeps its original spelling, metadata is updated.
        $this->assertSame('MCPCollationShort', (string) $DB->get_field('course', 'shortname', ['id' => $courseid]));
        $this->assertSame('MCP Collation Renamed', (string) $DB->get_field('course', 'fullname', ['id' => $courseid]));
    }

    /**
     * Replace mode must update an existing module carrying the same (modname, name) in place,
     * preserving its cmid and reporting action='updated' with the reused module id.
     */
    public function test_populate_course_replace_preserves_cmid_same_name(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        // course_modules.section stores the course_sections.id, not the section number.
        $sectionid = (int) $DB->get_field(
            'course_sections',
            'id',
            ['course' => $courseid, 'section' => 0],
            MUST_EXIST
        );

        // First run has nothing to match, so the book is created from scratch.
        $created = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [[
                    'modname' => 'book',
                    'name' => 'Инструкция',
                    'intro' => '<p>Intro v1</p>',
                    'chapters' => [['title' => 'Ch1', 'content' => '<p>old</p>']],
                ]],
            ]])
        );
        $this->assertTrue($created['success']);
        $this->assertSame(1, (int) $created['modulescreated']);
        $this->assertSame(0, (int) $created['modulesupdated']);
        $this->assertSame('created', $created['modules'][0]['action']);
        $cmid = (int) $created['modules'][0]['cmid'];
        $this->assertGreaterThan(0, $cmid, 'A created module must report a positive cmid.');

        // The very same module id is visible through the structure service.
        $structure = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute($courseid)
        );
        $found = $this->find_structured_module($structure, $cmid);
        $this->assertNotNull($found, 'The created book must be listed in the course structure.');
        $this->assertSame('book', $found['modname']);

        // Second run with the same name must reuse the existing module instead of recreating it.
        $updated = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [[
                    'modname' => 'book',
                    'name' => 'Инструкция',
                    'intro' => '<p>Intro v2</p>',
                    'chapters' => [['title' => 'Ch1', 'content' => '<p>new</p>']],
                ]],
            ]])
        );
        $this->assertTrue($updated['success']);
        $this->assertSame(1, (int) $updated['modulesupdated']);
        $this->assertSame(
            0,
            (int) $updated['modulescreated'],
            'An update in place must not create a second module.'
        );
        $this->assertSame(
            0,
            (int) $updated['modulesdeleted'],
            'The matched module must not be deleted before the update.'
        );
        $this->assertSame('updated', $updated['modules'][0]['action']);
        $this->assertSame(
            $cmid,
            (int) $updated['modules'][0]['cmid'],
            'Replace mode must report the preserved course module id.'
        );

        // The cmid is alive and the section still holds exactly one module.
        $this->assertSame(
            1,
            (int) $DB->count_records('course_modules', ['id' => $cmid]),
            'The course module row must survive the replace run.'
        );
        $this->assertSame(1, (int) $DB->count_records(
            'course_modules',
            ['course' => $courseid, 'section' => $sectionid]
        ));

        // Book chapters were re-synchronised in place (one chapter, fresh content).
        $bookid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $chapters = $DB->get_records('book_chapters', ['bookid' => $bookid], 'pagenum ASC');
        $this->assertCount(1, $chapters, 'Chapter synchronisation must leave exactly the requested chapter.');
        $chapter = reset($chapters);
        $this->assertStringContainsString(
            'new',
            (string) $chapter->content,
            'Chapter content must be replaced by the schema content.'
        );
    }

    /**
     * Replace mode must bump the book revision exactly once: book_update_instance() inside
     * update_moduleinfo() owns the bump, so the plugin-side manual bump must not double-count.
     */
    public function test_populate_course_book_replace_bumps_revision(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        // First run creates the book from scratch.
        $created = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [[
                    'modname' => 'book',
                    'name' => 'Revision Book',
                    'intro' => '<p>Intro v1</p>',
                    'chapters' => [['title' => 'Ch1', 'content' => '<p>old</p>']],
                ]],
            ]])
        );
        $this->assertTrue($created['success']);
        $cmid = (int) $created['modules'][0]['cmid'];
        $bookid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $revisionaftercreate = (int) $DB->get_field('book', 'revision', ['id' => $bookid], MUST_EXIST);

        // Second run updates the same book in place with a new chapter set.
        $updated = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [[
                    'modname' => 'book',
                    'name' => 'Revision Book',
                    'intro' => '<p>Intro v2</p>',
                    'chapters' => [['title' => 'Ch1', 'content' => '<p>new</p>']],
                ]],
            ]])
        );
        $this->assertTrue($updated['success']);
        $this->assertSame('updated', $updated['modules'][0]['action']);

        // The revision must have advanced by exactly one: the core bump, not a double bump.
        $revisionafterupdate = (int) $DB->get_field('book', 'revision', ['id' => $bookid], MUST_EXIST);
        $this->assertSame(
            $revisionaftercreate + 1,
            $revisionafterupdate,
            'A book replace must bump the revision exactly once (no double bump).'
        );

        // The chapter set was replaced in place.
        $chapters = $DB->get_records('book_chapters', ['bookid' => $bookid], 'pagenum ASC');
        $this->assertCount(1, $chapters);
        $chapter = reset($chapters);
        $this->assertStringContainsString('new', (string) $chapter->content);
    }

    /**
     * Replace mode must re-synchronise the chapter set in place: every replaced chapter fires a
     * chapter_deleted event and every new chapter a chapter_created event, while the course
     * module id stays the same.
     */
    public function test_populate_course_book_replace_syncs_chapters_and_events(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        // First run creates the book with two chapters.
        $created = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [[
                    'modname' => 'book',
                    'name' => 'Events Book',
                    'intro' => '<p>Intro v1</p>',
                    'chapters' => [
                        ['title' => 'Ch1', 'content' => '<p>old one</p>'],
                        ['title' => 'Ch2', 'content' => '<p>old two</p>'],
                    ],
                ]],
            ]])
        );
        $this->assertTrue($created['success']);
        $cmid = (int) $created['modules'][0]['cmid'];
        $bookid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $oldchapters = $DB->get_records('book_chapters', ['bookid' => $bookid]);
        $this->assertCount(2, $oldchapters, 'The first run must create exactly two chapters.');

        // Second run replaces the chapter set; capture every event around it.
        $sink = $this->redirectEvents();
        $updated = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [[
                    'modname' => 'book',
                    'name' => 'Events Book',
                    'intro' => '<p>Intro v2</p>',
                    'chapters' => [
                        ['title' => 'Ch1', 'content' => '<p>new one</p>'],
                        ['title' => 'Ch2', 'content' => '<p>new two</p>'],
                        ['title' => 'Ch3', 'content' => '<p>new three</p>'],
                    ],
                ]],
            ]])
        );
        $events = $sink->get_events();
        $sink->close();

        $this->assertTrue($updated['success']);
        $this->assertSame('updated', $updated['modules'][0]['action']);
        $this->assertSame(
            $cmid,
            (int) $updated['modules'][0]['cmid'],
            'Replace mode must preserve the book course module id.'
        );

        // The chapter set now matches the schema exactly, in pagenum order.
        $chapters = $DB->get_records('book_chapters', ['bookid' => $bookid], 'pagenum ASC');
        $this->assertCount(3, $chapters, 'The replaced book must hold exactly the schema chapters.');
        $titles = [];
        foreach ($chapters as $chapter) {
            $titles[] = (string) $chapter->title;
        }
        $this->assertSame(['Ch1', 'Ch2', 'Ch3'], $titles);

        // Both old chapters were deleted and all three new chapters were created.
        $deleted = [];
        $createdevents = [];
        foreach ($events as $event) {
            if ($event instanceof \mod_book\event\chapter_deleted) {
                $deleted[] = (int) $event->objectid;
            } else if ($event instanceof \mod_book\event\chapter_created) {
                $createdevents[] = (int) $event->objectid;
            }
        }
        $oldids = [];
        foreach ($oldchapters as $oldchapter) {
            $oldids[] = (int) $oldchapter->id;
        }
        sort($oldids);
        sort($deleted);
        $this->assertSame(
            $oldids,
            $deleted,
            'chapter_deleted events must cover exactly the replaced chapters.'
        );
        $this->assertCount(3, $createdevents, 'Each new chapter must fire a chapter_created event.');
    }

    /**
     * Replace mode must create a brand new module (with a new cmid) when the requested name does
     * not match any existing module, deleting the stale one.
     */
    public function test_populate_course_replace_creates_new_for_different_name(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $sectionid = (int) $DB->get_field(
            'course_sections',
            'id',
            ['course' => $courseid, 'section' => 0],
            MUST_EXIST
        );

        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [['modname' => 'page', 'name' => 'Page A', 'content' => '<p>Body A</p>']],
            ]])
        );
        $this->assertTrue($first['success']);
        $this->assertSame('created', $first['modules'][0]['action']);
        $oldcmid = (int) $first['modules'][0]['cmid'];
        $this->assertGreaterThan(0, $oldcmid);

        // A different name cannot be matched, so the module is recreated from scratch.
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [['modname' => 'page', 'name' => 'Page B', 'content' => '<p>Body B</p>']],
            ]])
        );
        $this->assertTrue($second['success']);
        $this->assertSame(
            0,
            (int) $second['modulesupdated'],
            'A module carrying another name must not be treated as an update.'
        );
        $this->assertSame(1, (int) $second['modulescreated']);
        $this->assertSame('created', $second['modules'][0]['action']);

        $newcmid = (int) $second['modules'][0]['cmid'];
        $this->assertNotSame($oldcmid, $newcmid, 'A recreated module must get a new course module id.');
        $this->assertSame(
            0,
            (int) $DB->count_records('course_modules', ['id' => $oldcmid]),
            'The module with the previous name must be deleted in replace mode.'
        );
        $this->assertSame(1, (int) $DB->count_records(
            'course_modules',
            ['course' => $courseid, 'section' => $sectionid]
        ));
    }

    /**
     * Replace mode must delete modules that are absent from the schema while keeping the matched
     * module in place, and report the removed count.
     */
    public function test_populate_course_replace_deletes_removed_modules(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $sectionid = (int) $DB->get_field(
            'course_sections',
            'id',
            ['course' => $courseid, 'section' => 0],
            MUST_EXIST
        );

        $two = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [
                    ['modname' => 'page', 'name' => 'Keep Me', 'content' => '<p>Keep</p>'],
                    ['modname' => 'page', 'name' => 'Remove Me', 'content' => '<p>Remove</p>'],
                ],
            ]])
        );
        $this->assertTrue($two['success']);
        $this->assertSame(2, (int) $two['modulescreated']);
        $this->assertSame(2, (int) $DB->count_records(
            'course_modules',
            ['course' => $courseid, 'section' => $sectionid]
        ));

        // Only "Keep Me" is requested now: it must be updated and the other page deleted.
        $one = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [['modname' => 'page', 'name' => 'Keep Me', 'content' => '<p>Keep v2</p>']],
            ]])
        );
        $this->assertTrue($one['success']);
        $this->assertSame(1, (int) $one['modulesupdated']);
        $this->assertSame(0, (int) $one['modulescreated']);
        $this->assertGreaterThanOrEqual(
            1,
            (int) $one['modulesdeleted'],
            'A module missing from the schema must be deleted in replace mode.'
        );
        $this->assertCount(1, $one['modules']);
        $this->assertSame('updated', $one['modules'][0]['action']);

        // Exactly the surviving module remains in the section, and it is the matched "Keep Me" page
        // (the module name lives in the instance table, not in course_modules).
        $this->assertSame(1, (int) $DB->count_records(
            'course_modules',
            ['course' => $courseid, 'section' => $sectionid]
        ));
        $survivingcm = $DB->get_record(
            'course_modules',
            ['course' => $courseid, 'section' => $sectionid],
            '*',
            MUST_EXIST
        );
        $this->assertSame(
            (int) $one['modules'][0]['cmid'],
            (int) $survivingcm->id,
            'The matched module must keep its course module id.'
        );
        $this->assertSame('Keep Me', (string) $DB->get_field(
            'page',
            'name',
            ['id' => (int) $survivingcm->instance],
            MUST_EXIST
        ));
    }

    /**
     * A quiz repopulated with the same name and the same questions must be updated in place:
     * the cmid and instance are preserved and the question slots are not duplicated.
     */
    public function test_populate_course_quiz_update_preserves_cmid(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        // Import two questions so the quiz can actually carry slots.
        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $this->get_sample_xml(), 'Quiz Update Category')
        );
        $this->assertTrue($importres['success']);
        $questionids = array_map('intval', (array) $importres['questionids']);
        $this->assertCount(2, $questionids);

        // First run creates the quiz activity together with its slots.
        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Тест на месте',
                    'intro' => '<p>v1</p>',
                    'questionids' => $questionids,
                    'maxgrade' => 10.0,
                ]],
            ]])
        );
        $this->assertTrue($first['success']);
        $this->assertSame(1, (int) $first['modulescreated']);
        $cmid = (int) $first['modules'][0]['cmid'];
        $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $this->assertSame(2, (int) $DB->count_records('quiz_slots', ['quizid' => $quizid]));

        // Second run with the same name must update the quiz, not recreate it.
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Тест на месте',
                    'intro' => '<p>v2</p>',
                    'questionids' => $questionids,
                    'maxgrade' => 10.0,
                ]],
            ]])
        );
        $this->assertTrue($second['success']);
        $this->assertSame(1, (int) $second['modulesupdated']);
        $this->assertSame(0, (int) $second['modulescreated']);
        $this->assertSame('updated', $second['modules'][0]['action']);
        $this->assertSame(
            $cmid,
            (int) $second['modules'][0]['cmid'],
            'The quiz course module id must be preserved by an in-place update.'
        );

        // Same instance record and exactly the same number of slots (no duplicates).
        $this->assertSame($quizid, (int) $DB->get_field(
            'course_modules',
            'instance',
            ['id' => $cmid],
            MUST_EXIST
        ));
        $this->assertSame(1, (int) $DB->count_records('quiz', ['id' => $quizid]));
        $this->assertSame(
            2,
            (int) $DB->count_records('quiz_slots', ['quizid' => $quizid]),
            'Updating a quiz in place must not duplicate its question slots.'
        );
    }

    /**
     * The per-module report and the warning codes must stay PARAM_ALPHANUM friendly: the action
     * field only ever carries 'created' or 'updated' and no warning code contains underscores.
     */
    public function test_populate_course_new_warning_codes_alphanumeric(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $schema = [[
            'sectionnum' => 0,
            'modules' => [['modname' => 'page', 'name' => 'Action Page', 'content' => '<p>Body</p>']],
        ]];

        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $schema)
        );
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $schema)
        );

        $this->assertSame('created', $first['modules'][0]['action']);
        $this->assertSame('updated', $second['modules'][0]['action']);

        foreach ([$first, $second] as $result) {
            $this->assertTrue($result['success']);
            foreach ($result['warnings'] as $warning) {
                $code = (string) ($warning['warningcode'] ?? '');
                $this->assertMatchesRegularExpression(
                    '/^[a-zA-Z0-9]+$/',
                    $code,
                    'Every warning code must satisfy the PARAM_ALPHANUM pattern without underscores.'
                );
            }
            foreach ($result['modules'] as $module) {
                $action = (string) ($module['action'] ?? '');
                $this->assertMatchesRegularExpression(
                    '/^[a-zA-Z0-9]+$/',
                    $action,
                    'The module action must satisfy the PARAM_ALPHA pattern.'
                );
                $this->assertContains($action, ['created', 'updated']);
                $this->assertGreaterThan(
                    0,
                    (int) $module['cmid'],
                    'Every reported module must carry a positive cmid.'
                );
            }
        }
    }

    /**
     * Replace mode must match duplicate (modname, name) pairs in a deterministic FIFO order:
     * the first schema module takes the first existing module with that name, the second the second.
     */
    public function test_populate_course_replace_duplicate_names_fifo(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $sectionid = (int) $DB->get_field(
            'course_sections',
            'id',
            ['course' => $courseid, 'section' => 0],
            MUST_EXIST
        );

        $schema = [[
            'sectionnum' => 0,
            'modules' => [
                ['modname' => 'page', 'name' => 'Дубликат', 'content' => '<p>A1</p>'],
                ['modname' => 'page', 'name' => 'Дубликат', 'content' => '<p>A2</p>'],
            ],
        ]];

        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $schema)
        );
        $this->assertTrue($first['success']);
        $this->assertSame(2, (int) $first['modulescreated']);
        $this->assertSame('created', $first['modules'][0]['action']);
        $this->assertSame('created', $first['modules'][1]['action']);
        $firstcmid = (int) $first['modules'][0]['cmid'];
        $secondcmid = (int) $first['modules'][1]['cmid'];
        $this->assertGreaterThan(0, $firstcmid);
        $this->assertGreaterThan(0, $secondcmid);
        $this->assertNotSame($firstcmid, $secondcmid);

        // Second run must reuse both modules in sequence order without creating or deleting anything.
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $schema)
        );
        $this->assertTrue($second['success']);
        $this->assertSame(
            2,
            (int) $second['modulesupdated'],
            'Both duplicate-named modules must be matched and updated in place.'
        );
        $this->assertSame(0, (int) $second['modulescreated']);
        $this->assertSame(0, (int) $second['modulesdeleted']);
        $this->assertSame('updated', $second['modules'][0]['action']);
        $this->assertSame('updated', $second['modules'][1]['action']);
        // FIFO: the first schema module reuses the first existing cm, the second reuses the second.
        $this->assertSame(
            $firstcmid,
            (int) $second['modules'][0]['cmid'],
            'FIFO matching must reuse the first existing module for the first schema entry.'
        );
        $this->assertSame(
            $secondcmid,
            (int) $second['modules'][1]['cmid'],
            'FIFO matching must reuse the second existing module for the second schema entry.'
        );
        $this->assertSame(2, (int) $DB->count_records(
            'course_modules',
            ['course' => $courseid, 'section' => $sectionid]
        ));
    }

    /**
     * find_courses::execute() must filter courses by shortname and formatted full name
     * case-insensitively, and an empty query must return all non-site courses.
     */
    public function test_find_courses_filters_by_shortname_and_fullname(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $alpha = $generator->create_course([
            'shortname' => 'FCAlphaCourse',
            'fullname' => 'Find Alpha Course',
        ]);
        $beta = $generator->create_course([
            'shortname' => 'FCBetaCourse',
            'fullname' => 'Zeta Notes',
        ]);

        // An uppercase query must match lowercase shortnames: matching is case-insensitive.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('FCALPHA')
        );
        $this->assertTrue($result['success']);
        $ids = array_column($result['courses'], 'id');
        $this->assertContains((int) $alpha->id, $ids);
        $this->assertNotContains((int) $beta->id, $ids);

        // A query matching only the formatted full name must match too.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('notes')
        );
        $this->assertTrue($result['success']);
        $ids = array_column($result['courses'], 'id');
        $this->assertContains((int) $beta->id, $ids);
        $this->assertNotContains((int) $alpha->id, $ids);

        // An empty query returns every non-site course with the full field set.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('')
        );
        $this->assertTrue($result['success']);
        $this->assertEmpty($result['warnings'], 'Successful searches must not emit warnings.');
        foreach ($result['warnings'] as $warning) {
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9]+$/', (string) $warning['warningcode']);
        }
        $ids = array_column($result['courses'], 'id');
        $this->assertContains((int) $alpha->id, $ids);
        $this->assertContains((int) $beta->id, $ids);
        $this->assertNotContains(SITEID, $ids);
        foreach ($result['courses'] as $course) {
            $this->assertSame(
                ['id', 'shortname', 'fullname', 'categoryid', 'categoryname', 'visible'],
                array_keys($course)
            );
            $this->assertTrue(is_string($course['shortname']));
            $this->assertTrue(is_bool($course['visible']));
        }

        // The raw (unformatted) shortname must be returned verbatim.
        foreach ($result['courses'] as $course) {
            if ((int) $course['id'] === (int) $alpha->id) {
                $this->assertSame('FCAlphaCourse', $course['shortname']);
            }
        }
    }

    /**
     * find_courses::execute() must clamp the requested limit into the 1..100 range.
     */
    public function test_find_courses_clamps_limit(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        global $DB;

        // Count all non-site courses currently in the database (includes any default
        // course PHPUnit may have created) so the expectation is deterministic.
        $expected = (int) $DB->count_records('course') - 1;

        for ($i = 1; $i <= 5; $i++) {
            $this->getDataGenerator()->create_course([
                'shortname' => 'FCLimit' . $i,
                'fullname' => 'Limit Test Course ' . $i,
            ]);
            $expected++; // Account for the course just created.
        }

        // A limit of 0 must be clamped up to the lower bound of 1: at least two courses exist, so a returned count of exactly 1 proves the clamp.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('', 0, 0)
        );
        $this->assertTrue($result['success']);
        $this->assertCount(1, $result['courses'], 'A limit of 0 must be clamped to the minimum of 1.');

        // A limit above the maximum is clamped down; every non-site course still fits under 100.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('', 0, 999)
        );
        $this->assertTrue($result['success']);
        $this->assertCount(min(100, $expected), $result['courses'], 'A limit of 999 must be clamped to the maximum and return every non-site course.');
    }

    /**
     * find_courses::execute() must restrict results to one category when a positive
     * categoryid is given and report the raw category name for each match.
     */
    public function test_find_courses_category_filter_and_categoryname(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $category1 = $generator->create_category(['name' => 'FC First Category']);
        $category2 = $generator->create_category(['name' => 'FC Second Category']);
        $infirst = $generator->create_course([
            'shortname' => 'FCCatOne',
            'fullname' => 'Course In First Category',
            'category' => (int) $category1->id,
        ]);
        $insecond = $generator->create_course([
            'shortname' => 'FCCatTwo',
            'fullname' => 'Course In Second Category',
            'category' => (int) $category2->id,
        ]);

        // Restricting to the first category must return only its courses.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('', (int) $category1->id)
        );
        $this->assertTrue($result['success']);
        $ids = array_column($result['courses'], 'id');
        $this->assertContains((int) $infirst->id, $ids);
        $this->assertNotContains((int) $insecond->id, $ids);

        // Every entry must carry the filtered category id and its raw name.
        foreach ($result['courses'] as $course) {
            $this->assertSame((int) $category1->id, (int) $course['categoryid']);
        }
        $matching = [];
        foreach ($result['courses'] as $course) {
            if ((int) $course['id'] === (int) $infirst->id) {
                $matching[] = $course;
            }
        }
        $this->assertCount(1, $matching);
        $this->assertSame('FC First Category', $matching[0]['categoryname']);

        // A category name containing HTML special characters must be escaped by format_string().
        $htmlcategory = $generator->create_category(['name' => 'FC <b>Bold</b> & "Quote" Category']);
        $generator->create_course([
            'shortname' => 'FCHtmlCat',
            'fullname' => 'Course In Html Category',
            'category' => (int) $htmlcategory->id,
        ]);
        $htmlresult = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('', (int) $htmlcategory->id)
        );
        $this->assertTrue($htmlresult['success']);
        $this->assertCount(1, $htmlresult['courses']);
        $this->assertStringNotContainsString('<b>', $htmlresult['courses'][0]['categoryname']);
        $this->assertStringContainsString('&amp;', $htmlresult['courses'][0]['categoryname']);
    }

    /**
     * find_courses::execute() must skip hidden courses for callers without
     * moodle/course:viewhiddencourses while returning them in full to administrators.
     */
    public function test_find_courses_hides_hidden_from_student(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $visible = $generator->create_course([
            'shortname' => 'FCVisibleHidden',
            'fullname' => 'Visible Course For Hiding Test',
        ]);
        $hidden = $generator->create_course([
            'shortname' => 'FCHiddenSecret',
            'fullname' => 'Hidden Course For Hiding Test',
            'visible' => 0,
        ]);

        // Administrators hold the capability and must receive hidden courses in full.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('')
        );
        $this->assertTrue($result['success']);
        $hiddenentry = null;
        foreach ($result['courses'] as $course) {
            if ((int) $course['id'] === (int) $hidden->id) {
                $hiddenentry = $course;
            }
        }
        $this->assertNotNull($hiddenentry, 'Administrators must see hidden courses.');
        $this->assertFalse((bool) $hiddenentry['visible']);

        // A plain user without the capability must not receive hidden courses at all.
        $user = $generator->create_user();
        $this->setUser($user);
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('FC')
        );
        $this->assertTrue($result['success']);
        $ids = array_column($result['courses'], 'id');
        $this->assertContains((int) $visible->id, $ids);
        $this->assertNotContains(
            (int) $hidden->id,
            $ids,
            'Hidden courses must be skipped for users without moodle/course:viewhiddencourses.'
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

        // qtype and two-decimal mark in the heading of each question; slot numbers 1..2 exist.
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
     * Test that an admin deletes every empty section and the records really disappear.
     */
    public function test_delete_empty_sections_deletes_all_empty_sections(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course(['numsections' => 0]);
        course_create_sections_if_missing($course, [1, 2, 3]);

        $result = external_api::clean_returnvalue(
            delete_empty_sections::execute_returns(),
            delete_empty_sections::execute((int) $course->id)
        );
        $this->assertTrue($result['success']);
        $this->assertSame(3, $result['deletedcount']);
        // Deletion renumbers the following sections, so candidates are reported top-down.
        $this->assertSame([3, 2, 1], array_column($result['sections'], 'section'));
        foreach ($result['sections'] as $found) {
            $this->assertNotSame(
                '',
                trim((string) $found['name']),
                'Each deleted section must carry a resolved display name.'
            );
        }
        $this->assertEmpty($result['warnings']);

        // Only the general section survives in the database.
        $this->assertCount(1, $DB->get_records('course_sections', ['course' => (int) $course->id]));
        $this->assertSame(0, (int) $DB->get_field(
            'course_sections',
            'section',
            ['course' => (int) $course->id]
        ));
    }

    /**
     * Test that a dry run reports the empty sections without deleting anything.
     */
    public function test_delete_empty_sections_dry_run_reports_without_deleting(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course(['numsections' => 0]);
        course_create_sections_if_missing($course, [1, 2, 3]);

        $result = external_api::clean_returnvalue(
            delete_empty_sections::execute_returns(),
            delete_empty_sections::execute((int) $course->id, true)
        );
        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['deletedcount'], 'A dry run must never count deletions.');
        $this->assertSame([3, 2, 1], array_column($result['sections'], 'section'));
        $this->assertEmpty($result['warnings']);

        // All four sections (general plus three empty ones) are still in place.
        $this->assertCount(4, $DB->get_records('course_sections', ['course' => (int) $course->id]));
    }

    /**
     * Test that a section holding a module is kept while the other empty sections go.
     */
    public function test_delete_empty_sections_keeps_section_with_module(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course(['numsections' => 0]);
        course_create_sections_if_missing($course, [1, 2, 3]);
        // A label placed in section 2 makes that section non-deletable.
        $label = $this->getDataGenerator()->create_module('label', ['course' => $course, 'section' => 2]);

        $result = external_api::clean_returnvalue(
            delete_empty_sections::execute_returns(),
            delete_empty_sections::execute((int) $course->id)
        );
        $this->assertTrue($result['success']);
        $this->assertSame(2, $result['deletedcount']);
        $this->assertSame([3, 1], array_column($result['sections'], 'section'));
        $this->assertEmpty($result['warnings']);

        // Surviving sections were renumbered, so verify the label now sits in a real section.
        $labelcm = $DB->get_record('course_modules', ['id' => (int) $label->cmid], 'section', MUST_EXIST);
        $this->assertGreaterThan(
            0,
            (int) $labelcm->section,
            'The section holding the label must survive the run.'
        );
    }

    /**
     * Test that the general section is never treated as a deletion candidate.
     */
    public function test_delete_empty_sections_never_touches_section_zero(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        // A fresh course whose only (and therefore empty, per the plugin definition)
        // section is the general one.
        $course = $this->getDataGenerator()->create_course(['numsections' => 0]);

        $result = external_api::clean_returnvalue(
            delete_empty_sections::execute_returns(),
            delete_empty_sections::execute((int) $course->id)
        );
        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['deletedcount']);
        $this->assertSame([], $result['sections']);
        $this->assertEmpty($result['warnings']);
        $this->assertCount(1, $DB->get_records('course_sections', ['course' => (int) $course->id]));
        $this->assertSame(0, (int) $DB->get_field(
            'course_sections',
            'section',
            ['course' => (int) $course->id]
        ));
    }

    /**
     * Test that a user without moodle/course:update triggers a capability exception.
     */
    public function test_delete_empty_sections_requires_course_update_capability(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        course_create_sections_if_missing($course, [1]);

        // A plain enrolled student: no moodle/course:update, so the service must refuse.
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        delete_empty_sections::execute((int) $course->id);
    }

    /**
     * Test that a hidden empty section is preserved while visible empty sections
     * around it are still removed.
     */
    public function test_delete_empty_sections_keeps_hidden_empty_section(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course(['numsections' => 0]);
        course_create_sections_if_missing($course, [1, 2, 3]);

        // Hide section 2: a hidden placeholder must survive the cleanup untouched.
        $hiddensection = $DB->get_record(
            'course_sections',
            ['course' => (int) $course->id, 'section' => 2],
            '*',
            MUST_EXIST
        );
        $DB->update_record('course_sections', (object) [
            'id' => (int) $hiddensection->id,
            'visible' => 0,
        ]);
        rebuild_course_cache($course->id, true);

        $result = external_api::clean_returnvalue(
            delete_empty_sections::execute_returns(),
            delete_empty_sections::execute((int) $course->id)
        );
        $this->assertTrue($result['success']);
        $this->assertSame(2, $result['deletedcount']);
        // Only the visible empty sections 3 and 1 are candidates; the hidden 2 is skipped.
        $this->assertSame([3, 1], array_column($result['sections'], 'section'));
        $this->assertEmpty($result['warnings']);

        // General section plus the hidden one survive; section 2 was renumbered to 1.
        $survivors = $DB->get_records(
            'course_sections',
            ['course' => (int) $course->id],
            'section ASC'
        );
        $this->assertCount(2, $survivors);
        $hiddensurvivor = null;
        foreach ($survivors as $record) {
            if ((int) $record->section > 0) {
                $hiddensurvivor = $record;
            }
        }
        $this->assertNotNull($hiddensurvivor, 'The hidden section must survive the cleanup.');
        $this->assertSame(
            0,
            (int) $hiddensurvivor->visible,
            'The surviving section must still be hidden.'
        );
    }

    // ---------------------------------------------------------------------
    // upload_draft_file tests (Step 4).
    // ---------------------------------------------------------------------

    /**
     * Test upload_draft_file stores a valid base64 payload in the user's draft area.
     */
    public function test_upload_draft_file_success(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        global $USER;

        $content = 'Hello, draft file!';
        $res = upload_draft_file::execute('test.txt', base64_encode($content), 0);
        $res = external_api::clean_returnvalue(upload_draft_file::execute_returns(), $res);

        $this->assertTrue($res['success']);
        $this->assertGreaterThan(0, $res['draftitemid']);
        $this->assertSame('test.txt', $res['filename']);
        $this->assertSame(strlen($content), $res['filesize']);
        $this->assertEmpty($res['warnings']);

        // Verify the file actually exists in the draft area.
        $fs = get_file_storage();
        $files = $fs->get_area_files(
            \context_user::instance($USER->id)->id,
            'user',
            'draft',
            $res['draftitemid'],
            'itemid, filepath, filename',
            false
        );
        $this->assertCount(1, $files);
        $firstfile = reset($files);
        $this->assertSame('test.txt', $firstfile->get_filename());
        $this->assertSame($content, $firstfile->get_content());
    }

    /**
     * Test upload_draft_file rejects an empty filename with a structured warning.
     */
    public function test_upload_draft_file_empty_name(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $res = upload_draft_file::execute('   ', base64_encode('content'), 0);
        $res = external_api::clean_returnvalue(upload_draft_file::execute_returns(), $res);

        $this->assertFalse($res['success']);
        $this->assertSame(0, $res['draftitemid']);
        $this->assertSame('', $res['filename']);
        $this->assertSame(0, $res['filesize']);
        $this->assertNotEmpty($res['warnings']);
        $this->assertSame('uploademptyname', $res['warnings'][0]['warningcode']);
    }

    /**
     * Test upload_draft_file rejects invalid base64 content with a structured warning.
     */
    public function test_upload_draft_file_invalid_base64(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $res = upload_draft_file::execute('test.txt', 'not-valid-base64!!!', 0);
        $res = external_api::clean_returnvalue(upload_draft_file::execute_returns(), $res);

        $this->assertFalse($res['success']);
        $this->assertSame(0, $res['draftitemid']);
        $this->assertNotEmpty($res['warnings']);
        $this->assertSame('uploadinvalidbase64', $res['warnings'][0]['warningcode']);
    }

    /**
     * Test upload_draft_file rejects a file larger than 15 MB with a structured warning.
     */
    public function test_upload_draft_file_too_large(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // 15 MB + 1 byte exceeds MAX_FILESIZE (15 * 1024 * 1024).
        $oversized = str_repeat('A', 15 * 1024 * 1024 + 1);
        $res = upload_draft_file::execute('big.txt', base64_encode($oversized), 0);
        $res = external_api::clean_returnvalue(upload_draft_file::execute_returns(), $res);

        $this->assertFalse($res['success']);
        $this->assertSame(0, $res['draftitemid']);
        $this->assertNotEmpty($res['warnings']);
        $this->assertSame('uploadfiletoolarge', $res['warnings'][0]['warningcode']);
    }

    /**
     * Test upload_draft_file is idempotent: uploading the same filename twice
     * leaves exactly one file in the draft area with the updated content.
     */
    public function test_upload_draft_file_overwrite(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        global $USER;

        $draftitemid = file_get_unused_draft_itemid();

        // First upload.
        $res1 = upload_draft_file::execute('doc.txt', base64_encode('version 1'), $draftitemid);
        $res1 = external_api::clean_returnvalue(upload_draft_file::execute_returns(), $res1);
        $this->assertTrue($res1['success']);
        $this->assertSame($draftitemid, $res1['draftitemid']);

        // Second upload with the same filename but different content.
        $res2 = upload_draft_file::execute('doc.txt', base64_encode('version 2'), $draftitemid);
        $res2 = external_api::clean_returnvalue(upload_draft_file::execute_returns(), $res2);
        $this->assertTrue($res2['success']);
        $this->assertSame($draftitemid, $res2['draftitemid']);
        $this->assertSame(strlen('version 2'), $res2['filesize']);

        // Verify exactly one file remains in the draft area with the updated content.
        $fs = get_file_storage();
        $files = $fs->get_area_files(
            \context_user::instance($USER->id)->id,
            'user',
            'draft',
            $draftitemid,
            'itemid, filepath, filename',
            false
        );
        $this->assertCount(1, $files);
        $firstfile = reset($files);
        $this->assertSame('doc.txt', $firstfile->get_filename());
        $this->assertSame('version 2', $firstfile->get_content());
    }

    /**
     * Test upload_draft_file accepts a non-admin user holding the
     * manageownfiles capability at their own user context, and rejects the
     * upload once the capability is removed from the default user role.
     */
    public function test_upload_draft_file_non_admin_user(): void {
        $this->resetAfterTest(true);
        global $CFG, $DB;

        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $res = upload_draft_file::execute('userfile.txt', base64_encode('hello user'), 0);
        $res = external_api::clean_returnvalue(upload_draft_file::execute_returns(), $res);

        $this->assertTrue($res['success']);
        $this->assertGreaterThan(0, $res['draftitemid']);
        $this->assertSame('userfile.txt', $res['filename']);
        $this->assertSame(strlen('hello user'), $res['filesize']);
        $this->assertEmpty($res['warnings']);

        $files = get_file_storage()->get_area_files(
            \context_user::instance($user->id)->id,
            'user',
            'draft',
            $res['draftitemid'],
            'itemid, filepath, filename',
            false
        );
        $this->assertCount(1, $files);
        $firstfile = reset($files);
        $this->assertSame('hello user', $firstfile->get_content());

        // Removing the capability makes the gate deny the upload before any I/O.
        $authrole = $DB->get_record('role', ['id' => $CFG->defaultuserroleid]);
        unassign_capability('moodle/user:manageownfiles', $authrole->id);
        accesslib_clear_all_caches_for_unit_testing();

        $this->expectException(\required_capability_exception::class);
        upload_draft_file::execute('denied.txt', base64_encode('denied'), 0);
    }

    // ---------------------------------------------------------------------
    // populate_course resource tests (Step 4).
    // ---------------------------------------------------------------------

    /**
     * Test populate_course creates a resource module with a draft file attached.
     */
    public function test_populate_course_resource_create(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        global $USER, $DB;

        $course = $this->getDataGenerator()->create_course();

        // Prepare a draft file for the resource.
        $fs = get_file_storage();
        $draftitemid = file_get_unused_draft_itemid();
        $fs->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => 'resource.txt',
        ], 'Resource file content');

        $sections = [
            [
                'sectionnum' => 1,
                'name' => 'Resources',
                'modules' => [
                    [
                        'modname' => 'resource',
                        'name' => 'My Resource',
                        'intro' => '',
                        'content' => '',
                        'visible' => 1,
                        'draftitemid' => $draftitemid,
                        'display' => 0,
                    ],
                ],
            ],
        ];

        $res = populate_course::execute((int) $course->id, 'replace', $sections);
        $res = external_api::clean_returnvalue(populate_course::execute_returns(), $res);

        $this->assertTrue($res['success']);
        $this->assertSame(1, $res['modulescreated']);
        $this->assertEmpty($res['warnings']);

        // Verify the resource module exists and the file was moved from draft to mod_resource/content.
        $cmid = $res['modules'][0]['cmid'];
        $this->assertGreaterThan(0, $cmid);
        $this->assertSame('created', $res['modules'][0]['action']);

        // Get the resource instance id from course_modules.
        $resourceid = $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $resource = $DB->get_record('resource', ['id' => $resourceid], '*', MUST_EXIST);
        $this->assertSame('My Resource', $resource->name);

        // Verify the file is in mod_resource/content, not in the draft area anymore.
        $context = \context_module::instance($cmid);
        $files = $fs->get_area_files($context->id, 'mod_resource', 'content', 0, 'sortorder', false);
        $this->assertCount(1, $files);
        $firstfile = reset($files);
        $this->assertSame('resource.txt', $firstfile->get_filename());
        $this->assertSame('Resource file content', $firstfile->get_content());
    }

    /**
     * Test populate_course updates an existing resource module in replace mode:
     * the cmid is preserved, the revision is incremented, and the file content is replaced.
     */
    public function test_populate_course_resource_replace(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        global $USER, $DB;

        $course = $this->getDataGenerator()->create_course();

        // Create an initial resource with a file.
        $fs = get_file_storage();
        $draftitemid1 = file_get_unused_draft_itemid();
        $fs->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid1,
            'filepath' => '/',
            'filename' => 'resource.txt',
        ], 'Original content');

        $sections1 = [
            [
                'sectionnum' => 1,
                'name' => 'Resources',
                'modules' => [
                    [
                        'modname' => 'resource',
                        'name' => 'My Resource',
                        'intro' => '',
                        'content' => '',
                        'visible' => 1,
                        'draftitemid' => $draftitemid1,
                        'display' => 0,
                    ],
                ],
            ],
        ];

        $res1 = populate_course::execute((int) $course->id, 'replace', $sections1);
        $res1 = external_api::clean_returnvalue(populate_course::execute_returns(), $res1);
        $this->assertTrue($res1['success']);
        $this->assertSame(1, $res1['modulescreated']);

        $cmid = $res1['modules'][0]['cmid'];
        // Get the resource instance id from course_modules.
        $resourceid = $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $resource = $DB->get_record('resource', ['id' => $resourceid], '*', MUST_EXIST);
        $originalrevision = (int) $resource->revision;

        // Update the resource with new content.
        $draftitemid2 = file_get_unused_draft_itemid();
        $fs->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid2,
            'filepath' => '/',
            'filename' => 'resource.txt',
        ], 'Updated content');

        $sections2 = [
            [
                'sectionnum' => 1,
                'name' => 'Resources',
                'modules' => [
                    [
                        'modname' => 'resource',
                        'name' => 'My Resource',
                        'intro' => '',
                        'content' => '',
                        'visible' => 1,
                        'draftitemid' => $draftitemid2,
                        'display' => 0,
                    ],
                ],
            ],
        ];

        $res2 = populate_course::execute((int) $course->id, 'replace', $sections2);
        $res2 = external_api::clean_returnvalue(populate_course::execute_returns(), $res2);
        $this->assertTrue($res2['success']);
        $this->assertSame(0, $res2['modulescreated']);
        $this->assertSame(1, $res2['modulesupdated']);
        $this->assertSame('updated', $res2['modules'][0]['action']);
        $this->assertSame($cmid, $res2['modules'][0]['cmid']);

        // Verify the revision was incremented and the file content was replaced.
        $resource = $DB->get_record('resource', ['id' => $resourceid], '*', MUST_EXIST);
        $this->assertGreaterThan($originalrevision, (int) $resource->revision);

        $context = \context_module::instance($cmid);
        $files = $fs->get_area_files($context->id, 'mod_resource', 'content', 0, 'sortorder', false);
        $this->assertCount(1, $files);
        $firstfile = reset($files);
        $this->assertSame('resource.txt', $firstfile->get_filename());
        $this->assertSame('Updated content', $firstfile->get_content());
    }

    /**
     * Test populate_course rejects a user without moodle/course:manageactivities.
     */
    public function test_populate_course_resource_accessdenied(): void {
        $this->resetAfterTest(true);

        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        // Enrol the user so validate_context() passes; the test then exercises the
        // require_capability('moodle/course:manageactivities') check inside execute().
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');

        $sections = [
            [
                'sectionnum' => 1,
                'name' => 'Resources',
                'modules' => [
                    [
                        'modname' => 'resource',
                        'name' => 'Unauthorized Resource',
                        'intro' => '',
                        'content' => '',
                        'visible' => 1,
                        'draftitemid' => 0,
                        'display' => 0,
                    ],
                ],
            ],
        ];

        $this->expectException(\required_capability_exception::class);
        populate_course::execute((int) $course->id, 'replace', $sections);
    }
    /**
     * Issue #13: an explicit section number missing from the course must be created instead of
     * being silently skipped with a "section not found" warning.
     */
    public function test_populate_course_creates_missing_explicit_section(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // A course holding only the general section: section number 3 does not exist yet.
        $course = $this->getDataGenerator()->create_course(['numsections' => 0]);
        $courseid = (int) $course->id;
        $this->assertFalse(
            $DB->record_exists('course_sections', ['course' => $courseid, 'section' => 3]),
            'The fixture must start without section 3.'
        );

        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 3,
                'name' => 'Новая секция',
                'summary' => '<p>Описание</p>',
                'modules' => [[
                    'modname' => 'page',
                    'name' => 'Страница в новой секции',
                    'intro' => '',
                    'content' => '<p>Текст страницы</p>',
                ]],
            ]])
        );

        $this->assertTrue($result['success']);
        $this->assertSame(
            1,
            (int) $result['sectionsprocessed'],
            'A missing explicit section must be created and processed, not skipped.'
        );
        $this->assertSame(1, (int) $result['modulescreated']);
        $codes = array_column((array) $result['warnings'], 'warningcode');
        $this->assertNotContains(
            'populatesectionnotfound',
            $codes,
            'An absent explicit section number must be created instead of reported as not found.'
        );

        $section = $DB->get_record('course_sections', ['course' => $courseid, 'section' => 3], '*', MUST_EXIST);
        $this->assertSame('Новая секция', (string) $section->name);
        $cmid = (int) $result['modules'][0]['cmid'];
        $this->assertSame(
            (int) $section->id,
            (int) $DB->get_field('course_modules', 'section', ['id' => $cmid], MUST_EXIST),
            'The created module must land inside the created section.'
        );
    }

    /**
     * Issue #12: a failed in-place quiz update must neither delete the existing activity nor be
     * swallowed silently — a capability rejection has to abort the whole run loudly.
     */
    public function test_populate_course_quiz_update_failure_keeps_module(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $sections = [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'quiz',
                'name' => 'Тест без прав на правку',
                'intro' => '<p>v1</p>',
                'questionids' => [],
                'maxgrade' => 10.0,
            ]],
        ]];

        // The first run (admin) creates the quiz activity.
        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );
        $this->assertTrue($first['success']);
        $cmid = (int) $first['modules'][0]['cmid'];
        $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);

        // A course manager without mod/quiz:manage may not update the quiz in place.
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $courseid, 'student');
        $coursectx = \context_course::instance($courseid);
        $roleid = $this->getDataGenerator()->create_role(['shortname' => 'mcpquiznomanage']);
        \assign_capability('moodle/course:manageactivities', CAP_ALLOW, $roleid, $coursectx->id);
        $this->getDataGenerator()->role_assign($roleid, $user->id, $coursectx->id);
        $this->setUser($user);

        try {
            populate_course::execute($courseid, 'replace', $sections);
            $this->fail('A denied mod/quiz:manage capability must abort the populate run.');
        } catch (\required_capability_exception $e) {
            // Expected: the quiz update failure must never be downgraded to a silent warning.
            $this->assertNotEmpty($e->getMessage());
        }

        // The existing quiz survived the failed update: same cmid, same instance, same quiz record.
        $this->assertSame($quizid, (int) $DB->get_field(
            'course_modules',
            'instance',
            ['id' => $cmid, 'course' => $courseid],
            MUST_EXIST
        ));
        $this->assertTrue(
            $DB->record_exists('quiz', ['id' => $quizid]),
            'A failed quiz update must not delete the existing activity.'
        );
    }

    /**
     * Issue #12: replacing a quiz with a different question set rebuilds its slots in place and
     * keeps the course module id (no delete/recreate cycle, no duplicated slots).
     */
    public function test_populate_course_quiz_replace_rebuilds_slots(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $this->get_sample_xml(), 'Quiz Slots Category')
        );
        $this->assertTrue($importres['success']);
        $questionids = array_map('intval', (array) $importres['questionids']);
        $this->assertCount(2, $questionids);

        $buildsections = static function (array $ids): array {
            return [[
                'sectionnum' => 2,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Тест со слотом',
                    'intro' => '<p>v1</p>',
                    'questionids' => $ids,
                    'maxgrade' => 10.0,
                ]],
            ]];
        };

        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $buildsections($questionids))
        );
        $this->assertTrue($first['success']);
        $cmid = (int) $first['modules'][0]['cmid'];
        $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $this->assertSame(2, (int) $DB->count_records('quiz_slots', ['quizid' => $quizid]));

        // Second run swaps the two questions: an equal-sized replacement is not a truncation,
        // so slots are rebuilt in place and the cmid survives.
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $buildsections(array_reverse($questionids)))
        );
        $this->assertTrue($second['success']);
        $this->assertSame(1, (int) $second['modulesupdated']);
        $this->assertSame(0, (int) $second['modulescreated']);
        $this->assertSame(0, (int) $second['modulesdeleted']);
        $this->assertSame('updated', $second['modules'][0]['action']);
        $this->assertSame(
            $cmid,
            (int) $second['modules'][0]['cmid'],
            'Rebuilding the quiz slots must preserve the course module id.'
        );
        $this->assertSame($quizid, (int) $DB->get_field(
            'course_modules',
            'instance',
            ['id' => $cmid],
            MUST_EXIST
        ));
        $this->assertSame(
            2,
            (int) $DB->count_records('quiz_slots', ['quizid' => $quizid]),
            'The rebuilt quiz must carry exactly the requested question slots.'
        );
        $slotquestionids = array_map(
            static fn($slot): int => (int) ($slot->questionid ?? 0),
            array_values(\mod_quiz\quiz_settings::create($quizid)->get_structure()->get_slots())
        );
        $this->assertSame(
            array_reverse($questionids),
            $slotquestionids,
            'The rebuilt quiz must attach the questions in the requested order.'
        );
    }

    /**
     * Issue #12: re-running a build whose inline questions already exist must not leave the quiz
     * without slots and with sumgrades = 0 (the duplicate dedup path used to report no ids).
     */
    public function test_populate_course_quiz_update_after_duplicate_import_keeps_questions(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $xml = $this->get_sample_xml();
        $sections = static function (array $ids): array {
            return [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Тест идемпотентного билда',
                    'intro' => '<p>v1</p>',
                    'questionids' => $ids,
                    'maxgrade' => 10.0,
                ]],
            ]];
        };

        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $xml, 'Idempotent Quiz Category')
        );
        $firstids = array_map('intval', (array) $importres['questionids']);
        $this->assertCount(2, $firstids);

        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections($firstids))
        );
        $this->assertTrue($first['success']);
        $cmid = (int) $first['modules'][0]['cmid'];
        $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);

        // Second build: every question of the XML already exists in the category.
        $dupres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $xml, 'Idempotent Quiz Category')
        );
        $dupids = array_map('intval', (array) $dupres['questionids']);
        $this->assertSame(0, (int) $dupres['imported']);

        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections($dupids))
        );
        $this->assertTrue($second['success']);
        $this->assertSame(1, (int) $second['modulesupdated']);
        $this->assertSame(
            $cmid,
            (int) $second['modules'][0]['cmid'],
            'The quiz must be updated in place instead of being recreated.'
        );

        $this->assertSame(
            2,
            (int) $DB->count_records('quiz_slots', ['quizid' => $quizid]),
            'A duplicate-only rebuild must keep both question slots.'
        );
        $sumgrades = (float) $DB->get_field('quiz', 'sumgrades', ['id' => $quizid], MUST_EXIST);
        $this->assertGreaterThan(
            0.0,
            $sumgrades,
            'The updated quiz must keep a positive sumgrades value.'
        );
    }

    /**
     * Issue #12: get_moduleinfo_data() formats gradepass with the current locale ("0,00" on a
     * Russian site) and update_moduleinfo() writes it back into a numeric column. The locale
     * dependent grade fields must be dropped before the in-place update.
     */
    public function test_create_quiz_strips_locale_formatted_grade_fields(): void {
        $data = (object) [
            'gradepass' => '0,00',
            'gradepass_attempts' => '5,00',
            'grademax' => '10',
            'name' => 'Тест',
        ];

        $method = new \ReflectionMethod(create_quiz::class, 'strip_localised_grade_fields');
        $method->setAccessible(true);
        $method->invoke(null, $data);

        $this->assertFalse(
            property_exists($data, 'gradepass'),
            'The locale formatted gradepass must not reach the grade_items update.'
        );
        $this->assertFalse(
            property_exists($data, 'gradepass_attempts'),
            'Itemnumber suffixed gradepass fields must be dropped as well.'
        );
        $this->assertTrue(property_exists($data, 'grademax'));
        $this->assertTrue(property_exists($data, 'name'));
    }

    /**
     * Issue #18: replace mode must not delete system/unmanaged modules (qbank, forum)
     * that live outside SUPPORTED_MODS in the target section.
     */
    public function test_populate_course_replace_preserves_system_modules(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        // PHPUnit courses have newsitems=0, so section 0 has no auto-created modules:
        // create the system modules explicitly via the data generator and pin their cmids.
        // The generator returns the module record with an extra ->cmid field (data_generator.php:522).
        $forumcm = $this->getDataGenerator()->create_module(
            'forum',
            ['course' => $courseid, 'section' => 0]
        );
        $qbankcm = $this->getDataGenerator()->create_module(
            'qbank',
            ['course' => $courseid, 'section' => 0]
        );
        $forumcmid = (int) $forumcm->cmid;
        $qbankcmid = (int) $qbankcm->cmid;

        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [
                    ['modname' => 'page', 'name' => 'Page', 'content' => '<p>x</p>', 'visible' => 1],
                ],
            ]])
        );
        $this->assertTrue($result['success']);
        $this->assertSame(
            0,
            (int) $result['modulesdeleted'],
            'Replace mode must not delete system modules outside SUPPORTED_MODS.'
        );

        $this->assertTrue(
            $DB->record_exists('course_modules', ['id' => $forumcmid]),
            'The forum module must survive a replace run.'
        );
        $this->assertTrue(
            $DB->record_exists('course_modules', ['id' => $qbankcmid]),
            'The qbank module must survive a replace run.'
        );

        $section = $DB->get_record('course_sections', ['course' => $courseid, 'section' => 0], '*', MUST_EXIST);
        $sequence = array_filter(array_map('intval', explode(',', (string) $section->sequence)));
        $this->assertContains(
            $forumcmid,
            $sequence,
            'The preserved forum cmid must stay in the section sequence.'
        );
        $this->assertContains(
            $qbankcmid,
            $sequence,
            'The preserved qbank cmid must stay in the section sequence.'
        );
    }

    /**
     * Issue #18: a named section must resolve case-insensitively on a repeat run,
     * so the second populate updates the existing section and module in place
     * instead of creating a duplicate heading.
     */
    public function test_populate_course_named_sections_idempotent(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $schema = [[
            'sectionnum' => -1,
            'name' => 'Module One',
            'modules' => [
                ['modname' => 'page', 'name' => 'Page', 'content' => '<p>x</p>', 'visible' => 1],
            ],
        ]];

        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $schema)
        );
        $this->assertTrue($first['success']);
        $this->assertSame('created', $first['modules'][0]['action']);
        $pagecmid = (int) $first['modules'][0]['cmid'];
        $sectionsafterfirst = $DB->count_records('course_sections', ['course' => $courseid]);

        // Repeat run with the same name in a different case: must resolve to the same section.
        $schema[0]['name'] = 'module one';
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $schema)
        );
        $this->assertTrue($second['success']);
        $this->assertSame(
            'updated',
            $second['modules'][0]['action'],
            'The page module must be updated in place, not recreated.'
        );
        $this->assertSame(
            $pagecmid,
            (int) $second['modules'][0]['cmid'],
            'The cmid must be preserved across the repeat run.'
        );
        $this->assertSame(
            $sectionsafterfirst,
            $DB->count_records('course_sections', ['course' => $courseid]),
            'A repeat run must not create a duplicate section.'
        );

        // Exactly one section carries the name, regardless of case.
        $matches = 0;
        foreach ($DB->get_records('course_sections', ['course' => $courseid]) as $section) {
            if (mb_strtolower(trim((string) $section->name)) === 'module one') {
                $matches++;
            }
        }
        $this->assertSame(1, $matches, 'Exactly one section must carry the name "Module One".');
    }

    /**
     * Issue #19: a repeat import whose category name differs only in case must
     * reuse the existing question category instead of creating a duplicate.
     */
    public function test_import_xml_category_reuse_case_insensitive(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $xml = $this->get_sample_xml();

        // 1. First import creates the category and both questions.
        $first = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute((int) $course->id, $xml, 'E2E MySQL Import Case')
        );
        $this->assertTrue($first['success']);
        $this->assertSame(2, $first['imported']);
        $this->assertSame(0, $first['skipped']);
        $firstcategoryid = (int) $first['categoryid'];
        $firstids = array_map('intval', (array) $first['questionids']);
        sort($firstids);

        // 2. Repeat import with the same name in a different case must reuse the category.
        $second = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute((int) $course->id, $xml, 'e2e mysql import case')
        );
        $this->assertTrue($second['success']);
        $this->assertSame(0, $second['imported']);
        $this->assertSame(2, $second['skipped']);
        $this->assertSame(
            $firstcategoryid,
            (int) $second['categoryid'],
            'A case-variant category name must resolve to the existing category.'
        );
        $secondids = array_map('intval', (array) $second['questionids']);
        sort($secondids);
        $this->assertSame(
            $firstids,
            $secondids,
            'A fully duplicated import must return the ids of the already stored questions.'
        );

        // 3. Exactly one category carries the name in the bank context, regardless of case.
        $cm = \core_question\local\bank\question_bank_helper::get_default_open_instance_system_type($course, true);
        $this->assertNotNull($cm, 'The question bank module must exist after the first import.');
        $contextid = \context_module::instance($cm->id)->id;
        $topid = (int) question_get_top_category($contextid, true)->id;
        $matches = 0;
        foreach ($DB->get_records('question_categories', ['contextid' => $contextid, 'parent' => $topid]) as $candidate) {
            if (mb_strtolower(trim((string) $candidate->name)) === 'e2e mysql import case') {
                $matches++;
            }
        }
        $this->assertSame(1, $matches, 'Exactly one category must carry the name regardless of case.');
    }

    /**
     * W3: category names written by MySQL may contain NBSP where a space is expected, and
     * utf8mb4 collations treat both as equal. A repeat import must therefore resolve the
     * existing category by its collation key instead of creating a duplicate.
     */
    public function test_import_xml_category_nbsp_case_dedup(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $xml = $this->get_sample_xml();

        // 1. First import creates the category and both questions.
        $first = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute((int) $course->id, $xml, 'NBSP Import Case')
        );
        $this->assertTrue($first['success']);
        $this->assertSame(2, $first['imported']);
        $categoryid = (int) $first['categoryid'];

        // 2. Simulate the legacy MySQL representation: NBSP instead of plain spaces.
        $DB->set_field('question_categories', 'name', "NBSP\u{00A0}Import\u{00A0}Case", ['id' => $categoryid]);

        // 3. A case- and whitespace-variant name must resolve the stored category.
        $second = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute((int) $course->id, $xml, 'nbsp import case')
        );
        $this->assertTrue($second['success']);
        $this->assertSame(0, $second['imported'], 'No question must be stored twice.');
        $this->assertSame(2, $second['skipped'], 'Both questions must be reported as duplicates.');
        $this->assertSame(
            $categoryid,
            (int) $second['categoryid'],
            'An NBSP/case-variant category name must resolve to the existing category.'
        );

        // 4. Exactly one category in the bank context is collation-equivalent to the name.
        $cm = \core_question\local\bank\question_bank_helper::get_default_open_instance_system_type($course, true);
        $this->assertNotNull($cm, 'The question bank module must exist after the first import.');
        $contextid = \context_module::instance($cm->id)->id;
        $topid = (int) question_get_top_category($contextid, true)->id;
        $matches = 0;
        foreach ($DB->get_records('question_categories', ['contextid' => $contextid, 'parent' => $topid]) as $candidate) {
            if (\local_mcp\content_helper::collation_key((string) $candidate->name) === 'nbsp import case') {
                $matches++;
            }
        }
        $this->assertSame(1, $matches, 'Exactly one category must carry the collation-equivalent name.');
    }

    /**
     * Issue #20: a repeat find_or_create_category call whose name differs only
     * in case must resolve the existing category instead of creating a duplicate,
     * including when the parent is referenced by a case-variant name.
     */
    public function test_find_or_create_category_case_insensitive(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // 1. First call creates the category (created=true).
        $first = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('E2E-Staging-MySQL84')
        );
        $this->assertTrue($first['success']);
        $this->assertTrue((bool) $first['created'], 'First call must create the category.');
        $categoryid = (int) $first['categoryid'];

        // 2. Repeat call with the same name in a different case must find, not duplicate.
        $second = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('e2e-staging-mysql84')
        );
        $this->assertTrue($second['success']);
        $this->assertFalse((bool) $second['created'], 'A case-variant name must not recreate the category.');
        $this->assertSame(
            $categoryid,
            (int) $second['categoryid'],
            'A case-variant category name must resolve to the existing category.'
        );

        // 3. A child resolves its parent by a case-variant name.
        $child = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('Child Cat', 'e2e-staging-mysql84')
        );
        $this->assertTrue($child['success']);
        $parentidofchild = (int) $DB->get_field('course_categories', 'parent', ['id' => (int) $child['categoryid']]);
        $this->assertSame(
            $categoryid,
            $parentidofchild,
            'Child category must be stored under the parent resolved by a case-variant name.'
        );

        // 4. Exactly one top-level row carries the name, regardless of case.
        $matches = 0;
        foreach ($DB->get_records('course_categories', ['parent' => 0]) as $row) {
            if (mb_strtolower(trim((string) $row->name)) === 'e2e-staging-mysql84') {
                $matches++;
            }
        }
        $this->assertSame(1, $matches, 'Exactly one top-level category must carry the name regardless of case.');
    }

    /**
     * Issue #33: find_or_create_category must use the equality semantics of the production
     * collation (MySQL 8.4, utf8mb4_unicode_ci) instead of raw byte equality.
     *
     * Collation-equivalent names (case, trailing spaces, NBSP instead of a space) must
     * resolve the existing category, while punctuation stays significant: 'C' and 'C++'
     * are two different categories on MySQL and must stay two categories here as well.
     */
    public function test_find_or_create_category_collation_equivalence(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // 1. First call creates the category (created=true).
        $first = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('Collation Probe Category')
        );
        $this->assertTrue($first['success']);
        $this->assertTrue((bool) $first['created'], 'First call must create the category.');
        $categoryid = (int) $first['categoryid'];

        // 2-4. Collation-equivalent variants must resolve the existing category.
        $variants = [
            'case' => 'collation probe category',
            'trailing spaces' => 'Collation Probe Category   ',
            'non-breaking space' => "Collation\u{00A0}Probe Category",
        ];
        foreach ($variants as $label => $variant) {
            $result = external_api::clean_returnvalue(
                find_or_create_category::execute_returns(),
                find_or_create_category::execute($variant)
            );
            $this->assertTrue($result['success'], "Variant '{$label}' must succeed.");
            $this->assertFalse((bool) $result['created'], "Variant '{$label}' must not recreate the category.");
            $this->assertSame(
                $categoryid,
                (int) $result['categoryid'],
                "Variant '{$label}' must resolve to the existing category."
            );
        }

        // 5. Punctuation is significant: 'C' and 'C++' must remain two different categories.
        $singlechar = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('C')
        );
        $this->assertTrue($singlechar['success']);
        $this->assertTrue((bool) $singlechar['created'], "'C' must be created.");

        $punctuated = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('C++')
        );
        $this->assertTrue($punctuated['success']);
        $this->assertTrue((bool) $punctuated['created'], "'C++' must not reuse the 'C' category.");
        $this->assertNotSame(
            (int) $singlechar['categoryid'],
            (int) $punctuated['categoryid'],
            "'C' and 'C++' must be stored as two different categories."
        );

        // 6. Exactly one top-level row carries the canonical name, regardless of case.
        $matches = 0;
        foreach ($DB->get_records('course_categories', ['parent' => 0]) as $row) {
            if (mb_strtolower(trim((string) $row->name)) === 'collation probe category') {
                $matches++;
            }
        }
        $this->assertSame(1, $matches, 'Exactly one top-level category must carry the name regardless of case.');
    }

    /**
     * Test get_course_structure reports char_count_estimate heuristically: the character
     * count of in-process readable text for plain formats, and 0 (unknown) for binary
     * formats whose length is only known after extraction.
     */
    public function test_get_course_structure_resource_char_estimate(): void {
        global $USER;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        // Multi-byte content: the character count must differ from the byte size.
        $text = 'Привет мир';
        $fs = get_file_storage();
        $draftitemid = file_get_unused_draft_itemid();
        $fs->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => 'resource.txt',
        ], $text);

        // A binary resource stays supported, but its length must not be estimated by
        // running the extractor (no pdftotext subprocess while listing the structure).
        $binarydraftid = file_get_unused_draft_itemid();
        $fs->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $binarydraftid,
            'filepath' => '/',
            'filename' => 'resource.pdf',
        ], '%PDF-1.4 not a real document');

        $res = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'name' => 'Resources',
                'modules' => [[
                    'modname' => 'resource',
                    'name' => 'Char Estimate Resource',
                    'intro' => '',
                    'content' => '',
                    'visible' => 1,
                    'draftitemid' => $draftitemid,
                    'display' => 0,
                ], [
                    'modname' => 'resource',
                    'name' => 'Binary Estimate Resource',
                    'intro' => '',
                    'content' => '',
                    'visible' => 1,
                    'draftitemid' => $binarydraftid,
                    'display' => 0,
                ]],
            ]])
        );
        $this->assertTrue($res['success']);
        $cmid = (int) $res['modules'][0]['cmid'];

        $structure = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute($courseid)
        );
        $found = $this->find_structured_module($structure, $cmid);
        $this->assertNotNull($found, 'The resource module must be listed in the structure.');
        $this->assertSame('resource', $found['modname']);
        $this->assertSame(
            mb_strlen($text),
            (int) $found['char_count_estimate'],
            'char_count_estimate must equal the character count of the extracted text.'
        );
        $this->assertNotSame(
            strlen($text),
            (int) $found['char_count_estimate'],
            'char_count_estimate must count characters, not bytes.'
        );

        $binarycmid = (int) $res['modules'][1]['cmid'];
        $binaryfound = $this->find_structured_module($structure, $binarycmid);
        $this->assertNotNull($binaryfound, 'The binary resource module must be listed in the structure.');
        $this->assertTrue(
            (bool) $binaryfound['supported'],
            'A PDF resource must stay supported even when its length is unknown.'
        );
        $this->assertSame(
            0,
            (int) $binaryfound['char_count_estimate'],
            'Binary resources must report an unknown (0) length while listing the structure.'
        );
    }

    /**
     * Test populate_course in replace mode keeps a quiz idempotent: the cmid and instance
     * survive, question slots and attempts are preserved when questionids is omitted, and
     * visible=0 from the schema is applied to course_modules.visible.
     */
    public function test_populate_course_quiz_replace_idempotent(): void {
        global $DB, $USER;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $this->get_sample_xml(), 'Idempotent Quiz Visible Category')
        );
        $this->assertTrue($importres['success']);
        $questionids = array_map('intval', (array) $importres['questionids']);
        $this->assertCount(2, $questionids);

        $buildsections = static function (int $visible, ?array $ids = null): array {
            $module = [
                'modname' => 'quiz',
                'name' => 'Идемпотентный тест',
                'intro' => '<p>v1</p>',
                'maxgrade' => 10.0,
                'visible' => $visible,
            ];
            if ($ids !== null) {
                $module['questionids'] = $ids;
            }
            return [[
                'sectionnum' => 1,
                'modules' => [$module],
            ]];
        };

        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $buildsections(1, $questionids))
        );
        $this->assertTrue($first['success']);
        $cmid = (int) $first['modules'][0]['cmid'];
        $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $this->assertSame(2, (int) $DB->count_records('quiz_slots', ['quizid' => $quizid]));

        // Seed one attempt so the idempotent run cannot silently wipe it.
        // The quiz foreign key is the "quiz" column; "layout" is NOT NULL (empty = no questions).
        $now = time();
        $DB->insert_record('quiz_attempts', [
            'quiz' => $quizid,
            'userid' => (int) $USER->id,
            'attempt' => 1,
            'uniqueid' => 0,
            'layout' => '',
            'currentpage' => 0,
            'state' => 'finished',
            'timestart' => $now,
            'timefinish' => $now,
            'timemodified' => $now,
            'preview' => 0,
        ]);
        $attemptsbefore = (int) $DB->count_records('quiz_attempts', ['quiz' => $quizid]);
        $this->assertSame(1, $attemptsbefore);

        // Second run: same quiz, hidden, and without questionids.
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $buildsections(0))
        );
        $this->assertTrue($second['success']);
        $this->assertGreaterThanOrEqual(1, (int) $second['modulesupdated']);
        $this->assertSame('updated', $second['modules'][0]['action']);
        $this->assertSame(
            $cmid,
            (int) $second['modules'][0]['cmid'],
            'An idempotent quiz rebuild must preserve the course module id.'
        );
        $this->assertSame(
            $quizid,
            (int) $DB->get_field(
                'course_modules',
                'instance',
                ['id' => $cmid],
                MUST_EXIST
            ),
            'An idempotent quiz rebuild must preserve the quiz instance.'
        );
        $this->assertSame(
            2,
            (int) $DB->count_records('quiz_slots', ['quizid' => $quizid]),
            'An idempotent quiz rebuild must keep both question slots.'
        );
        $this->assertSame(
            $attemptsbefore,
            (int) $DB->count_records('quiz_attempts', ['quiz' => $quizid]),
            'An idempotent quiz rebuild must not delete existing attempts.'
        );
        $this->assertSame(
            0,
            (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST),
            'visible=0 from the schema must be applied to course_modules.visible.'
        );
    }

    /**
     * Issue #34: populate_course in replace mode must apply the requested maxgrade to an
     * existing quiz: quiz.grade and the activity grade item grademax must follow the new value.
     */
    public function test_populate_course_quiz_replace_applies_maxgrade(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $this->get_sample_xml(), 'Maxgrade Replace Category')
        );
        $this->assertTrue($importres['success']);
        $questionids = array_map('intval', (array) $importres['questionids']);
        $this->assertCount(2, $questionids);

        $buildsections = static function (float $maxgrade, ?array $ids = null): array {
            $module = [
                'modname' => 'quiz',
                'name' => 'Тест с maxgrade',
                'intro' => '<p>v1</p>',
                'maxgrade' => $maxgrade,
                'visible' => 1,
            ];
            if ($ids !== null) {
                $module['questionids'] = $ids;
            }
            return [[
                'sectionnum' => 1,
                'modules' => [$module],
            ]];
        };

        // First run: create the quiz with maxgrade=15.5 and both imported questions.
        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $buildsections(15.5, $questionids))
        );
        $this->assertTrue($first['success']);
        $cmid = (int) $first['modules'][0]['cmid'];
        $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $this->assertEqualsWithDelta(
            15.5,
            (float) $DB->get_field('quiz', 'grade', ['id' => $quizid], MUST_EXIST),
            0.0001,
            'The first run must persist the requested maxgrade on quiz.grade.'
        );

        // Second run: same quiz, maxgrade=20.0, without questionids.
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $buildsections(20.0))
        );
        $this->assertTrue($second['success']);
        $this->assertSame('updated', $second['modules'][0]['action']);
        $this->assertSame($cmid, (int) $second['modules'][0]['cmid']);
        $this->assertEqualsWithDelta(
            20.0,
            (float) $DB->get_field('quiz', 'grade', ['id' => $quizid], MUST_EXIST),
            0.0001,
            'The replace run must apply the new maxgrade to quiz.grade.'
        );
        $this->assertEqualsWithDelta(
            20.0,
            (float) $DB->get_field(
                'grade_items',
                'grademax',
                ['itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $quizid],
                MUST_EXIST
            ),
            0.0001,
            'The activity grade item must be rescaled to the new maximum grade.'
        );
    }

    /**
     * Issue #33: populate_course in replace mode must refuse to shrink an existing quiz
     * when fewer question ids are supplied and allow_shrink is not set. The request must
     * be rejected as a whole and the existing slots must survive.
     */
    public function test_populate_course_quiz_replace_shrink_blocked_without_allow_shrink(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $questionids = $this->create_question_ids($courseid, 20, 'Shrink Blocked Category');
        $this->assertCount(20, $questionids);

        // First run: create the quiz with all 20 questions.
        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $this->build_quiz_sections($questionids))
        );
        $this->assertTrue($first['success']);
        $cmid = (int) $first['modules'][0]['cmid'];
        $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $this->assertSame(20, (int) $DB->count_records('quiz_slots', ['quizid' => $quizid]));

        // Second run: only 6 of the 20 questions, allow_shrink not set.
        // Issue #43: the truncation gate must surface as the real quizshrinkblocked error with the
        // question counts and the allow_shrink hint, not as a generic populatedb failure.
        try {
            populate_course::execute($courseid, 'replace', $this->build_quiz_sections($questionids, 6));
            $this->fail('A shrinking replace without allow_shrink must raise quizshrinkblocked.');
        } catch (\moodle_exception $e) {
            $this->assertSame('quizshrinkblocked', $e->errorcode);
            $this->assertStringContainsString('20', $e->getMessage());
            $this->assertStringContainsString('6', $e->getMessage());
            $this->assertStringContainsString('allow_shrink', $e->getMessage());
        }
        $this->assertSame(
            20,
            (int) $DB->count_records('quiz_slots', ['quizid' => $quizid]),
            'A rejected shrink must leave all existing question slots intact.'
        );
    }

    /**
     * Issue #33: populate_course in replace mode with allow_shrink=true must replace the
     * quiz with the smaller question set while keeping the same cmid.
     */
    public function test_populate_course_quiz_replace_shrink_allowed_with_flag(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $questionids = $this->create_question_ids($courseid, 20, 'Shrink Allowed Category');
        $this->assertCount(20, $questionids);

        // First run: create the quiz with all 20 questions.
        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $this->build_quiz_sections($questionids))
        );
        $this->assertTrue($first['success']);
        $cmid = (int) $first['modules'][0]['cmid'];
        $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);

        // Second run: only 6 questions, allow_shrink=true.
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $this->build_quiz_sections($questionids, 6), true)
        );
        $this->assertTrue($second['success'], 'A shrinking replace with allow_shrink must succeed.');
        $this->assertSame('updated', $second['modules'][0]['action']);
        $this->assertSame(
            $cmid,
            (int) $second['modules'][0]['cmid'],
            'An allowed shrink must keep the same course module id.'
        );
        $this->assertSame(
            6,
            (int) $DB->count_records('quiz_slots', ['quizid' => $quizid]),
            'An allowed shrink must leave exactly the requested number of slots.'
        );
    }

    /**
     * Issue #33: populate_course in append mode must not touch an existing quiz at all —
     * its slots, cmid and instance survive untouched.
     */
    public function test_populate_course_quiz_append_keeps_existing_quiz_slots(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $questionids = $this->create_question_ids($courseid, 20, 'Append Keeps Slots Category');
        $this->assertCount(20, $questionids);

        // First run: create the quiz with all 20 questions.
        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $this->build_quiz_sections($questionids))
        );
        $this->assertTrue($first['success']);
        $cmid = (int) $first['modules'][0]['cmid'];
        $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);

        // Second run: append mode re-uses the same quiz name with only 6 questions.
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'append', $this->build_quiz_sections($questionids, 6))
        );
        $this->assertTrue($second['success']);
        $this->assertSame(
            20,
            (int) $DB->count_records('quiz_slots', ['quizid' => $quizid]),
            'Append mode must not remove slots from the existing quiz.'
        );
        // The append payload carries no cmid, so the existing module is matched by
        // name; the instance must survive untouched.
        $this->assertSame(
            $quizid,
            (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST),
            'Append mode must keep the existing course module untouched.'
        );
    }

    /**
     * Import $count questions through import_xml and return their ids.
     *
     * @param int $courseid The course to import into.
     * @param int $count The number of question ids to return.
     * @param string $categoryname The category name for the import.
     * @return array The imported question ids.
     */
    private function create_question_ids(int $courseid, int $count, string $categoryname): array {
        $xml = $this->get_sample_xml();
        // The sample XML yields 2 questions; duplicate the question blocks to reach $count.
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $questions = $dom->getElementsByTagName('question');
        $blocks = [];
        foreach ($questions as $question) {
            $blocks[] = $dom->saveXML($question);
        }
        $this->assertNotEmpty($blocks, 'The sample XML must contain question blocks.');
        $merged = '';
        for ($i = 0; $i < $count; $i++) {
            $merged .= $blocks[$i % count($blocks)];
        }
        $newdom = new \DOMDocument('1.0', 'UTF-8');
        $newdom->loadXML('<quiz>' . $merged . '</quiz>');
        $fullxml = $newdom->saveXML();

        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $fullxml, $categoryname)
        );
        $this->assertTrue($importres['success']);
        return array_map('intval', (array) $importres['questionids']);
    }

    /**
     * Build a single-quiz populate_course section payload.
     *
     * @param array $questionids The question ids to place in the quiz.
     * @param int|null $limit Optional cap on the number of question ids.
     * @return array The sections payload for populate_course.
     */
    private function build_quiz_sections(array $questionids, ?int $limit = null): array {
        $ids = $limit === null ? $questionids : array_slice($questionids, 0, $limit);
        return [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'quiz',
                'name' => 'Тест усечения',
                'intro' => '<p>v1</p>',
                'maxgrade' => 10.0,
                'visible' => 1,
                'questionids' => $ids,
            ]],
        ]];
    }

    /**
     * Issue #25: an unchanged label must be updated in place (same cmid), while a label whose
     * content really changed is recreated with a new cmid.
     */
    public function test_populate_course_label_replace_preserves_cmid(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $buildsections = static function (string $intro): array {
            return [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'label',
                    'name' => 'Метка',
                    'intro' => $intro,
                    'visible' => 1,
                ]],
            ]];
        };

        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $buildsections('<p>v1</p>'))
        );
        $this->assertTrue($first['success']);
        $cmid = (int) $first['modules'][0]['cmid'];
        $this->assertSame('created', $first['modules'][0]['action']);
        $labelid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);

        // An unchanged repeat run updates in place: same cmid, same label instance.
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $buildsections('<p>v1</p>'))
        );
        $this->assertTrue($second['success']);
        $this->assertSame(
            'updated',
            $second['modules'][0]['action'],
            'An unchanged label must be updated in place, not recreated.'
        );
        $this->assertSame(
            $cmid,
            (int) $second['modules'][0]['cmid'],
            'An unchanged label must keep the same course module id.'
        );
        $this->assertSame(
            $labelid,
            (int) $DB->get_field(
                'course_modules',
                'instance',
                ['id' => $cmid],
                MUST_EXIST
            ),
            'An unchanged label must keep the same label instance.'
        );

        // A content change recreates the label with a new cmid.
        $third = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $buildsections('<p>v2</p>'))
        );
        $this->assertTrue($third['success']);
        $this->assertNotSame(
            $cmid,
            (int) $third['modules'][0]['cmid'],
            'A label whose content changed must be recreated with a new cmid.'
        );
    }

    /**
     * Test that populate_course creates a mod_url module and stores
     * externalurl, display and printintro in the url table.
     */
    public function test_populate_course_url_create_stores_externalurl(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $sections = [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'url',
                'name' => 'Test URL',
                'intro' => 'URL module intro',
                'externalurl' => 'https://example.com',
                'display' => 1,
                'visible' => 1,
            ]],
        ]];

        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['modulescreated']);
        $this->assertSame('created', $result['modules'][0]['action']);

        $cmid = (int) $result['modules'][0]['cmid'];
        $this->assertGreaterThan(0, $cmid);

        $cm = $DB->get_record('course_modules', ['id' => $cmid], '*', MUST_EXIST);
        $this->assertSame(1, (int) $cm->visible);

        $urlrecord = $DB->get_record('url', ['id' => $cm->instance], '*', MUST_EXIST);
        $this->assertSame('https://example.com', $urlrecord->externalurl);
        $this->assertSame(1, (int) $urlrecord->display);

        $this->assertStringContainsString(
            '"printintro";i:0;',
            (string) $urlrecord->displayoptions,
            'printintro must be stored as 0 in the serialised display options.'
        );
    }

    /**
     * Test that populate_course updates the externalurl of an existing
     * mod_url module in replace mode.
     */
    public function test_populate_course_url_update_changes_externalurl(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $buildsections = static function (string $externalurl): array {
            return [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'url',
                    'name' => 'Test URL',
                    'externalurl' => $externalurl,
                    'display' => 1,
                    'visible' => 1,
                ]],
            ]];
        };

        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $buildsections('https://example.com'))
        );
        $this->assertTrue($first['success']);
        $cmid = (int) $first['modules'][0]['cmid'];

        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $buildsections('https://example.org/updated'))
        );

        $this->assertTrue($second['success']);
        $this->assertSame(1, $second['modulesupdated']);
        $this->assertSame('updated', $second['modules'][0]['action']);
        $this->assertSame($cmid, (int) $second['modules'][0]['cmid']);

        $cm = $DB->get_record('course_modules', ['id' => $cmid], '*', MUST_EXIST);
        $urlrecord = $DB->get_record('url', ['id' => $cm->instance], '*', MUST_EXIST);
        $this->assertSame('https://example.org/updated', $urlrecord->externalurl);
    }

    /**
     * Test that populate_course applies visible=0 to a mod_url module.
     */
    public function test_populate_course_url_visible_zero_applied(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $sections = [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'url',
                'name' => 'Hidden URL',
                'externalurl' => 'https://example.com',
                'display' => 1,
                'visible' => 0,
            ]],
        ]];

        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['modulescreated']);

        $cmid = (int) $result['modules'][0]['cmid'];
        $cm = $DB->get_record('course_modules', ['id' => $cmid], '*', MUST_EXIST);
        $this->assertSame(0, (int) $cm->visible);
    }

    /**
     * Test that populate_course applies visible=0 to a newly created section.
     */
    public function test_populate_course_section_visible_zero_applied(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        // A course with only the general section: section 1 must be created new by populate_course.
        $course = $this->getDataGenerator()->create_course(['numsections' => 0]);
        $courseid = (int) $course->id;

        $sections = [[
            'sectionnum' => 1,
            'visible' => 0,
            'modules' => [],
        ]];

        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );

        $this->assertTrue($result['success']);
        $this->assertEmpty($result['warnings']);

        $modinfo = get_fast_modinfo($courseid);
        $sectioninfo = $modinfo->get_section_info(1);
        $this->assertSame(0, (int) $sectioninfo->visible);

        $sectionrecord = $DB->get_record('course_sections', ['course' => $courseid, 'section' => 1], '*', MUST_EXIST);
        $this->assertSame(0, (int) $sectionrecord->visible);
    }

    /**
     * Test that populate_course skips a mod_url module without externalurl
     * and reports the populateurlrequired warning.
     */
    public function test_populate_course_url_missing_externalurl_warns(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $sections = [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'url',
                'name' => 'Broken URL',
                'display' => 1,
                'visible' => 1,
            ]],
        ]];

        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );

        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['modulescreated']);
        $this->assertCount(1, $result['warnings']);
        $this->assertSame('populateurlrequired', $result['warnings'][0]['warningcode']);
        $this->assertSame(0, $DB->count_records('url'));
    }

    /**
     * Test that get_course_structure returns the url and visible fields
     * for a mod_url module.
     */
    public function test_get_course_structure_url_module_reports_url_and_visible(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $sections = [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'url',
                'name' => 'Test URL',
                'externalurl' => 'https://example.com',
                'display' => 1,
                'visible' => 1,
            ]],
        ]];

        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );
        $this->assertTrue($result['success']);
        $cmid = (int) $result['modules'][0]['cmid'];

        $structure = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute($courseid)
        );

        $module = $this->find_structured_module($structure, $cmid);
        $this->assertNotNull($module, 'The created url module must be listed in the structure.');
        $this->assertSame('url', $module['modname']);
        $this->assertSame('https://example.com', $module['url']);
        $this->assertSame(1, $module['visible']);
    }

    /**
     * Issue #41: a name with leading/trailing and doubled internal whitespace
     * must resolve to an existing category instead of creating a duplicate,
     * and the canonical (whitespace-collapsed) name must be the one stored.
     */
    public function test_find_or_create_category_whitespace_normalisation(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // 1. Create the category with a canonical name.
        $first = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('QA Wiki Stage')
        );
        $this->assertTrue($first['success']);
        $this->assertTrue((bool) $first['created'], 'First call must create the category.');
        $categoryid = (int) $first['categoryid'];

        // 2. A whitespace-heavy variant must find the existing row, not duplicate it.
        $second = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute(' qa  wiki stage ')
        );
        $this->assertTrue($second['success']);
        $this->assertFalse((bool) $second['created'], 'A whitespace-variant name must not recreate the category.');
        $this->assertSame(
            $categoryid,
            (int) $second['categoryid'],
            'A whitespace-variant category name must resolve to the existing category.'
        );

        // 3. The stored name must be canonical (no doubled/edge whitespace).
        $storedname = (string) $DB->get_field('course_categories', 'name', ['id' => $categoryid]);
        $this->assertSame('QA Wiki Stage', $storedname, 'The stored name must keep its canonical form.');

        // 4. Creating a new category through a whitespace-heavy name stores the
        // canonical form, so later lookups stay consistent.
        $third = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('  New   Docs  Category  ')
        );
        $this->assertTrue($third['success']);
        $this->assertTrue((bool) $third['created'], 'A brand-new category must be created.');
        $storednew = (string) $DB->get_field('course_categories', 'name', ['id' => (int) $third['categoryid']]);
        $this->assertSame('New Docs Category', $storednew, 'A created category must be stored in canonical form.');

        // 5. Exactly one top-level row matches the canonical name.
        $matches = 0;
        foreach ($DB->get_records('course_categories', ['parent' => 0]) as $row) {
            if (\local_mcp\content_helper::collation_key((string) $row->name) === 'qa wiki stage') {
                $matches++;
            }
        }
        $this->assertSame(1, $matches, 'Exactly one top-level category must match after whitespace folding.');
    }

    /**
     * Issue #41 follow-up: get_course_structure must report a url module as
     * supported with the external URL length as the character estimate.
     */
    public function test_get_course_structure_url_module_supported_estimate(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $sections = [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'url',
                'name' => 'Docs Link',
                'externalurl' => 'https://docs.example.com/guide',
                'display' => 1,
                'visible' => 1,
            ]],
        ]];

        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );
        $this->assertTrue($result['success']);
        $cmid = (int) $result['modules'][0]['cmid'];

        $structure = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute($courseid)
        );

        $module = $this->find_structured_module($structure, $cmid);
        $this->assertNotNull($module, 'The created url module must be listed in the structure.');
        $this->assertTrue((bool) $module['supported'], 'A url module with a non-empty URL must be supported.');
        $this->assertSame(
            mb_strlen('https://docs.example.com/guide'),
            (int) $module['char_count_estimate'],
            'The estimate must equal the external URL length.'
        );
    }

    /**
     * Test that an explicit module idnumber is persisted and never wiped by a later run.
     */
    public function test_populate_course_idnumber_persisted(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $sections = [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'page',
                'name' => 'Tagged Page',
                'content' => '<p>Body</p>',
                'idnumber' => 'Q1',
                'visible' => 1,
            ]],
        ]];

        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );
        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['modulescreated']);
        $cmid = (int) $result['modules'][0]['cmid'];
        $this->assertSame(
            'Q1',
            $DB->get_field('course_modules', 'idnumber', ['id' => $cmid]),
            'The module idnumber must be stored on the course module.'
        );

        // A repeated run without the idnumber must keep the stored value.
        $norun = [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'page',
                'name' => 'Tagged Page',
                'content' => '<p>Body</p>',
                'visible' => 1,
            ]],
        ]];
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $norun)
        );
        $this->assertTrue($second['success']);
        $this->assertSame($cmid, (int) $second['modules'][0]['cmid']);
        $this->assertSame(
            'Q1',
            $DB->get_field('course_modules', 'idnumber', ['id' => $cmid]),
            'An empty idnumber must not overwrite the stored value.'
        );
    }

    /**
     * Test that a module matched by idnumber keeps its cmid when it is renamed.
     */
    public function test_populate_course_idnumber_rename_preserves_cmid(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $first = [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'page',
                'name' => 'Original Page',
                'content' => '<p>Body</p>',
                'idnumber' => 'P-RENAME',
                'visible' => 1,
            ]],
        ]];
        $created = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $first)
        );
        $this->assertTrue($created['success']);
        $cmid = (int) $created['modules'][0]['cmid'];

        // The same idnumber with a new name must update the module in place.
        $renamed = [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'page',
                'name' => 'Renamed Page',
                'content' => '<p>Body</p>',
                'idnumber' => 'P-RENAME',
                'visible' => 1,
            ]],
        ]];
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $renamed)
        );
        $this->assertTrue($second['success']);
        $this->assertSame(0, $second['modulesdeleted'], 'The renamed module must not be deleted as a leftover.');
        $this->assertSame($cmid, (int) $second['modules'][0]['cmid'], 'The idnumber match must keep the cmid.');
        $this->assertSame('updated', (string) $second['modules'][0]['action']);

        $instanceid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);
        $this->assertSame(
            'Renamed Page',
            (string) $DB->get_field('page', 'name', ['id' => $instanceid]),
            'The matched module instance must carry the new name.'
        );
    }

    /**
     * Test that a module matched by idnumber in another section is moved, keeping its cmid.
     */
    public function test_populate_course_idnumber_moves_across_sections(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $courseid = (int) $course->id;

        $initial = [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'page',
                'name' => 'Moving Page',
                'content' => '<p>Body</p>',
                'idnumber' => 'P-MOVE',
                'visible' => 1,
            ]],
        ]];
        $created = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $initial)
        );
        $this->assertTrue($created['success']);
        $cmid = (int) $created['modules'][0]['cmid'];
        $oldsectionid = (int) $DB->get_field('course_modules', 'section', ['id' => $cmid]);

        // Full schema: section 1 is processed first (its leftover must survive) and section 2
        // claims the module through its idnumber.
        $moved = [
            ['sectionnum' => 1, 'modules' => []],
            ['sectionnum' => 2, 'modules' => [[
                'modname' => 'page',
                'name' => 'Moving Page Renamed',
                'content' => '<p>Body</p>',
                'idnumber' => 'P-MOVE',
                'visible' => 1,
            ]]],
        ];
        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $moved)
        );
        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['modulesdeleted'], 'The moved module must not be deleted in section 1.');
        $this->assertSame($cmid, (int) $result['modules'][0]['cmid'], 'The cross-section match must keep the cmid.');

        $newsectionid = (int) $DB->get_field('course_modules', 'section', ['id' => $cmid]);
        $this->assertNotSame($oldsectionid, $newsectionid, 'The module must be re-attached to the target section.');
        $targetsection = $DB->get_record('course_sections', ['course' => $courseid, 'section' => 2], '*', MUST_EXIST);
        $this->assertSame((int) $targetsection->id, $newsectionid);
        $this->assertContains(
            (string) $cmid,
            explode(',', (string) $targetsection->sequence),
            'The moved module must be listed in the target section sequence.'
        );
    }
}
