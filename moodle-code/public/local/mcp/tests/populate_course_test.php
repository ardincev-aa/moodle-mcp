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
use local_mcp\external\get_course_structure;
use local_mcp\external\import_xml;
use local_mcp\external\populate_course;

defined('MOODLE_INTERNAL') || die();

/**
 * Integration tests for local_mcp: populate_course web service.
 *
 * @package    local_mcp
 * @category   test
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(populate_course::class)]
final class populate_course_test extends externallib_testcase {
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
     * Test populate_course creates modules in append mode and then wipes them when the same
     * section is repopulated in replace mode, verifying module counts on the course.
     */
    public function test_populate_course_append_then_replace(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        // The course_modules.section column stores the course_sections.id; resolve it once as a number.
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
        $oldsection = $DB->get_record('course_sections', ['course' => $courseid, 'name' => 'Old Name']);
        $this->assertNotEmpty($oldsection);

        $res4 = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'append', [[
                'sectionnum' => (int)$oldsection->section,
                'name' => 'Updated Name',
                'visible' => 1,
                'modules' => [],
            ]])
        );
        $this->assertTrue($res4['success']);

        // Verify the update.
        $updatedsection = $DB->get_record('course_sections', ['id' => $oldsection->id]);
        $this->assertSame('Updated Name', trim((string)$updatedsection->name));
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
        // The course_modules.section column stores the course_sections.id, not the section number.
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
     * Replace mode must re-synchronise the chapter set in place: kept chapters fire a
     * chapter_updated event, added chapters a chapter_created event, surplus chapters a
     * chapter_deleted event, while the course module id stays the same.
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

        // In-place sync: the two old chapters are updated (ids preserved), the third is
        // created, and nothing is deleted because the chapter set only grew.
        $deleted = [];
        $updatedevents = [];
        $createdevents = [];
        foreach ($events as $event) {
            if ($event instanceof \mod_book\event\chapter_deleted) {
                $deleted[] = (int) $event->objectid;
            } else if ($event instanceof \mod_book\event\chapter_updated) {
                $updatedevents[] = (int) $event->objectid;
            } else if ($event instanceof \mod_book\event\chapter_created) {
                $createdevents[] = (int) $event->objectid;
            }
        }
        $oldids = [];
        foreach ($oldchapters as $oldchapter) {
            $oldids[] = (int) $oldchapter->id;
        }
        sort($oldids);
        sort($updatedevents);
        $this->assertSame(
            $oldids,
            $updatedevents,
            'chapter_updated events must cover exactly the kept chapters.'
        );
        $this->assertSame([], $deleted, 'Growing the chapter set must not delete chapters.');
        $this->assertCount(1, $createdevents, 'The added chapter must fire a chapter_created event.');
    }


    /**
     * Create mode must fire a chapter_created event for every chapter of a freshly created book.
     */
    public function test_populate_course_book_create_fires_chapter_created_events(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $sink = $this->redirectEvents();
        $created = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [[
                    'modname' => 'book',
                    'name' => 'Create Events Book',
                    'intro' => '<p>Intro</p>',
                    'chapters' => [
                        ['title' => 'Ch1', 'content' => '<p>one</p>'],
                        ['title' => 'Ch2', 'content' => '<p>two</p>'],
                    ],
                ]],
            ]])
        );
        $events = $sink->get_events();
        $sink->close();

        $this->assertTrue($created['success']);
        $cmid = (int) $created['modules'][0]['cmid'];
        $bookid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $chapters = $DB->get_records('book_chapters', ['bookid' => $bookid], 'pagenum ASC');
        $this->assertCount(2, $chapters, 'The first run must create exactly two chapters.');

        $createdevents = [];
        foreach ($events as $event) {
            if ($event instanceof \mod_book\event\chapter_created) {
                $createdevents[] = (int) $event->objectid;
            }
        }
        $chapterids = [];
        foreach ($chapters as $chapter) {
            $chapterids[] = (int) $chapter->id;
        }
        sort($chapterids);
        sort($createdevents);
        $this->assertSame(
            $chapterids,
            $createdevents,
            'Each chapter inserted by add_book_chapters() must fire a chapter_created event.'
        );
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

    /**
     * A section number above MAX_SECTION_NUM (200) must be skipped with a
     * 'populatesectionnotfound' warning instead of creating empty sections.
     */
    public function test_populate_course_sectionnum_over_max_warns_and_skips(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 201,
                'modules' => [['modname' => 'page', 'name' => 'High Section Page', 'content' => '<p>Body</p>']],
            ]])
        );
        $this->assertTrue($result['success']);
        $this->assertSame(
            0,
            (int) $result['modulescreated'],
            'No module must be created for an out-of-range section number.'
        );
        $codes = array_column($result['warnings'], 'warningcode');
        $this->assertContains(
            'populatesectionnotfound',
            (array) $codes,
            'An out-of-range section number must emit populatesectionnotfound.'
        );
    }

    /**
     * Section number 0 (the general section) resolves and accepts modules without warnings.
     */
    public function test_populate_course_sectionnum_zero_resolves_general_section(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 0,
                'modules' => [['modname' => 'page', 'name' => 'General Page', 'content' => '<p>Body</p>']],
            ]])
        );
        $this->assertTrue($result['success']);
        $this->assertSame(
            1,
            (int) $result['modulescreated'],
            'A module must be created in the general section (number 0).'
        );
        $codes = array_column($result['warnings'], 'warningcode');
        $this->assertNotContains(
            'populatesectionnotfound',
            (array) $codes,
            'Section number 0 must not emit populatesectionnotfound.'
        );
    }

    /**
     * Test populate_course creates an assign module with grade, duedate and submission plugins.
     */
    public function test_populate_course_create_assign(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $duedate = 1893456000;

        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'append', [[
                'sectionnum' => 0,
                'modules' => [[
                    'modname' => 'assign',
                    'name' => 'Homework 1',
                    'intro' => '<p>Do it</p>',
                    'visible' => 1,
                    'idnumber' => 'ASSIGN-1',
                    'duedate' => $duedate,
                    'allowsubmissionsfromdate' => 0,
                    'grade' => 75.5,
                    'submissiontypes' => 'onlinetext,file',
                ]],
            ]])
        );
        $this->assertTrue($result['success']);
        $this->assertSame(1, (int) $result['modulescreated']);
        $this->assertSame('created', $result['modules'][0]['action']);

        $cmid = (int) $result['modules'][0]['cmid'];
        $instance = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $assign = $DB->get_record('assign', ['id' => $instance], '*', MUST_EXIST);
        // The assign.grade column is an integer, so 75.5 is rounded up to 76.
        $this->assertEqualsWithDelta(76.0, (float) $assign->grade, 0.001);
        $this->assertSame($duedate, (int) $assign->duedate);

        $plugins = $DB->get_fieldset_select(
            'assign_plugin_config',
            'plugin',
            'assignment = ? AND subtype = ? AND name = ? AND ' . $DB->sql_compare_text('value') . ' = ?',
            [(int) $instance, 'assignsubmission', 'enabled', '1']
        );
        $this->assertContains('onlinetext', $plugins, 'onlinetext submission plugin must be enabled.');
        $this->assertContains('file', $plugins, 'file submission plugin must be enabled.');
    }

    /**
     * Test populate_course updates an assign module matched by idnumber and keeps its cmid.
     */
    public function test_populate_course_update_assign_by_idnumber_keeps_cmid(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $created = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'assign',
                    'name' => 'HW Original',
                    'intro' => '<p>v1</p>',
                    'visible' => 1,
                    'idnumber' => 'ASSIGN-UP',
                    'grade' => 50.0,
                    'submissiontypes' => 'onlinetext',
                ]],
            ]])
        );
        $this->assertTrue($created['success']);
        $cmid = (int) $created['modules'][0]['cmid'];
        $instance = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);

        $updated = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'assign',
                    'name' => 'HW Renamed',
                    'intro' => '<p>v2</p>',
                    'visible' => 1,
                    'idnumber' => 'ASSIGN-UP',
                    'grade' => 80.0,
                    'submissiontypes' => 'file',
                ]],
            ]])
        );
        $this->assertTrue($updated['success']);
        $this->assertSame('updated', $updated['modules'][0]['action']);
        $this->assertSame($cmid, (int) $updated['modules'][0]['cmid'], 'The assign cmid must be preserved.');

        $assign = $DB->get_record('assign', ['id' => $instance], '*', MUST_EXIST);
        $this->assertSame('HW Renamed', $assign->name);
        $this->assertEqualsWithDelta(80.0, (float) $assign->grade, 0.001);
    }

    /**
     * Test populate_course falls back to (assign, name) matching and keeps the cmid.
     */
    public function test_populate_course_update_assign_by_name_keeps_cmid(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $created = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'assign',
                    'name' => 'HW By Name',
                    'intro' => '<p>v1</p>',
                    'visible' => 1,
                    'grade' => 40.0,
                    'submissiontypes' => 'onlinetext',
                ]],
            ]])
        );
        $this->assertTrue($created['success']);
        $cmid = (int) $created['modules'][0]['cmid'];

        $updated = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'assign',
                    'name' => 'HW By Name',
                    'intro' => '<p>v2</p>',
                    'visible' => 1,
                    'grade' => 60.0,
                    'submissiontypes' => 'onlinetext',
                ]],
            ]])
        );
        $this->assertTrue($updated['success']);
        $this->assertSame('updated', $updated['modules'][0]['action']);
        $this->assertSame($cmid, (int) $updated['modules'][0]['cmid'], 'The name-matched cmid must be preserved.');
    }

    /**
     * Test populate_course replace deletes managed modules of sections absent from the request.
     */
    public function test_populate_course_replace_deletes_modules_in_untouched_sections(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        // Seed the course: section 0 keeps a label, sections 1 and 2 carry managed modules.
        $seeded = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [
                ['sectionnum' => 0, 'modules' => [[
                    'modname' => 'label', 'name' => 'General', 'intro' => '<p>General</p>', 'visible' => 1,
                ]]],
                ['sectionnum' => 1, 'modules' => [[
                    'modname' => 'label', 'name' => 'A', 'intro' => '<p>Alpha</p>', 'visible' => 1,
                ]]],
                ['sectionnum' => 2, 'modules' => [[
                    'modname' => 'page', 'name' => 'B', 'content' => '<p>Beta</p>', 'visible' => 1,
                ]]],
            ])
        );
        $this->assertTrue($seeded['success']);
        $this->assertSame(3, (int) $seeded['sectionsprocessed']);

        $section0cmid = (int) $seeded['modules'][0]['cmid'];
        $section2cmid = (int) $seeded['modules'][2]['cmid'];

        // Second run carries only section 1: sections 0 and 2 are untouched by the request.
        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [
                ['sectionnum' => 1, 'modules' => [[
                    'modname' => 'label', 'name' => 'A', 'intro' => '<p>Alpha</p>', 'visible' => 1,
                ]]],
            ])
        );
        $this->assertTrue($result['success']);
        $this->assertSame(1, (int) $result['sectionsprocessed'], 'Only the requested section is processed.');

        // The page of the untouched section 2 was deleted by the replace cleanup.
        $this->assertFalse(
            $DB->record_exists('course_modules', ['id' => $section2cmid]),
            'The module of an untouched section must be deleted in replace mode.'
        );
        // The label of section 0 survives: section 0 is never a cleanup target.
        $this->assertTrue(
            $DB->record_exists('course_modules', ['id' => $section0cmid]),
            'Section 0 modules must survive the replace cleanup.'
        );
    }

    /**
     * Guard the direct book_chapters writes against schema drift on Moodle upgrades.
     *
     * book_helper inserts a fixed column set with $DB->insert_record(); this test fails if a
     * Moodle upgrade removes an inserted column or adds a NOT NULL column without a default.
     */
    #[\PHPUnit\Framework\Attributes\CoversNothing()]
    public function test_book_chapters_insert_columns_match_core_schema(): void {
        global $DB;
        $this->resetAfterTest(true);

        $columns = $DB->get_columns('book_chapters');
        $inserted = [
            'bookid', 'pagenum', 'subchapter', 'title', 'content', 'contentformat',
            'hidden', 'timecreated', 'timemodified', 'importsrc',
        ];
        foreach ($inserted as $column) {
            $this->assertArrayHasKey($column, $columns, "book_chapters must still have column '{$column}'.");
        }
        foreach ($columns as $name => $info) {
            if ($name === 'id' || !empty($info->primary_key) || in_array($name, $inserted, true)) {
                continue;
            }
            $this->assertTrue(
                empty($info->not_null) || !empty($info->has_default),
                "book_helper does not insert '{$name}' but book_chapters defines it as NOT NULL without a default."
            );
        }
    }

    /**
     * Issue #63: a changed section summary must be persisted and an empty summary must clear it.
     */
    public function test_populate_course_section_summary_updated_and_cleared(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $courseid = (int) $course->id;

        $sections = [[
            'sectionnum' => 1,
            'name' => 'Summary section',
            'summary' => '<p>Initial summary</p>',
            'visible' => 1,
            'modules' => [],
        ]];
        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );
        $this->assertTrue($result['success']);
        $sectionid = (int) $DB->get_field(
            'course_sections',
            'id',
            ['course' => $courseid, 'section' => 1],
            MUST_EXIST
        );
        $this->assertStringContainsString(
            'Initial summary',
            (string) $DB->get_field('course_sections', 'summary', ['id' => $sectionid])
        );

        // Change the summary only: no name/visibility change, yet it must be persisted.
        $sections[0]['summary'] = '<p>Updated summary</p>';
        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );
        $this->assertTrue($result['success']);
        $this->assertStringContainsString(
            'Updated summary',
            (string) $DB->get_field('course_sections', 'summary', ['id' => $sectionid]),
            'A changed section summary must be saved (#63).'
        );

        // An empty summary must clear the stored value.
        $sections[0]['summary'] = '';
        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );
        $this->assertTrue($result['success']);
        $this->assertSame(
            '',
            trim((string) $DB->get_field('course_sections', 'summary', ['id' => $sectionid])),
            'An empty section summary must clear the stored value (#63).'
        );
    }

    /**
     * Issue #64: omitting the section summary in append mode must keep the stored summary.
     */
    public function test_populate_course_append_preserves_summary_when_omitted(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $courseid = (int) $course->id;
        $sectionid = (int) $DB->get_field(
            'course_sections',
            'id',
            ['course' => $courseid, 'section' => 1],
            MUST_EXIST
        );
        $DB->set_field('course_sections', 'summary', '<p>Keep me</p>', ['id' => $sectionid]);

        // No 'summary' key in the payload (the upload_course_resource path sends none).
        $sections = [[
            'sectionnum' => 1,
            'modules' => [],
        ]];
        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'append', $sections)
        );
        $this->assertTrue($result['success']);
        $this->assertStringContainsString(
            'Keep me',
            (string) $DB->get_field('course_sections', 'summary', ['id' => $sectionid]),
            'An absent section summary must not clear the stored summary (#64).'
        );
    }

    /**
     * Issue #58: duplicate idnumbers inside one request payload keep the first module and skip later ones.
     */
    public function test_populate_course_duplicate_idnumber_in_payload_skipped(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $sections = [[
            'sectionnum' => 1,
            'modules' => [
                [
                    'modname' => 'page',
                    'name' => 'First Page',
                    'content' => '<p>First body</p>',
                    'idnumber' => 'DUP-1',
                    'visible' => 1,
                ],
                [
                    'modname' => 'page',
                    'name' => 'Second Page',
                    'content' => '<p>Second body</p>',
                    'idnumber' => 'DUP-1',
                    'visible' => 1,
                ],
                [
                    'modname' => 'page',
                    'name' => 'Third Page',
                    'content' => '<p>Third body</p>',
                    'idnumber' => 'DUP-2',
                    'visible' => 1,
                ],
            ],
        ]];
        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );
        $this->assertTrue($result['success']);
        $this->assertSame(
            2,
            (int) $result['modulescreated'],
            'The module with the duplicate idnumber must be skipped.'
        );
        $this->assertCount(2, $result['modules']);
        $this->assertSame('First Page', (string) $result['modules'][0]['name']);
        $this->assertSame('Third Page', (string) $result['modules'][1]['name']);

        $codes = array_column((array) $result['warnings'], 'warningcode');
        $this->assertSame(
            1,
            count(array_keys($codes, 'populateidnumberdup', true)),
            'The skipped duplicate must emit exactly one populateidnumberdup warning.'
        );

        // Only the two non-duplicate modules exist in the course module table.
        $idnumbers = $DB->get_fieldset_select('course_modules', 'idnumber', 'course = ?', [$courseid]);
        $this->assertSame(2, count($idnumbers));
    }

    /**
     * Guards the raw book_chapters writes in book_helper against core schema drift.
     *
     * Moodle 5.3 has no public API to add chapters, so book_helper writes book_chapters
     * directly. This test fails loudly if any column it relies on is renamed or removed.
     */
    public function test_book_chapters_schema_contract(): void {
        global $DB;

        $manager = $DB->get_manager();
        $this->assertTrue($manager->table_exists('book_chapters'), 'book_chapters table missing');
        $required = [
            'bookid', 'pagenum', 'subchapter', 'title', 'content',
            'contentformat', 'hidden', 'timecreated', 'timemodified', 'importsrc',
        ];
        foreach ($required as $column) {
            $this->assertTrue(
                $manager->field_exists('book_chapters', $column),
                "book_chapters.$column is missing: update populate\\book_helper."
            );
        }
    }

    /**
     * Task 1 regression: out-of-range visible values are clamped to 0/1 before
     * reaching set_coursemodule_visible().
     */
    public function test_populate_course_update_module_clamps_visible(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $sections = [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'page',
                'name' => 'Visible Clamp Page',
                'content' => '<p>Body</p>',
                'visible' => 1,
            ]],
        ]];
        $created = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );
        $this->assertTrue($created['success']);
        $cmid = (int) $created['modules'][0]['cmid'];
        $this->assertSame(
            1,
            (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST)
        );

        // Visible => 5 must be clamped to 1 and pass through set_coursemodule_visible().
        $sections[0]['modules'][0]['visible'] = 5;
        $upper = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );
        $this->assertTrue($upper['success']);
        $this->assertSame('updated', $upper['modules'][0]['action']);
        $this->assertSame($cmid, (int) $upper['modules'][0]['cmid']);
        $this->assertSame(
            1,
            (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST),
            'visible=5 must be clamped to 1 before being stored.'
        );

        // Visible => -1 must be clamped to 0.
        $sections[0]['modules'][0]['visible'] = -1;
        $lower = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections)
        );
        $this->assertTrue($lower['success']);
        $this->assertSame('updated', $lower['modules'][0]['action']);
        $this->assertSame($cmid, (int) $lower['modules'][0]['cmid']);
        $this->assertSame(
            0,
            (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST),
            'visible=-1 must be clamped to 0 before being stored.'
        );
    }
}
