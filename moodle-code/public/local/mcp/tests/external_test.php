<?php
// This file is part of Moodle - http://moodle.org/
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
use local_mcp\external\create_quiz;
use local_mcp\external\import_xml;
use local_mcp\external\populate\course_populator;
use local_mcp\external\populate\label_text;
use local_mcp\external\populate\population_plan;
use local_mcp\external\populate\quiz_plan;
use local_mcp\external\populate_course;

defined('MOODLE_INTERNAL') || die();

/**
 * Unit tests for populate helpers (label text resolution and related pure logic).
 *
 * @package    local_mcp
 * @category   test
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(label_text::class)]
final class external_test extends \advanced_testcase {
    /**
     * Non-empty content wins over legacy intro and stored text.
     *
     * @covers \local_mcp\external\populate\label_text::resolve
     */
    public function test_label_text_resolve_prefers_content(): void {
        $text = label_text::resolve(
            ['content' => '<p>Canonical</p>', 'intro' => '<p>Legacy</p>'],
            '<p>Stored</p>'
        );
        $this->assertSame('<p>Canonical</p>', $text);
    }

    /**
     * Legacy intro is used when canonical content is empty.
     *
     * @covers \local_mcp\external\populate\label_text::resolve
     */
    public function test_label_text_resolve_legacy_intro_when_content_empty(): void {
        $text = label_text::resolve(
            ['content' => '', 'intro' => '<p>Legacy</p>'],
            '<p>Stored</p>'
        );
        $this->assertSame('<p>Legacy</p>', $text);
    }

    /**
     * Omitted content and intro keep the stored label text on update.
     *
     * @covers \local_mcp\external\populate\label_text::resolve
     */
    public function test_label_text_resolve_keeps_current_when_fields_omitted(): void {
        $text = label_text::resolve(['name' => 'Ignored'], '<p>Stored</p>');
        $this->assertSame('<p>Stored</p>', $text);
    }

    /**
     * WS default empty strings must not clear stored label text.
     *
     * @covers \local_mcp\external\populate\label_text::resolve
     */
    public function test_label_text_resolve_ws_defaults_do_not_clear_stored(): void {
        $text = label_text::resolve(
            ['content' => '', 'intro' => ''],
            '<p>Stored</p>'
        );
        $this->assertSame('<p>Stored</p>', $text);
    }

    /**
     * A single explicit empty content field clears the label.
     *
     * @covers \local_mcp\external\populate\label_text::resolve
     */
    public function test_label_text_resolve_explicit_clear_via_content(): void {
        $text = label_text::resolve(
            ['content' => ''],
            '<p>Stored</p>'
        );
        $this->assertSame('', $text);
    }

    /**
     * New labels without text fall back to the module name.
     *
     * @covers \local_mcp\external\populate\label_text::resolve
     */
    public function test_label_text_resolve_new_label_uses_name(): void {
        $text = label_text::resolve(
            ['name' => 'Heading', 'content' => '', 'intro' => ''],
            null
        );
        $this->assertSame('Heading', $text);
    }

    /**
     * Three legacy intro-only replace runs keep text, neighbour cmid and label cmid.
     */
    public function test_populate_course_label_legacy_intro_three_replaces_same_cmid(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $intro = '<p>Клиентский текст</p>';

        $sections = static function () use ($intro): array {
            return [[
                'sectionnum' => 1,
                'modules' => [
                    [
                        'modname' => 'page',
                        'name' => 'Сосед',
                        'content' => '<p>Не трогать</p>',
                        'visible' => 1,
                    ],
                    [
                        'modname' => 'label',
                        'name' => 'Метка',
                        'intro' => $intro,
                        'visible' => 1,
                    ],
                ],
            ]];
        };

        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $sections())
        );
        $this->assertTrue($first['success']);
        $pagecmid = (int) $first['modules'][0]['cmid'];
        $labelcmid = (int) $first['modules'][1]['cmid'];

        foreach ([2, 3] as $run) {
            unset($run);
            $result = external_api::clean_returnvalue(
                populate_course::execute_returns(),
                populate_course::execute($courseid, 'replace', $sections())
            );
            $this->assertTrue($result['success']);
            $this->assertSame('updated', $result['modules'][0]['action']);
            $this->assertSame($pagecmid, (int) $result['modules'][0]['cmid']);
            $this->assertSame('updated', $result['modules'][1]['action']);
            $this->assertSame($labelcmid, (int) $result['modules'][1]['cmid']);
        }

        $storedintro = (string) $DB->get_field('label', 'intro', [
            'id' => (int) $DB->get_field('course_modules', 'instance', ['id' => $labelcmid], MUST_EXIST),
        ], MUST_EXIST);
        $this->assertSame($intro, $storedintro);
    }

    /**
     * label_match_key uses resolved text; idnumber match keeps cmid across replace.
     */
    public function test_populate_course_label_idnumber_and_skipped_text(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $text = '<p>Idnumber body</p>';

        $seed = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'label',
                    'name' => 'L',
                    'intro' => $text,
                    'idnumber' => 'LBL-ID',
                    'visible' => 1,
                ]],
            ]])
        );
        $this->assertTrue($seed['success']);
        $cmid = (int) $seed['modules'][0]['cmid'];

        $repeat = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'label',
                    'name' => 'L',
                    'idnumber' => 'LBL-ID',
                    'visible' => 1,
                ]],
            ]])
        );
        $this->assertTrue($repeat['success']);
        $this->assertSame($cmid, (int) $repeat['modules'][0]['cmid']);

        $storedintro = (string) $DB->get_field('label', 'intro', [
            'id' => (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST),
        ], MUST_EXIST);
        $this->assertSame($text, $storedintro);
    }

    /**
     * population_plan::collect matches legacy idnumber helpers.
     */
    public function test_population_plan_collect_matches_legacy(): void {
        $warnings = [];
        $sections = [
            [
                'sectionnum' => 1,
                'modules' => [
                    ['modname' => 'page', 'name' => 'A', 'idnumber' => 'ID-A'],
                    ['modname' => 'page', 'name' => 'B', 'idnumber' => 'ID-A'],
                ],
            ],
            [
                'sectionnum' => 2,
                'modules' => [
                    ['modname' => 'page', 'name' => 'C', 'idnumber' => 'ID-C'],
                ],
            ],
        ];
        $legacyclaimed = course_populator::collect_claimed_idnumbers($sections);
        $legacywarnings = [];
        $legacydup = course_populator::collect_duplicate_idnumber_positions($sections, $legacywarnings);

        $collected = population_plan::collect($sections, $warnings);
        $this->assertSame($legacyclaimed, $collected['claimedidnumbers']);
        $this->assertSame($legacydup, $collected['duplicateidnumberpositions']);
        $this->assertSame($legacywarnings, $warnings);
    }

    /**
     * quiz_plan::check_count mirrors the shrink gate semantics.
     */
    public function test_quiz_plan_check_count_shrink_gate(): void {
        quiz_plan::check_count(5, [1, 2, 3, 4, 5], false);
        quiz_plan::check_count(5, [1, 2, 3], true);
        try {
            quiz_plan::check_count(5, [1, 2, 3], false);
            $this->fail('Shrinking without allow_shrink must raise quizshrinkblocked.');
        } catch (\moodle_exception $e) {
            $this->assertSame('quizshrinkblocked', $e->errorcode);
        }
        quiz_plan::check_count(3, [], false);
    }

    /**
     * create_quiz passes visible=0 through to the course module record.
     */
    public function test_create_quiz_hidden_on_create(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $result = external_api::clean_returnvalue(
            create_quiz::execute_returns(),
            create_quiz::execute((int) $course->id, 'Hidden quiz', '', 0, [], 10.0, 0)
        );
        $this->assertTrue($result['success']);
        $visible = (int) $DB->get_field('course_modules', 'visible', ['id' => (int) $result['cmid']], MUST_EXIST);
        $this->assertSame(0, $visible);
    }

    /**
     * Populate replace toggles quiz cm.visible 0 → 1 → 0 without recreating the cmid.
     */
    public function test_populate_course_quiz_visible_toggle_preserves_cmid(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<quiz>
  <question type="multichoice">
    <name><text>Q1</text></name>
    <questiontext format="html"><text><![CDATA[<p>?</p>]]></text></questiontext>
    <defaultgrade>1</defaultgrade>
    <single>true</single>
    <answer fraction="100"><text>1</text></answer>
    <answer fraction="0"><text>0</text></answer>
  </question>
</quiz>
XML;
        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $xml)
        );
        $qid = (int) $importres['questionids'][0];

        $build = static function (int $visible) use ($qid): array {
            return [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Vis quiz',
                    'questionids' => [$qid],
                    'maxgrade' => 10.0,
                    'visible' => $visible,
                ]],
            ]];
        };

        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $build(0))
        );
        $this->assertTrue($first['success']);
        $cmid = (int) $first['modules'][0]['cmid'];
        $this->assertSame(0, (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST));

        foreach ([1, 0] as $vis) {
            $next = external_api::clean_returnvalue(
                populate_course::execute_returns(),
                populate_course::execute($courseid, 'replace', $build($vis))
            );
            $this->assertTrue($next['success']);
            $this->assertSame($cmid, (int) $next['modules'][0]['cmid']);
            $this->assertSame($vis, (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST));
        }
    }
}
