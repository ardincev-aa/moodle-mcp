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

use local_mcp\setup\role_manager;

defined('MOODLE_INTERNAL') || die();

/**
 * Tests for the MCP service account setup helpers (role_manager).
 *
 * @package    local_mcp
 * @category   test
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(role_manager::class)]
final class setup_test extends \advanced_testcase {
    /**
     * Reset after each test: role, user, token and web service settings are global.
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
    }

    /**
     * ensure_role() creates the role with exactly 35 capabilities and is idempotent.
     */
    public function test_ensure_role_creates_role_with_35_capabilities(): void {
        global $DB;

        $this->assertCount(35, role_manager::get_required_capabilities());

        $roleid = role_manager::ensure_role(true);
        $role = $DB->get_record('role', ['id' => $roleid], '*', MUST_EXIST);
        $this->assertSame(role_manager::ROLE_SHORTNAME, $role->shortname);
        $this->assertSame(35, $DB->count_records('role_capabilities', ['roleid' => $roleid]));

        // Second call must reuse the same role and keep 35 capabilities.
        $again = role_manager::ensure_role();
        $this->assertSame($roleid, $again);
        $this->assertSame(35, $DB->count_records('role_capabilities', ['roleid' => $roleid]));

        accesslib_clear_all_caches_for_unit_testing();
    }

    /**
     * enable_webservices_and_rest() switches web services, REST and the mcp service on.
     */
    public function test_enable_webservices_and_rest(): void {
        set_config('enablewebservices', 0);
        set_config('webserviceprotocols', '');

        $state = role_manager::enable_webservices_and_rest();
        $this->assertTrue($state['enablewebservices']);
        $this->assertTrue($state['rest_protocol']);
        $this->assertTrue($state['service_enabled']);

        $this->assertSame(1, (int) get_config('core', 'enablewebservices'));
        $protocols = explode(',', (string) get_config('core', 'webserviceprotocols'));
        $this->assertContains('rest', $protocols);
    }

    /**
     * ensure_service_user() creates the user, assigns the role, authorises it and issues a token.
     */
    public function test_ensure_service_user_creates_assigns_token(): void {
        global $DB;

        role_manager::enable_webservices_and_rest();
        $result = role_manager::ensure_service_user('mcp_service_test', 'mcp');

        $this->assertTrue($result['created']);
        $this->assertNotEmpty($result['token']);
        $this->assertNotNull($result['tokenid']);

        $user = $DB->get_record('user', ['id' => $result['userid']], '*', MUST_EXIST);
        $this->assertSame('mcp_service_test', $user->username);

        $sysctx = \context_system::instance();
        $this->assertTrue(user_has_role_assignment($result['userid'], $result['roleid'], $sysctx->id));

        $this->assertTrue($DB->record_exists('external_services_users', [
            'externalserviceid' => $result['serviceid'],
            'userid' => $result['userid'],
        ]));

        $token = $DB->get_record('external_tokens', [
            'userid' => $result['userid'],
            'externalserviceid' => $result['serviceid'],
            'tokentype' => EXTERNAL_TOKEN_PERMANENT,
        ], '*', MUST_EXIST);
        $this->assertSame($result['token'], $token->token);

        // Repeat call without rotation keeps the same token.
        $repeat = role_manager::ensure_service_user('mcp_service_test', 'mcp');
        $this->assertFalse($repeat['created']);
        $this->assertFalse($repeat['token_rotated']);
        $this->assertSame($result['token'], $repeat['token']);
    }

    /**
     * ensure_service_user() with $rotatetoken=true deletes the old token and issues a new one.
     */
    public function test_ensure_service_user_rotates_token(): void {
        global $DB;

        role_manager::enable_webservices_and_rest();
        $first = role_manager::ensure_service_user('mcp_service_rotate', 'mcp');
        $oldtoken = $first['token'];

        $second = role_manager::ensure_service_user('mcp_service_rotate', 'mcp', true);
        $this->assertTrue($second['token_rotated']);
        $this->assertNotSame($oldtoken, $second['token']);
        $this->assertFalse($second['created']);

        $this->assertSame(1, $DB->count_records('external_tokens', [
            'userid' => $first['userid'],
            'externalserviceid' => $first['serviceid'],
            'tokentype' => EXTERNAL_TOKEN_PERMANENT,
        ]));
        $this->assertFalse($DB->record_exists('external_tokens', ['token' => $oldtoken]));
        $this->assertSame(
            $second['token'],
            $DB->get_field('external_tokens', 'token', ['id' => $second['tokenid']])
        );
    }

    /**
     * ensure_service_user() syncs new iprestriction/validuntil onto an existing token when
     * rotatetoken=false instead of silently ignoring them.
     */
    public function test_ensure_service_user_updates_token_restrictions_without_rotation(): void {
        global $DB;

        role_manager::enable_webservices_and_rest();
        $first = role_manager::ensure_service_user('mcp_service_sync', 'mcp');
        $tokenid = (int) $first['tokenid'];

        // The freshly issued token has no IP restriction and no expiry.
        $stored = $DB->get_record('external_tokens', ['id' => $tokenid], '*', MUST_EXIST);
        $this->assertEmpty((string) $stored->iprestriction);
        $this->assertSame(0, (int) $stored->validuntil);

        // A repeat call without rotation keeps the same token but applies the new limits.
        $validuntil = time() + 3600;
        $second = role_manager::ensure_service_user(
            'mcp_service_sync',
            'mcp',
            false,
            '10.0.0.0/8',
            $validuntil
        );
        $this->assertFalse($second['token_rotated']);
        $this->assertSame($first['token'], $second['token']);

        $updated = $DB->get_record('external_tokens', ['id' => $tokenid], '*', MUST_EXIST);
        $this->assertSame('10.0.0.0/8', (string) $updated->iprestriction);
        $this->assertSame($validuntil, (int) $updated->validuntil);

        // Explicit empty / zero clears the stored restrictions without rotating the token.
        $cleared = role_manager::ensure_service_user(
            'mcp_service_sync',
            'mcp',
            false,
            '',
            0
        );
        $this->assertFalse($cleared['token_rotated']);
        $this->assertSame($first['token'], $cleared['token']);
        $reset = $DB->get_record('external_tokens', ['id' => $tokenid], '*', MUST_EXIST);
        $this->assertSame('', (string) $reset->iprestriction);
        $this->assertSame(0, (int) $reset->validuntil);

        // Null keeps previously stored restrictions.
        role_manager::ensure_service_user('mcp_service_sync', 'mcp', false, '192.168.0.0/16', time() + 7200);
        $kept = role_manager::ensure_service_user('mcp_service_sync', 'mcp');
        $keptrecord = $DB->get_record('external_tokens', ['id' => $tokenid], '*', MUST_EXIST);
        $this->assertSame($kept['token'], $first['token']);
        $this->assertSame('192.168.0.0/16', (string) $keptrecord->iprestriction);
        $this->assertGreaterThan(0, (int) $keptrecord->validuntil);
    }

    /**
     * run_diagnostics() reports the five setup checks before and after provisioning.
     */
    public function test_run_diagnostics_reports_all_five_checks(): void {
        $empty = role_manager::run_diagnostics('mcp_service_diag', 'mcp');
        $this->assertSame(35, $empty['role_capabilities']['total']);
        $this->assertNull($empty['user_and_token']['userid']);
        $this->assertFalse($empty['user_and_token']['authorised']);
        $this->assertFalse($empty['user_and_token']['has_valid_token']);

        role_manager::enable_webservices_and_rest();
        $result = role_manager::ensure_service_user('mcp_service_diag', 'mcp');

        $diag = role_manager::run_diagnostics('mcp_service_diag', 'mcp');
        $this->assertTrue($diag['enablewebservices']);
        $this->assertTrue($diag['rest_protocol']);
        $this->assertTrue($diag['service_enabled']);
        $this->assertSame(35, $diag['role_capabilities']['assigned']);
        $this->assertSame([], $diag['role_capabilities']['missing']);
        $this->assertSame($result['userid'], $diag['user_and_token']['userid']);
        $this->assertTrue($diag['user_and_token']['authorised']);
        $this->assertTrue($diag['user_and_token']['has_valid_token']);
    }

    /**
     * run_diagnostics() reports capabilities granted beyond the reference set.
     */
    public function test_run_diagnostics_reports_extra_capabilities(): void {
        global $DB;

        $roleid = role_manager::ensure_role();
        $sysctx = \context_system::instance();
        assign_capability('moodle/site:config', CAP_ALLOW, $roleid, $sysctx->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        try {
            $diag = role_manager::run_diagnostics('mcp_service_diag', 'mcp');
            $this->assertSame(35, $diag['role_capabilities']['assigned']);
            $this->assertContains('moodle/site:config', $diag['role_capabilities']['extra']);
        } finally {
            $DB->delete_records('role_capabilities', [
                'roleid' => $roleid,
                'capability' => 'moodle/site:config',
            ]);
            accesslib_clear_all_caches_for_unit_testing();
        }
    }

    /**
     * ensure_role(true) removes capabilities granted beyond the reference set.
     */
    public function test_ensure_role_removes_extra_capabilities_when_forced(): void {
        global $DB;

        $roleid = role_manager::ensure_role(true);
        $sysctx = \context_system::instance();
        assign_capability('mod/forum:viewdiscussion', CAP_ALLOW, $roleid, $sysctx->id, true);
        accesslib_clear_all_caches_for_unit_testing();

        $diag = role_manager::run_diagnostics('mcp_service_diag', 'mcp');
        $this->assertContains('mod/forum:viewdiscussion', $diag['role_capabilities']['extra']);

        role_manager::ensure_role(true);
        accesslib_clear_all_caches_for_unit_testing();

        $this->assertFalse($DB->record_exists('role_capabilities', [
            'roleid' => $roleid,
            'capability' => 'mod/forum:viewdiscussion',
        ]));
        $diag = role_manager::run_diagnostics('mcp_service_diag', 'mcp');
        $this->assertSame([], $diag['role_capabilities']['extra']);
        $this->assertSame(35, $DB->count_records('role_capabilities', ['roleid' => $roleid]));
    }

    /**
     * validate_iprestriction() returns an empty string for empty or blank input.
     */
    public function test_validate_iprestriction_empty(): void {
        $this->assertSame('', role_manager::validate_iprestriction(''));
        $this->assertSame('', role_manager::validate_iprestriction("  \t\n "));
    }

    /**
     * validate_iprestriction() accepts comma, semicolon, whitespace and newline separators.
     */
    public function test_validate_iprestriction_normalises_separators(): void {
        $this->assertSame(
            '10.0.0.0/8,192.168.1.10',
            role_manager::validate_iprestriction('10.0.0.0/8, 192.168.1.10')
        );
        $this->assertSame(
            '10.0.0.0/8,192.168.1.10,2001:db8::/32',
            role_manager::validate_iprestriction("10.0.0.0/8; 192.168.1.10\n2001:db8::/32")
        );
        $this->assertSame(
            '192.168.1.1-192.168.1.20,10.1',
            role_manager::validate_iprestriction("192.168.1.1-192.168.1.20\t10.1")
        );
    }

    /**
     * validate_iprestriction() rejects malformed entries and reports the offending entry.
     */
    public function test_validate_iprestriction_rejects_malformed_entries(): void {
        foreach (['10.0.0.0/8,not-an-ip', '10.0.0.0/33', '<script>alert(1)</script>', '10.0.0.0/8; garbage'] as $input) {
            try {
                role_manager::validate_iprestriction($input);
                $this->fail('Expected invalid_parameter_exception for input: ' . $input);
            } catch (\invalid_parameter_exception $e) {
                $this->assertStringContainsString('Invalid IP restriction entry', (string) $e->debuginfo);
            }
        }
    }

    /**
     * ensure_service_user() refuses a malformed IP restriction before creating a token.
     */
    public function test_ensure_service_user_rejects_invalid_iprestriction(): void {
        global $DB;

        role_manager::enable_webservices_and_rest();
        try {
            role_manager::ensure_service_user('mcp_service_badip', 'mcp', false, '10.0.0.0/8;not-an-ip');
            $this->fail('Expected invalid_parameter_exception for a malformed IP restriction');
        } catch (\invalid_parameter_exception $e) {
            $this->assertStringContainsString('not-an-ip', (string) $e->debuginfo);
        }
        $this->assertFalse(
            $DB->record_exists('user', ['username' => 'mcp_service_badip'])
        );
    }

    /**
     * validate_iprestriction() rejects an XSS payload (audit finding #1).
     */
    public function test_validate_iprestriction_rejects_xss_payloads(): void {
        $this->expectException(\invalid_parameter_exception::class);
        role_manager::validate_iprestriction('<script>alert(1)</script>');
    }

    /**
     * xmldb_local_mcp_upgrade() recreates the mcp_service role with 35 capabilities
     * when the role was deleted from the database (#65).
     */
    public function test_upgrade_recreates_deleted_role(): void {
        global $CFG, $DB;

        $roleid = role_manager::ensure_role(true);
        $DB->delete_records('role_capabilities', ['roleid' => $roleid]);
        $DB->delete_records('role_context_levels', ['roleid' => $roleid]);
        $DB->delete_records('role_assignments', ['roleid' => $roleid]);
        $DB->delete_records('role', ['id' => $roleid]);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertFalse($DB->record_exists('role', ['shortname' => role_manager::ROLE_SHORTNAME]));

        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/local/mcp/db/upgrade.php');
        // Simulate an upgrade from the previous plugin version so the savepoint
        // does not see the already-installed 2026122002 version.
        set_config('version', 2026122001, 'local_mcp');
        $result = xmldb_local_mcp_upgrade(2026122001);
        $this->assertTrue($result);

        $role = $DB->get_record('role', ['shortname' => role_manager::ROLE_SHORTNAME], '*', MUST_EXIST);
        $this->assertSame(35, $DB->count_records('role_capabilities', ['roleid' => $role->id]));
    }

    /**
     * ensure_service_user() triggers webservice_token_created on creation and rotation.
     */
    public function test_ensure_service_user_triggers_token_created_event(): void {
        role_manager::enable_webservices_and_rest();

        $sink = $this->redirectEvents();
        $first = role_manager::ensure_service_user('mcp_service_evt', 'mcp');
        $second = role_manager::ensure_service_user('mcp_service_evt', 'mcp', true);
        $events = $sink->get_events();
        $sink->close();

        $tokenevents = array_values(array_filter($events, static function ($event): bool {
            return $event instanceof \core\event\webservice_token_created;
        }));

        $this->assertCount(2, $tokenevents);
        $this->assertSame((int) $first['tokenid'], (int) $tokenevents[0]->objectid);
        $this->assertSame((int) $first['userid'], (int) $tokenevents[0]->relateduserid);
        $this->assertFalse($tokenevents[0]->other['auto']);
        $this->assertSame((int) $second['tokenid'], (int) $tokenevents[1]->objectid);
        $this->assertSame((int) $second['userid'], (int) $tokenevents[1]->relateduserid);
    }

    /**
     * setup.php renders the syncrole form with a confirmation marker for administrators.
     */
    public function test_setup_page_renders_syncrole_confirmation(): void {
        global $CFG, $PAGE, $OUTPUT;

        $this->setAdminUser();
        role_manager::ensure_role(true);

        $PAGE = new \moodle_page();
        $PAGE->set_context(\context_system::instance());
        $PAGE->set_url(new \moodle_url('/local/mcp/setup.php'));
        $OUTPUT = $PAGE->get_renderer('core');

        ob_start();
        try {
            require($CFG->dirroot . '/local/mcp/setup.php');
        } finally {
            $html = ob_get_clean();
        }

        $this->assertStringContainsString('action=syncrole', $html);
        $this->assertStringContainsString('data-confirmation', $html);
        $this->assertStringContainsString('data-confirmation-content=', $html);
        $this->assertStringContainsString(
            s(get_string('setupconfirmsyncrole', 'local_mcp')),
            $html
        );
    }
}
