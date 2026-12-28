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

use context_coursecat;
use core_external\external_api;
use core_external\tests\externallib_testcase;
use local_mcp\external\delete_empty_sections;
use local_mcp\external\ensure_course;
use local_mcp\external\find_courses;
use local_mcp\external\find_or_create_category;
use local_mcp\external\get_course_structure;
use local_mcp\external\get_module_content;
use local_mcp\external\populate_course;
use local_mcp\external\upload_draft_file;

defined('MOODLE_INTERNAL') || die();

/**
 * Integration tests for local_mcp: course query and maintenance web services.
 *
 * @package    local_mcp
 * @category   test
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(delete_empty_sections::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(ensure_course::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(find_courses::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(get_course_structure::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(upload_draft_file::class)]
final class course_query_test extends externallib_testcase {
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
     * Test get_course_structure returns a module name containing '&' unescaped
     * (W4/W6: no double format_string encoding of cm_info::get_formatted_name()).
     */
    public function test_get_course_structure_module_name_ampersand(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;

        $page = $this->getDataGenerator()->create_module(
            'page',
            [
                'course' => $courseid,
                'name' => 'A & B',
                'content' => '<p>Page text</p>',
                'contentformat' => FORMAT_HTML,
            ]
        );

        $res = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute($courseid)
        );
        $this->assertTrue($res['success']);

        $found = $this->find_structured_module($res, (int) $page->cmid);
        $this->assertNotNull($found, 'The page module must be listed in the structure.');
        $this->assertSame(
            'A & B',
            $found['name'],
            'Ampersand must not be double-encoded (&amp;/&amp;amp;).'
        );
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
     * Test ensure_course rethrows when the caller may update a course but lacks
     * moodle/course:changecategory: the capability exception escapes as
     * \required_capability_exception instead of a courseaccessdenied warning.
     */
    public function test_ensure_course_required_capability_rethrows(): void {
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
        // The capability exception must rethrow, not be swallowed as an access-denied warning.

        $this->expectException(\required_capability_exception::class);
        ensure_course::execute(
            (string) $course->shortname,
            'MCP Locked Renamed',
            (int) $targetcat['categoryid'],
            '',
            1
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

        // A limit of 0 must be clamped up to the lower bound of 1: at least two courses
        // exist, so a returned count of exactly 1 proves the clamp.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('', 0, 0, 0)
        );
        $this->assertTrue($result['success']);
        $this->assertCount(1, $result['courses'], 'A limit of 0 must be clamped to the minimum of 1.');

        // A limit above the maximum is clamped down; every non-site course still fits under 200.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('', 0, 0, 999)
        );
        $this->assertTrue($result['success']);
        $this->assertCount(
            min(200, $expected),
            $result['courses'],
            'A limit of 999 must be clamped to the maximum and return every non-site course.'
        );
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
     * A teacher holding moodle/course:viewhiddencourses on a category context must see
     * hidden courses of that category (the capability is inherited below the category),
     * while hidden courses of categories without the capability stay invisible.
     */
    public function test_find_courses_category_capability_reveals_hidden_courses(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $category = $generator->create_category(['name' => 'FC Staff Category']);
        $othercategory = $generator->create_category(['name' => 'FC Other Category']);
        $hiddenhere = $generator->create_course([
            'shortname' => 'FCStaffHidden',
            'fullname' => 'Hidden Course In Staff Category',
            'category' => (int) $category->id,
            'visible' => 0,
        ]);
        $hiddenelsewhere = $generator->create_course([
            'shortname' => 'FCOtherHidden',
            'fullname' => 'Hidden Course In Other Category',
            'category' => (int) $othercategory->id,
            'visible' => 0,
        ]);

        $teacher = $generator->create_user();
        $roleid = $generator->create_role();
        $categorycontext = context_coursecat::instance((int) $category->id);
        assign_capability('moodle/course:viewhiddencourses', CAP_ALLOW, $roleid, $categorycontext->id);
        role_assign($roleid, $teacher->id, $categorycontext->id);
        $this->setUser($teacher);

        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('FC')
        );
        $this->assertTrue($result['success']);
        $ids = array_column($result['courses'], 'id');
        $this->assertContains(
            (int) $hiddenhere->id,
            $ids,
            'A category-level moodle/course:viewhiddencourses grant must reveal its hidden courses.'
        );
        $this->assertNotContains(
            (int) $hiddenelsewhere->id,
            $ids,
            'Hidden courses of categories without the capability must stay invisible.'
        );
    }


    /**
     * Courses of a hidden category must not leak to a plain user, while an administrator
     * (who may view hidden categories) still receives them.
     */
    public function test_find_courses_hidden_category_is_filtered(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $hiddencategory = $generator->create_category([
            'name' => 'FC Hidden Category',
            'visible' => 0,
        ]);
        $coursecategory = $generator->create_course([
            'shortname' => 'FCHiddenCategoryCourse',
            'fullname' => 'Visible Course In Hidden Category',
            'category' => (int) $hiddencategory->id,
        ]);

        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('FCHiddenCategoryCourse')
        );
        $this->assertTrue($result['success']);
        $this->assertContains((int) $coursecategory->id, array_column($result['courses'], 'id'));

        $user = $generator->create_user();
        $this->setUser($user);
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('FCHiddenCategoryCourse')
        );
        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['total']);
        $this->assertNotContains((int) $coursecategory->id, array_column($result['courses'], 'id'));
    }


    /**
     * find_courses::execute() must support pagination: offset skips rows, limit caps
     * the page, total reports the full match count and has_more tells whether more
     * rows exist beyond the returned page.
     */
    public function test_find_courses_pagination_offset_and_total(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        global $DB;

        $expected = (int) $DB->count_records('course') - 1;
        for ($i = 1; $i <= 6; $i++) {
            $this->getDataGenerator()->create_course([
                'shortname' => 'FCPage' . $i,
                'fullname' => 'Pagination Test Course ' . $i,
            ]);
            $expected++;
        }

        // Page 2 (offset=1, limit=2): exactly 2 courses on the page, total is all matches, has_more = true.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('', 0, 1, 2)
        );
        $this->assertTrue($result['success']);
        $this->assertCount(2, $result['courses']);
        $this->assertSame($expected, $result['total']);
        $this->assertIsInt($result['total']);
        $this->assertIsBool($result['has_more']);
        $this->assertTrue($result['has_more']);

        // Offset 1000 beyond matches: empty page, has_more = false.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('', 0, 1000, 5)
        );
        $this->assertTrue($result['success']);
        $this->assertCount(0, $result['courses']);
        $this->assertSame($expected, $result['total']);
        $this->assertFalse($result['has_more']);
    }


    /**
     * find_courses::execute() must account hidden courses in total for administrators
     * but exclude them for users without moodle/course:viewhiddencourses.
     */
    public function test_find_courses_total_excludes_hidden_for_student(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        global $DB;
        $generator = $this->getDataGenerator();

        $generator->create_course([
            'shortname' => 'FCTotalVisible',
            'fullname' => 'Visible Total Course',
        ]);
        $hidden = $generator->create_course([
            'shortname' => 'FCTotalHidden',
            'fullname' => 'Hidden Total Course',
            'visible' => 0,
        ]);

        // Administrator sees all courses, including hidden.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('')
        );
        $this->assertTrue($result['success']);
        $admintotal = (int) $DB->count_records('course') - 1;
        $this->assertSame($admintotal, $result['total']);
        $this->assertIsInt($result['total']);
        $this->assertIsBool($result['has_more']);

        // Regular user does not see hidden course: total is one less.
        $user = $generator->create_user();
        $this->setUser($user);
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('')
        );
        $this->assertTrue($result['success']);
        $this->assertSame($admintotal - 1, $result['total']);
        $this->assertIsInt($result['total']);
        $this->assertIsBool($result['has_more']);
    }


    /**
     * find_courses::execute() must escape LIKE wildcards in the search pattern so
     * literal '%' and '_' are matched as characters, not as SQL wildcards.
     */
    public function test_find_courses_like_escapes_wildcards(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $generator->create_course([
            'shortname' => 'FC%Literal',
            'fullname' => 'Percent FC_Literal',
        ]);

        // Literal % in pattern: finds course by shortname.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('FC%L')
        );
        $this->assertTrue($result['success']);
        $this->assertCount(1, $result['courses']);
        $this->assertSame('FC%Literal', $result['courses'][0]['shortname']);

        // Literal _ in pattern: finds course by fullname.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('FC_L')
        );
        $this->assertTrue($result['success']);
        $this->assertCount(1, $result['courses']);
        $this->assertSame('FC%Literal', $result['courses'][0]['shortname']);

        // Lone % must not cause an error.
        $result = external_api::clean_returnvalue(
            find_courses::execute_returns(),
            find_courses::execute('%')
        );
        $this->assertTrue($result['success']);
        $this->assertIsInt($result['total']);
        $this->assertIsBool($result['has_more']);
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
     * Test ensure_course rejects a non-existent category id with the 'coursecategoryinvalid' code.
     */
    public function test_ensure_course_invalid_categoryid_fails(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $result = external_api::clean_returnvalue(
            ensure_course::execute_returns(),
            ensure_course::execute('mcpbadcategory', 'MCP Bad Category', 999999)
        );
        $this->assertFalse((bool) $result['success']);
        $this->assertSame(0, (int) $result['courseid']);
        $this->assertSame('coursecategoryinvalid', $result['warnings'][0]['warningcode']);
    }

    /**
     * Task 2 regression: get_course_structure applies the mod/book:read capability gate.
     */
    public function test_get_course_structure_book_requires_read_capability(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $book = $this->getDataGenerator()->create_module('book', [
            'course' => $course->id,
            'name' => 'B1',
        ]);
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
            get_course_structure::execute_returns(),
            get_course_structure::execute((int) $course->id)
        );
        $this->assertTrue($denied['success']);
        $this->assertNull(
            $this->find_structured_module($denied, (int) $book->cmid),
            'A user without mod/book:read must not see a book in the structure.'
        );

        $this->setUser($reader);
        $allowed = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute((int) $course->id)
        );
        $this->assertTrue($allowed['success']);
        $this->assertNotNull(
            $this->find_structured_module($allowed, (int) $book->cmid),
            'A user with mod/book:read must see the book in the structure.'
        );
    }

    /**
     * Unenrolled users without moodle/course:view cannot read the course structure.
     */
    public function test_get_course_structure_accessdenied_for_unenrolled_user(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $this->create_page_module($course);

        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $res = external_api::clean_returnvalue(
            get_course_structure::execute_returns(),
            get_course_structure::execute((int) $course->id)
        );
        $this->assertFalse((bool) $res['success']);
        $this->assertSame('structureerroraccessdenied', $res['warnings'][0]['warningcode']);
    }
}
