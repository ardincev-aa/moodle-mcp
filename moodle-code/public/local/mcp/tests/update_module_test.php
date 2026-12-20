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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_mcp;

use context_module;
use core_external\external_api;
use core_external\tests\externallib_testcase;
use local_mcp\external\update_module;
use local_mcp\external\upload_draft_file;
use required_capability_exception;

defined('MOODLE_INTERNAL') || die();

/**
 * Integration tests for local_mcp: update_module web service.
 *
 * @package    local_mcp
 * @category   test
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(update_module::class)]
final class update_module_test extends externallib_testcase {
    /**
     * Create a course and return it.
     *
     * @return object The course object.
     */
    private function create_course(): object {
        return $this->getDataGenerator()->create_course();
    }

    /**
     * Create a module of the given type in the course and return its cmid.
     *
     * @param object $course The course object.
     * @param string $modtype The module type (page, book, url, resource, label).
     * @param array $params Additional module parameters.
     * @return int The course module id.
     */
    private function create_module(object $course, string $modtype, array $params = []): int {
        $module = $this->getDataGenerator()->create_module($modtype, array_merge([
            'course' => $course->id,
            'name' => 'Test ' . $modtype,
        ], $params));
        return (int) $module->cmid;
    }

    /**
     * Test updating a page module: name, intro, and content.
     */
    public function test_update_page(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'page', ['intro' => '<p>Old intro</p>', 'content' => '<p>Old content</p>']);

        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, 'New Page Name', '<p>New intro</p>', '<p>New content</p>')
        );

        $this->assertTrue($result['success']);
        $this->assertSame($cmid, $result['cmid']);
        $this->assertSame('updated', $result['action']);

        $pageid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);
        $page = $DB->get_record('page', ['id' => $pageid]);
        $this->assertSame('New Page Name', $page->name);
        $this->assertStringContainsString('New intro', $page->intro);
        $this->assertStringContainsString('New content', $page->content);
    }

    /**
     * Test updating a book module with chapter synchronization.
     */
    public function test_update_book_with_chapters(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'book');

        $chapters = [
            ['title' => 'Chapter 1', 'content' => '<p>Content 1</p>', 'subchapter' => 0],
            ['title' => 'Chapter 2', 'content' => '<p>Content 2</p>', 'subchapter' => 0],
        ];

        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, 'Updated Book', '', '', $chapters)
        );

        $this->assertTrue($result['success']);
        $this->assertSame($cmid, $result['cmid']);

        $bookid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);
        $bookchapters = $DB->get_records('book_chapters', ['bookid' => $bookid], 'pagenum ASC');
        $this->assertCount(2, $bookchapters, 'Expected 2 chapters to be synced. Result: ' . json_encode($result));
        $chapters = array_values($bookchapters);
        $this->assertSame('Chapter 1', $chapters[0]->title);
        $this->assertSame('Chapter 2', $chapters[1]->title);
    }

    /**
     * Test updating a url module with externalurl.
     */
    public function test_update_url(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'url', ['externalurl' => 'https://old.example.com']);

        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, 'Updated URL', '', '', [], 'https://new.example.com')
        );

        $this->assertTrue($result['success']);
        $this->assertSame($cmid, $result['cmid']);

        $urlid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);
        $url = $DB->get_record('url', ['id' => $urlid]);
        $this->assertSame('https://new.example.com', $url->externalurl);
    }

    /**
     * Test updating a resource module with a draft file.
     */
    public function test_update_resource_with_draft_file(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'resource');

        // Upload a draft file.
        $uploadresult = external_api::clean_returnvalue(
            upload_draft_file::execute_returns(),
            upload_draft_file::execute('test.txt', base64_encode('Test file content'), 0)
        );
        $this->assertTrue($uploadresult['success']);
        $draftitemid = (int) $uploadresult['draftitemid'];

        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, 'Updated Resource', '', '', [], '', $draftitemid, 1)
        );

        $this->assertTrue($result['success']);
        $this->assertSame($cmid, $result['cmid']);

        $resourceid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);
        $resource = $DB->get_record('resource', ['id' => $resourceid]);
        $this->assertSame(1, (int) $resource->display);
        // Files are stored in filestorage (mod_resource/content), not as a DB column.
        $context = context_module::instance($cmid);
        $files = get_file_storage()->get_area_files($context->id, 'mod_resource', 'content', 0, 'sortorder', false);
        $this->assertGreaterThan(0, count($files));
    }

    /**
     * Test updating a label module: content maps to intro.
     */
    public function test_update_label(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'label', ['intro' => '<p>Old label</p>']);

        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, 'Updated Label', '', '<p>New label content</p>')
        );

        $this->assertTrue($result['success']);
        $this->assertSame($cmid, $result['cmid']);

        $labelid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);
        $label = $DB->get_record('label', ['id' => $labelid]);
        $this->assertStringContainsString('New label content', $label->intro);
    }

    /**
     * Test that updating one module does not affect adjacent modules.
     */
    public function test_update_does_not_affect_adjacent_modules(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid1 = $this->create_module($course, 'page', ['name' => 'Module 1']);
        $cmid2 = $this->create_module($course, 'page', ['name' => 'Module 2']);
        $cmid3 = $this->create_module($course, 'page', ['name' => 'Module 3']);

        // Capture state before update.
        $before = [];
        foreach ([$cmid1, $cmid2, $cmid3] as $cmid) {
            $before[$cmid] = $DB->get_record('course_modules', ['id' => $cmid]);
        }

        // Update only the middle module.
        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid2, 'Updated Module 2')
        );
        $this->assertTrue($result['success']);

        // Verify adjacent modules are unchanged (sequence lives in course_sections, not course_modules).
        foreach ([$cmid1, $cmid3] as $cmid) {
            $after = $DB->get_record('course_modules', ['id' => $cmid]);
            $this->assertSame($before[$cmid]->instance, $after->instance);
            $this->assertSame($before[$cmid]->section, $after->section);
        }
    }

    /**
     * Test setting idnumber on a module with empty idnumber.
     */
    public function test_update_sets_idnumber(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'page');

        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, 'Page with ID', '', '', [], '', 0, 0, 'TEST-ID-123')
        );

        $this->assertTrue($result['success']);
        $this->assertSame('TEST-ID-123', $DB->get_field('course_modules', 'idnumber', ['id' => $cmid]));
    }

    /**
     * Test that update_module throws required_capability_exception without manageactivities capability.
     */
    public function test_update_requires_capability(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'page');

        // Create a user without manageactivities capability.
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        try {
            update_module::execute($cmid, 'Should Fail');
            $this->fail('Expected required_capability_exception was not thrown.');
        } catch (required_capability_exception $e) {
            $this->assertNotEmpty($e->getMessage(), 'Capability exception must carry a message.');
        }
    }

    /**
     * Test that updating a non-existent cmid returns success=false with updatemodnotfound warning.
     */
    public function test_update_nonexistent_cmid_fails(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute(99999)
        );

        $this->assertFalse($result['success']);
        $this->assertSame(0, $result['cmid']);
        $this->assertSame('', $result['action']);
        $this->assertNotEmpty($result['warnings']);
        $this->assertSame('updatemodnotfound', $result['warnings'][0]['warningcode']);
        $this->assertDebuggingCalled();
    }

    /**
     * Test that an omitted visible keeps the stored visibility and an explicit 0 hides the module (#57).
     */
    public function test_update_omitted_visible_keeps_current_state(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'page', ['name' => 'Visible Page']);

        $hidden = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, visible: 0)
        );
        $this->assertTrue($hidden['success']);
        $this->assertSame(0, (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid]));

        // A later call that omits visible (null) must not make the module visible again.
        $kept = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, idnumber: 'KEEP-VISIBLE-OMITTED')
        );
        $this->assertTrue($kept['success']);
        $this->assertSame(
            0,
            (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid]),
            'An omitted visible parameter must not change the stored visibility.'
        );
        $this->assertSame('KEEP-VISIBLE-OMITTED', $DB->get_field('course_modules', 'idnumber', ['id' => $cmid]));
        $pageid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);
        $this->assertSame(
            'Visible Page',
            (string) $DB->get_field('page', 'name', ['id' => $pageid]),
            'An omitted name must keep the stored activity name.'
        );
    }

    /**
     * Test that null intro keeps the stored intro while an explicit empty string clears it (#61).
     */
    public function test_update_null_intro_keeps_and_empty_intro_clears(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'page', ['intro' => '<p>Original intro</p>']);
        $pageid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);

        // Intro omitted (null), content provided: the stored intro must survive.
        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, content: '<p>Fresh content</p>')
        );
        $this->assertTrue($result['success']);
        $page = $DB->get_record('page', ['id' => $pageid], '*', MUST_EXIST);
        $this->assertStringContainsString('Original intro', (string) $page->intro);
        $this->assertStringContainsString('Fresh content', (string) $page->content);

        // Intro explicitly set to an empty string: the stored intro must be cleared.
        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, intro: '')
        );
        $this->assertTrue($result['success']);
        $this->assertSame(
            '',
            trim((string) $DB->get_field('page', 'intro', ['id' => $pageid])),
            'An explicit empty intro must clear the stored intro.'
        );
    }

    /**
     * Test that a page updated by name and visible only keeps its stored content and intro (#61).
     */
    public function test_update_page_preserves_content_and_intro_when_omitted(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'page', [
            'name' => 'Original Page',
            'intro' => '<p>Original intro</p>',
            'content' => '<p>Original content</p>',
        ]);
        $pageid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);

        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, name: 'Renamed Page', visible: 1)
        );
        $this->assertTrue($result['success']);

        $page = $DB->get_record('page', ['id' => $pageid], '*', MUST_EXIST);
        $this->assertSame('Renamed Page', $page->name);
        $this->assertStringContainsString('Original intro', (string) $page->intro);
        $this->assertStringContainsString('Original content', (string) $page->content);
    }

    /**
     * Test that a url updated without externalurl keeps the stored URL (#61).
     */
    public function test_update_url_preserves_externalurl_when_omitted(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'url', ['externalurl' => 'https://stored.example.com']);
        $urlid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);

        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, 'Renamed URL', '', '', [], null, 0, null, '', null)
        );
        $this->assertTrue($result['success']);

        $this->assertSame(
            'https://stored.example.com',
            (string) $DB->get_field('url', 'externalurl', ['id' => $urlid]),
            'An omitted externalurl must keep the stored URL.'
        );
    }

    /**
     * Test that explicit content, intro and externalurl are applied on update (#61).
     */
    public function test_update_explicit_content_intro_and_externalurl(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $pagecmid = $this->create_module($course, 'page', [
            'intro' => '<p>Old intro</p>',
            'content' => '<p>Old content</p>',
        ]);
        $urlcmid = $this->create_module($course, 'url', ['externalurl' => 'https://old.example.com']);

        $pageresult = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($pagecmid, intro: '<p>New intro</p>', content: '<p>New content</p>')
        );
        $this->assertTrue($pageresult['success']);
        $pageid = (int) $DB->get_field('course_modules', 'instance', ['id' => $pagecmid]);
        $page = $DB->get_record('page', ['id' => $pageid], '*', MUST_EXIST);
        $this->assertStringContainsString('New intro', (string) $page->intro);
        $this->assertStringContainsString('New content', (string) $page->content);

        $urlresult = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($urlcmid, externalurl: 'https://new.example.com')
        );
        $this->assertTrue($urlresult['success']);
        $urlid = (int) $DB->get_field('course_modules', 'instance', ['id' => $urlcmid]);
        $this->assertSame(
            'https://new.example.com',
            (string) $DB->get_field('url', 'externalurl', ['id' => $urlid])
        );
    }

    /**
     * Test that an omitted content and intro keep the stored page values (absent = keep).
     */
    public function test_update_page_absent_content_and_intro_keep_stored_values(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'page', [
            'intro' => '<p>Stored intro</p>',
            'content' => '<p>Stored content</p>',
        ]);
        $pageid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);

        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, visible: 1)
        );
        $this->assertTrue($result['success']);

        $page = $DB->get_record('page', ['id' => $pageid], '*', MUST_EXIST);
        $this->assertStringContainsString('Stored intro', (string) $page->intro);
        $this->assertStringContainsString('Stored content', (string) $page->content);
    }

    /**
     * Test that an explicit null content and intro keep the stored page values (null = keep).
     */
    public function test_update_page_null_content_and_intro_keep_stored_values(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'page', [
            'intro' => '<p>Stored intro</p>',
            'content' => '<p>Stored content</p>',
        ]);
        $pageid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);

        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, intro: null, content: null)
        );
        $this->assertTrue($result['success']);

        $page = $DB->get_record('page', ['id' => $pageid], '*', MUST_EXIST);
        $this->assertStringContainsString('Stored intro', (string) $page->intro);
        $this->assertStringContainsString('Stored content', (string) $page->content);
    }

    /**
     * Test that an explicit empty string clears both content and intro of a page ('' = clear).
     */
    public function test_update_page_empty_string_content_and_intro_clear_stored_values(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'page', [
            'intro' => '<p>Stored intro</p>',
            'content' => '<p>Stored content</p>',
        ]);
        $pageid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);

        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, intro: '', content: '')
        );
        $this->assertTrue($result['success']);

        $page = $DB->get_record('page', ['id' => $pageid], '*', MUST_EXIST);
        $this->assertSame('', trim((string) $page->intro), 'An explicit empty intro must clear the stored intro.');
        $this->assertSame('', trim((string) $page->content), 'An explicit empty content must clear the stored content.');
    }

    /**
     * Updating a book must keep chapter ids, chapter files and @@PLUGINFILE@@ markup (#69 step 5).
     */
    public function test_update_book_preserves_chapter_files_and_pluginfile(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'book');
        $bookid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);

        $first = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, 'Book', '', '', [
                ['title' => 'Chapter 1', 'content' => '<p><img src="@@PLUGINFILE@@/pic.png" alt="P"></p>', 'subchapter' => 0],
                ['title' => 'Chapter 2', 'content' => '<p>Second</p>', 'subchapter' => 0],
            ])
        );
        $this->assertTrue($first['success']);

        $rowsbefore = array_values($DB->get_records('book_chapters', ['bookid' => $bookid], 'pagenum ASC'));
        $this->assertCount(2, $rowsbefore);
        $chapterid1 = (int) $rowsbefore[0]->id;
        $chapterid2 = (int) $rowsbefore[1]->id;

        // Chapter files live in mod_book/chapter/<chapterid> (itemid = chapter id).
        $context = context_module::instance($cmid);
        $fs = get_file_storage();
        $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_book',
            'filearea' => 'chapter',
            'itemid' => $chapterid1,
            'filepath' => '/',
            'filename' => 'pic.png',
        ], 'PICTURE');

        $updated = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, 'Book', '', '', [
                ['title' => 'Chapter 1 edited',
                    'content' => '<p><img src="@@PLUGINFILE@@/pic.png" alt="P">Edited</p>', 'subchapter' => 0],
                ['title' => 'Chapter 2 edited', 'content' => '<p>Second edited</p>', 'subchapter' => 0],
                ['title' => 'Chapter 3', 'content' => '<p>Third</p>', 'subchapter' => 1],
            ])
        );
        $this->assertTrue($updated['success']);

        $rowsafter = array_values($DB->get_records('book_chapters', ['bookid' => $bookid], 'pagenum ASC'));
        $this->assertCount(3, $rowsafter);
        $this->assertSame($chapterid1, (int) $rowsafter[0]->id, 'Existing chapter id must be preserved.');
        $this->assertSame($chapterid2, (int) $rowsafter[1]->id, 'Existing chapter id must be preserved.');
        $this->assertSame('Chapter 1 edited', $rowsafter[0]->title);
        $this->assertStringContainsString('@@PLUGINFILE@@/pic.png', (string) $rowsafter[0]->content);

        $file = $fs->get_file($context->id, 'mod_book', 'chapter', $chapterid1, '/', 'pic.png');
        $this->assertNotFalse($file, 'Chapter file must survive an update.');
    }

    /**
     * Surplus chapters are deleted together with their own files, kept files survive (#69 step 5).
     */
    public function test_update_book_deletes_surplus_chapter_files_only(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'book');
        $bookid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);

        external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, 'Book', '', '', [
                ['title' => 'One', 'content' => '<p>One</p>', 'subchapter' => 0],
                ['title' => 'Two', 'content' => '<p>Two</p>', 'subchapter' => 0],
            ])
        );
        $rows = array_values($DB->get_records('book_chapters', ['bookid' => $bookid], 'pagenum ASC'));
        $this->assertCount(2, $rows);
        $keepid = (int) $rows[0]->id;
        $dropid = (int) $rows[1]->id;

        $context = context_module::instance($cmid);
        $fs = get_file_storage();
        foreach (['keep.png' => $keepid, 'drop.png' => $dropid] as $filename => $itemid) {
            $fs->create_file_from_string([
                'contextid' => $context->id,
                'component' => 'mod_book',
                'filearea' => 'chapter',
                'itemid' => $itemid,
                'filepath' => '/',
                'filename' => $filename,
            ], 'DATA-' . $filename);
        }

        $shrunk = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, 'Book', '', '', [
                ['title' => 'One', 'content' => '<p>One</p>', 'subchapter' => 0],
            ])
        );
        $this->assertTrue($shrunk['success']);

        $rowsafter = array_values($DB->get_records('book_chapters', ['bookid' => $bookid], 'pagenum ASC'));
        $this->assertCount(1, $rowsafter);
        $this->assertSame($keepid, (int) $rowsafter[0]->id);
        $this->assertNotFalse(
            $fs->get_file($context->id, 'mod_book', 'chapter', $keepid, '/', 'keep.png'),
            'File of a kept chapter must survive.'
        );
        $this->assertFalse(
            $fs->get_file($context->id, 'mod_book', 'chapter', $dropid, '/', 'drop.png'),
            'File of a deleted chapter must be removed.'
        );
    }

    /**
     * Updating a page must not delete its mod_page content/intro files (#69 step 5).
     */
    public function test_update_page_preserves_module_files(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->create_course();
        $cmid = $this->create_module($course, 'page', [
            'intro' => '<p>Intro</p>',
            'content' => '<p><img src="@@PLUGINFILE@@/page.png" alt="P"></p>',
        ]);

        $context = context_module::instance($cmid);
        $fs = get_file_storage();
        $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_page',
            'filearea' => 'content',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'page.png',
        ], 'PAGE');
        $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_page',
            'filearea' => 'intro',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'intro.png',
        ], 'INTRO');

        $result = external_api::clean_returnvalue(
            update_module::execute_returns(),
            update_module::execute($cmid, content: '<p>Updated <img src="@@PLUGINFILE@@/page.png" alt="P"></p>')
        );
        $this->assertTrue($result['success']);

        $this->assertNotFalse(
            $fs->get_file($context->id, 'mod_page', 'content', 0, '/', 'page.png'),
            'mod_page content file must not be touched by update_module().'
        );
        $this->assertNotFalse(
            $fs->get_file($context->id, 'mod_page', 'intro', 0, '/', 'intro.png'),
            'mod_page intro file must not be touched by update_module().'
        );
    }
}
