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
     * Two importable multichoice questions for quiz structure tests.
     *
     * @return string Moodle quiz XML.
     */
    private function sample_two_questions_xml(): string {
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
     * Three importable multichoice questions for same-length swap tests.
     *
     * @return string Moodle quiz XML.
     */
    private function sample_three_questions_xml(): string {
        $two = $this->sample_two_questions_xml();
        $extra = <<<'XML'
  <question type="multichoice">
    <name><text>PHPUnit Question 3</text></name>
    <questiontext format="html"><text><![CDATA[<p>3?</p>]]></text></questiontext>
    <defaultgrade>1.0000000</defaultgrade>
    <single>true</single>
    <answer fraction="100" format="html"><text><![CDATA[<p>3</p>]]></text></answer>
    <answer fraction="0" format="html"><text><![CDATA[<p>4</p>]]></text></answer>
  </question>
XML;
        return str_replace('</quiz>', $extra . "\n</quiz>", $two);
    }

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
            ['content' => null, 'intro' => null],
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
            ['name' => 'Heading', 'content' => null, 'intro' => null],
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

    /**
     * Duplicate explicit section numbers fail before mutation.
     */
    public function test_population_plan_rejects_duplicate_section_numbers(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $result = populate_course::execute((int) $course->id, 'replace', [
            ['sectionnum' => 1, 'modules' => [['modname' => 'page', 'name' => 'A', 'content' => '<p>a</p>']]],
            ['sectionnum' => 1, 'modules' => [['modname' => 'page', 'name' => 'B', 'content' => '<p>b</p>']]],
        ]);
        $this->assertFalse($result['success']);
        $this->assertSame('populatedupsection', $result['warnings'][0]['warningcode']);
        $this->assertSame(0, (int) $DB->count_records('course_modules', [
            'course' => (int) $course->id,
            'deletioninprogress' => 0,
        ]));
    }

    /**
     * A shrinking quiz in the same request must not leave a newly created neighbour page.
     */
    public function test_populate_course_late_quiz_shrink_does_not_keep_new_page(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $xml = $this->sample_two_questions_xml();
        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $xml)
        );
        $qids = array_map('intval', (array) $importres['questionids']);
        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Q',
                    'questionids' => $qids,
                    'visible' => 1,
                ]],
            ]])
        );
        $this->assertTrue($first['success']);
        $quizcmid = (int) $first['modules'][0]['cmid'];
        $pagesbefore = (int) $DB->count_records('page');

        try {
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [
                    ['modname' => 'page', 'name' => 'Neighbour', 'content' => '<p>n</p>', 'visible' => 1],
                    [
                        'modname' => 'quiz',
                        'name' => 'Q',
                        'questionids' => [$qids[0]],
                        'visible' => 1,
                    ],
                ],
            ]]);
            $this->fail('Expected quizshrinkblocked');
        } catch (\moodle_exception $e) {
            $this->assertSame('quizshrinkblocked', $e->errorcode);
        }

        $this->assertTrue($DB->record_exists('course_modules', ['id' => $quizcmid]));
        $this->assertSame($pagesbefore, (int) $DB->count_records('page'));
    }

    /**
     * Real attempts plus a different question list must not become keep/success.
     */
    public function test_quiz_plan_attempts_mismatch_is_blocked(): void {
        global $DB, $USER;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $xml = $this->sample_two_questions_xml();
        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $xml)
        );
        $qids = array_map('intval', (array) $importres['questionids']);
        $this->assertCount(2, $qids);
        $created = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Att',
                    'questionids' => $qids,
                    'visible' => 1,
                ]],
            ]])
        );
        $this->assertTrue($created['success']);
        $cmid = (int) $created['modules'][0]['cmid'];
        $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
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

        $result = populate_course::execute($courseid, 'replace', [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'quiz',
                'name' => 'Att',
                'questionids' => [$qids[1], $qids[0]],
                'visible' => 1,
            ]],
        ]], true);
        $this->assertFalse($result['success']);
        $this->assertSame('quizstructureblocked', $result['warnings'][0]['warningcode']);
        $this->assertSame(2, (int) $DB->count_records('quiz_slots', ['quizid' => $quizid]));
    }

    /**
     * Same-length replacement that drops an existing question requires allow_shrink.
     */
    public function test_quiz_plan_same_length_loss_requires_allow_shrink(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $xml = $this->sample_three_questions_xml();
        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $xml)
        );
        $qids = array_map('intval', (array) $importres['questionids']);
        populate_course::execute($courseid, 'replace', [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'quiz',
                'name' => 'Swap',
                'questionids' => [$qids[0], $qids[1]],
                'visible' => 1,
            ]],
        ]]);
        try {
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Swap',
                    'questionids' => [$qids[1], $qids[2]],
                    'visible' => 1,
                ]],
            ]]);
            $this->fail('Expected quizshrinkblocked');
        } catch (\moodle_exception $e) {
            $this->assertSame('quizshrinkblocked', $e->errorcode);
        }
    }

    /**
     * Missing activityvisibility blocks a visible change before write.
     */
    public function test_quiz_visible_change_requires_activityvisibility(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $created = create_quiz::execute($courseid, 'Viscap', '', 1, [], 10.0, 1);
        $created = external_api::clean_returnvalue(create_quiz::execute_returns(), $created);
        $cmid = (int) $created['cmid'];

        $user = $this->getDataGenerator()->create_user();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $context = \context_course::instance($courseid);
        $this->getDataGenerator()->enrol_user($user->id, $courseid, 'editingteacher');
        assign_capability('moodle/course:activityvisibility', CAP_PREVENT, $roleid, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->setUser($user);

        try {
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Viscap',
                    'visible' => 0,
                ]],
            ]]);
            $this->fail('Expected required_capability_exception');
        } catch (\required_capability_exception $e) {
            $this->assertStringContainsString('Hide/show activities', $e->getMessage());
        }
        $this->setAdminUser();
        $this->assertSame(1, (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST));
    }

    /**
     * Two versions of one bank entry cannot be planned as two fixed quiz slots.
     */
    public function test_populate_new_quiz_rejects_two_versions_of_same_bank_entry(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $this->sample_two_questions_xml())
        );
        $qid = (int) $importres['questionids'][0];
        $question = $DB->get_record('question', ['id' => $qid], '*', MUST_EXIST);
        $entryid = (int) $DB->get_field('question_versions', 'questionbankentryid', ['questionid' => $qid], MUST_EXIST);
        $question->category = (int) $DB->get_field(
            'question_bank_entries',
            'questioncategoryid',
            ['id' => $entryid],
            MUST_EXIST
        );
        $v2 = $this->getDataGenerator()->get_plugin_generator('core_question')->update_question($question);
        $result = populate_course::execute($courseid, 'replace', [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'quiz',
                'name' => 'Dup entry',
                'questionids' => [$qid, (int) $v2->id],
            ]],
        ]]);
        $this->assertFalse($result['success']);
        $this->assertSame('quizstructureblocked', $result['warnings'][0]['warningcode']);
        $this->assertSame(0, (int) $DB->count_records('quiz'));
    }

    /**
     * A required question that cannot be attached aborts populate and leaves no quiz.
     */
    public function test_populate_new_quiz_required_question_add_failure_rolls_back(): void {
        global $DB;
        $this->resetAfterTest(true);
        // Nested PHPUnit transactions hide delegated rollback from later reads in the same test.
        $this->preventResetByRollback();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $this->sample_two_questions_xml())
        );
        $qid = (int) $importres['questionids'][0];
        $cmbefore = (int) $DB->count_records('course_modules', [
            'course' => $courseid,
            'deletioninprogress' => 0,
        ]);
        $DB->set_field('question', 'qtype', 'notarealqtype', ['id' => $qid]);
        try {
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Broken add',
                    'questionids' => [$qid],
                ]],
            ]]);
            $this->fail('Expected quizstructureblocked');
        } catch (\moodle_exception $e) {
            $this->assertSame('quizstructureblocked', $e->errorcode);
        }
        $this->assertSame(0, (int) $DB->count_records('quiz'));
        $this->assertSame($cmbefore, (int) $DB->count_records('course_modules', [
            'course' => $courseid,
            'deletioninprogress' => 0,
        ]));
        $quizmoduleid = (int) $DB->get_field('modules', 'id', ['name' => 'quiz'], MUST_EXIST);
        $this->assertFalse($DB->record_exists('course_modules', [
            'course' => $courseid,
            'module' => $quizmoduleid,
            'deletioninprogress' => 0,
        ]));
    }

    /**
     * A normal populate quiz create stores the planned questions in order.
     */
    public function test_populate_new_quiz_creates_planned_slots(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $this->sample_two_questions_xml())
        );
        $qids = array_map('intval', (array) $importres['questionids']);
        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Normal quiz',
                    'questionids' => $qids,
                ]],
            ]])
        );
        $this->assertTrue($result['success']);
        $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => (int) $result['modules'][0]['cmid']], MUST_EXIST);
        $slotqids = [];
        foreach (\mod_quiz\quiz_settings::create($quizid)->get_structure()->get_slots() as $slot) {
            $slotqids[] = (int) $slot->questionid;
        }
        $this->assertSame($qids, $slotqids);
    }

    /**
     * Identical replace keeps quiz slot ids.
     */
    public function test_populate_identical_quiz_replace_keeps_slotids(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $this->sample_two_questions_xml())
        );
        $qids = array_map('intval', (array) $importres['questionids']);
        $payload = [[
            'sectionnum' => 1,
            'modules' => [[
                'modname' => 'quiz',
                'name' => 'Keep slots',
                'questionids' => $qids,
                'intro' => '<p>Keep</p>',
                'maxgrade' => 12.0,
                'visible' => 1,
            ]],
        ]];
        $first = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $payload)
        );
        $this->assertTrue($first['success']);
        $cmid = (int) $first['modules'][0]['cmid'];
        $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $slotids = array_map('intval', array_keys(\mod_quiz\quiz_settings::create($quizid)->get_structure()->get_slots()));
        $second = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', $payload)
        );
        $this->assertTrue($second['success']);
        $this->assertSame($cmid, (int) $second['modules'][0]['cmid']);
        $slotidsagain = array_map('intval', array_keys(\mod_quiz\quiz_settings::create($quizid)->get_structure()->get_slots()));
        $this->assertSame($slotids, $slotidsagain);
    }

    /**
     * Omitted quiz intro/visible/maxgrade keep stored values on replace.
     */
    public function test_populate_omitted_quiz_fields_keep_stored_values(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $created = external_api::clean_returnvalue(
            create_quiz::execute_returns(),
            create_quiz::execute($courseid, 'Stored quiz', '<p>Keep intro</p>', 1, [], 17.5, 0)
        );
        $cmid = (int) $created['cmid'];
        $quizid = (int) $created['quizid'];
        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Stored quiz',
                ]],
            ]])
        );
        $this->assertTrue($result['success']);
        $this->assertSame($cmid, (int) $result['modules'][0]['cmid']);
        $this->assertSame(0, (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST));
        $this->assertSame('<p>Keep intro</p>', (string) $DB->get_field('quiz', 'intro', ['id' => $quizid], MUST_EXIST));
        $this->assertEqualsWithDelta(17.5, (float) $DB->get_field('quiz', 'grade', ['id' => $quizid], MUST_EXIST), 0.001);
    }

    /**
     * Explicit empty intro and visible flags are applied; a new quiz still gets defaults.
     */
    public function test_populate_explicit_quiz_fields_and_create_defaults(): void {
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
                    'modname' => 'quiz',
                    'name' => 'Default quiz',
                ]],
            ]])
        );
        $this->assertTrue($created['success']);
        $cmid = (int) $created['modules'][0]['cmid'];
        $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $this->assertSame(1, (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST));
        $this->assertEqualsWithDelta(10.0, (float) $DB->get_field('quiz', 'grade', ['id' => $quizid], MUST_EXIST), 0.001);

        $updated = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Default quiz',
                    'intro' => '',
                    'visible' => 0,
                    'maxgrade' => 8.0,
                ]],
            ]])
        );
        $this->assertTrue($updated['success']);
        $this->assertSame($cmid, (int) $updated['modules'][0]['cmid']);
        $this->assertSame(0, (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST));
        $this->assertSame('', (string) $DB->get_field('quiz', 'intro', ['id' => $quizid], MUST_EXIST));
        $this->assertEqualsWithDelta(8.0, (float) $DB->get_field('quiz', 'grade', ['id' => $quizid], MUST_EXIST), 0.001);

        $shown = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute($courseid, 'replace', [[
                'sectionnum' => 1,
                'modules' => [[
                    'modname' => 'quiz',
                    'name' => 'Default quiz',
                    'visible' => 1,
                ]],
            ]])
        );
        $this->assertTrue($shown['success']);
        $this->assertSame(1, (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST));
    }

    /**
     * Two request sections that resolve to the same section id are rejected.
     */
    public function test_population_plan_rejects_two_sectionnums_for_one_sectionid(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
        course_update_section($course, $section, (object) ['name' => 'Alpha']);
        $result = populate_course::execute((int) $course->id, 'replace', [
            ['sectionnum' => 1, 'modules' => [['modname' => 'page', 'name' => 'A', 'content' => '<p>a</p>']]],
            ['sectionnum' => -1, 'name' => 'Alpha', 'modules' => [['modname' => 'page', 'name' => 'B', 'content' => '<p>b</p>']]],
        ]);
        $this->assertFalse($result['success']);
        $this->assertSame('populatedupsection', $result['warnings'][0]['warningcode']);
        $this->assertSame(0, (int) $DB->count_records('page'));
    }

    /**
     * A section name that belongs to another number is a conflict.
     */
    public function test_population_plan_rejects_section_name_number_conflict(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $section1 = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
        $section2 = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 2], '*', MUST_EXIST);
        course_update_section($course, $section1, (object) ['name' => 'Alpha']);
        course_update_section($course, $section2, (object) ['name' => 'Beta']);
        $result = populate_course::execute((int) $course->id, 'replace', [[
            'sectionnum' => 1,
            'name' => 'Beta',
            'modules' => [['modname' => 'page', 'name' => 'A', 'content' => '<p>a</p>']],
        ]]);
        $this->assertFalse($result['success']);
        $this->assertSame('populatesectionconflict', $result['warnings'][0]['warningcode']);
        $this->assertSame(0, (int) $DB->count_records('page'));
    }

    /**
     * Two new sections with the same planned name fail before any mutation.
     */
    public function test_population_plan_rejects_duplicate_planned_new_section_names(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $sectioncountbefore = (int) $DB->count_records('course_sections', ['course' => $courseid]);
        $modulesbefore = (int) $DB->count_records('course_modules', [
            'course' => $courseid,
            'deletioninprogress' => 0,
        ]);
        $result = populate_course::execute($courseid, 'replace', [
            [
                'sectionnum' => -1,
                'name' => 'Planned Twin',
                'modules' => [['modname' => 'page', 'name' => 'A', 'content' => '<p>a</p>']],
            ],
            [
                'sectionnum' => -1,
                'name' => 'Planned Twin',
                'modules' => [['modname' => 'page', 'name' => 'B', 'content' => '<p>b</p>']],
            ],
        ]);
        $this->assertFalse($result['success']);
        $this->assertSame('populatesectionconflict', $result['warnings'][0]['warningcode']);
        $this->assertSame($sectioncountbefore, (int) $DB->count_records('course_sections', ['course' => $courseid]));
        $this->assertSame($modulesbefore, (int) $DB->count_records('course_modules', [
            'course' => $courseid,
            'deletioninprogress' => 0,
        ]));
        $this->assertSame(0, (int) $DB->count_records('page'));
    }

    /**
     * Duplicate section names are ambiguous and rejected.
     */
    public function test_population_plan_rejects_ambiguous_section_name(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $section1 = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
        $section2 = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 2], '*', MUST_EXIST);
        course_update_section($course, $section1, (object) ['name' => 'Same']);
        course_update_section($course, $section2, (object) ['name' => 'Same']);
        $result = populate_course::execute((int) $course->id, 'replace', [[
            'sectionnum' => -1,
            'name' => 'Same',
            'modules' => [['modname' => 'page', 'name' => 'A', 'content' => '<p>a</p>']],
        ]]);
        $this->assertFalse($result['success']);
        $this->assertSame('populatesectionconflict', $result['warnings'][0]['warningcode']);
    }

    /**
     * A planned cmid that disappeared is not rematched by name.
     */
    public function test_population_plan_recheck_rejects_missing_planned_cmid(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'Bound',
            'content' => '<p>x</p>',
        ]);
        $sections = [[
            'sectionnum' => 0,
            'modules' => [['modname' => 'page', 'name' => 'Bound', 'content' => '<p>x</p>']],
        ]];
        $plan = population_plan::prepare(
            $course,
            $sections,
            course_populator::load_sections((int) $course->id),
            'replace',
            false
        );
        $this->assertArrayNotHasKey('failure', $plan);
        course_delete_module((int) $page->cmid);
        $stale = population_plan::recheck_bindings($course, $plan['bindings'], $plan['sectionbindings']);
        $this->assertNotNull($stale);
        $this->assertSame('populatepartial', $stale['warnings'][0]['warningcode']);
    }

    /**
     * Moving a matched module keeps cmid and updates section sequence.
     */
    public function test_populate_move_preserves_cmid_section_and_sequence(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'Mover',
            'idnumber' => 'MOVE1',
            'content' => '<p>m</p>',
            'section' => 1,
        ]);
        $cmid = (int) $page->cmid;
        $result = external_api::clean_returnvalue(
            populate_course::execute_returns(),
            populate_course::execute((int) $course->id, 'replace', [[
                'sectionnum' => 2,
                'modules' => [[
                    'modname' => 'page',
                    'name' => 'Mover',
                    'idnumber' => 'MOVE1',
                    'content' => '<p>m</p>',
                ]],
            ]])
        );
        $this->assertTrue($result['success']);
        $this->assertSame($cmid, (int) $result['modules'][0]['cmid']);
        $sectionid = (int) $DB->get_field('course_sections', 'id', ['course' => $course->id, 'section' => 2], MUST_EXIST);
        $this->assertSame($sectionid, (int) $DB->get_field('course_modules', 'section', ['id' => $cmid], MUST_EXIST));
        $sequence = array_filter(array_map('intval', explode(',', (string) $DB->get_field(
            'course_sections',
            'sequence',
            ['id' => $sectionid],
            MUST_EXIST
        ))));
        $this->assertContains($cmid, $sequence);
    }

    /**
     * A failed move aborts instead of reporting success.
     */
    public function test_move_matched_module_failure_aborts(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'Gone',
            'content' => '<p>g</p>',
            'section' => 1,
        ]);
        $cm = get_fast_modinfo($course)->get_cm((int) $page->cmid);
        $target = get_fast_modinfo($course)->get_section_info(2);
        course_delete_module((int) $page->cmid);
        $index = [];
        try {
            course_populator::move_matched_module($course, $target, $cm, $index);
            $this->fail('Expected move failure');
        } catch (\Throwable $e) {
            $this->assertInstanceOf(\Throwable::class, $e);
        }
        $this->assertFalse($DB->record_exists('course_modules', ['id' => (int) $page->cmid]));
    }

    /**
     * Apply-time quiz failure after a successful first mutation rolls the course back.
     */
    public function test_populate_late_apply_failure_rolls_back_first_mutation(): void {
        global $DB;
        $this->resetAfterTest(true);
        // Nested PHPUnit transactions hide delegated rollback from later reads in the same test.
        $this->preventResetByRollback();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'Keep page',
            'content' => '<p>original</p>',
            'section' => 1,
        ]);
        $pageid = (int) $page->id;
        $importres = external_api::clean_returnvalue(
            import_xml::execute_returns(),
            import_xml::execute($courseid, $this->sample_two_questions_xml())
        );
        $cmcount = (int) $DB->count_records('course_modules', ['course' => $courseid, 'deletioninprogress' => 0]);
        $qid = (int) $importres['questionids'][0];
        $DB->set_field('question', 'qtype', 'notarealqtype', ['id' => $qid]);
        $sections = [[
            'sectionnum' => 1,
            'modules' => [
                [
                    'modname' => 'page',
                    'name' => 'Keep page',
                    'content' => '<p>mutated</p>',
                ],
                [
                    'modname' => 'quiz',
                    'name' => 'Late quiz',
                    'questionids' => [$qid],
                ],
            ],
        ]];
        $plan = population_plan::prepare(
            $course,
            $sections,
            course_populator::load_sections($courseid),
            'replace',
            false
        );
        $this->assertArrayNotHasKey('failure', $plan);

        try {
            $result = populate_course::execute($courseid, 'replace', $sections);
            $this->assertFalse($result['success'] ?? true);
            $this->fail('Expected quizstructureblocked after the first module mutation');
        } catch (\moodle_exception $e) {
            $this->assertSame('quizstructureblocked', $e->errorcode);
        }

        $this->assertSame('<p>original</p>', (string) $DB->get_field('page', 'content', ['id' => $pageid], MUST_EXIST));
        $this->assertSame(0, (int) $DB->count_records('quiz'));
        $this->assertSame($cmcount, (int) $DB->count_records('course_modules', [
            'course' => $courseid,
            'deletioninprogress' => 0,
        ]));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => (int) $page->cmid]));
    }
}
