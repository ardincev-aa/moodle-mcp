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
 * Role manager for the MCP service account (strict RBAC, v0.9.0).
 *
 * Creates and maintains the custom role {@see ROLE_SHORTNAME} with exactly the
 * minimal capability set required by the Moodle MCP service account
 * (docs/DEPLOYMENT.md 3.2), and switches core web services / REST protocol on.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\setup;

use context_system;

defined('MOODLE_INTERNAL') || die(); // phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalNotNeeded

/**
 * Role manager for the MCP service account.
 */
class role_manager {
    /** Shortname of the custom role with the minimal RBAC profile. */
    const ROLE_SHORTNAME = 'mcp_service';

    /** Display name of the custom role. */
    const ROLE_NAME = 'MCP Service (minimal RBAC)';

    /** Role description (stored in mdl_role.description). */
    const ROLE_DESCRIPTION = 'Minimal capability set for the Moodle MCP service account (docs/DEPLOYMENT.md 3.2)';

    /**
     * Exact capability set for the mcp_service role.
     *
     * Must stay in sync with staging/setup_service_user.php:52-95 and
     * docs/DEPLOYMENT.md 3.2 (8 course/category + 7 addinstance + 6
     * questions/quiz + 11 read + moodle/user:manageownfiles +
     * webservice/rest:use = 34 capabilities).
     *
     * @return string[]
     */
    public static function get_required_capabilities(): array {
        return [
            // Course and category management.
            'moodle/course:create',
            'moodle/course:update',
            'moodle/course:changecategory',
            'moodle/course:manageactivities',
            'moodle/course:movesections',
            'moodle/course:sectionvisibility',
            'moodle/category:manage',
            'moodle/category:viewhiddencategories',
            // Module creation (mod/assign:addinstance since v0.8.0).
            'mod/label:addinstance',
            'mod/page:addinstance',
            'mod/book:addinstance',
            'mod/quiz:addinstance',
            'mod/resource:addinstance',
            'mod/url:addinstance',
            'mod/assign:addinstance',
            // Question bank and quizzes.
            'moodle/question:add',
            'moodle/question:useall',
            'moodle/question:viewall',
            'moodle/question:managecategory',
            'mod/quiz:manage',
            'mod/quiz:viewreports',
            // Reading courses and materials.
            'moodle/course:view',
            'moodle/course:viewhiddencourses',
            'moodle/course:viewhiddenactivities',
            'moodle/course:viewhiddensections',
            'moodle/course:ignoreavailabilityrestrictions',
            'mod/page:view',
            'mod/quiz:view',
            'mod/resource:view',
            'mod/url:view',
            'mod/assign:view',
            'mod/qbank:view',
            // Draft file uploads (upload_course_resource).
            'moodle/user:manageownfiles',
            // Web services.
            'webservice/rest:use',
        ];
    }

    /**
     * Create (if missing) the mcp_service role and assign its 34 capabilities.
     *
     * @param bool $resetextra When true, all previously granted role
     *                          capabilities are deleted before the 34 are assigned.
     * @return int Role id.
     */
    public static function ensure_role(bool $resetextra = false): int {
        global $DB;

        $role = $DB->get_record('role', ['shortname' => self::ROLE_SHORTNAME]);
        if (!$role) {
            $roleid = create_role(
                self::ROLE_NAME,
                self::ROLE_SHORTNAME,
                self::ROLE_DESCRIPTION,
                ''
            );
        } else {
            $roleid = (int) $role->id;
        }
        $roleid = (int) $roleid;

        set_role_contextlevels($roleid, self::context_levels());

        if ($resetextra) {
            $DB->delete_records('role_capabilities', ['roleid' => $roleid]);
        }

        $sysctx = context_system::instance();
        foreach (self::get_required_capabilities() as $cap) {
            if (!get_capability_info($cap)) {
                debugging($cap, DEBUG_DEVELOPER);
                continue;
            }
            assign_capability($cap, CAP_ALLOW, $roleid, $sysctx->id, true);
        }

        accesslib_clear_all_caches(true);

        return $roleid;
    }

    /**
     * Enable core web services, the REST protocol and the 'mcp' web service.
     *
     * @return array State after the change:
     *               ['enablewebservices' => bool, 'rest_protocol' => bool,
     *                'service_enabled' => bool]
     */
    public static function enable_webservices_and_rest(): array {
        global $DB;

        // Enable web services if disabled.
        $wsenabled = (bool) get_config('core', 'enablewebservices');
        if (!$wsenabled) {
            set_config('enablewebservices', 1);
            $wsenabled = true;
        }

        // Add the REST protocol if missing.
        $protocols = get_config('core', 'webserviceprotocols');
        $parts = $protocols ? explode(',', $protocols) : [];
        $restprotocol = in_array('rest', $parts, true);
        if (!$restprotocol) {
            $parts[] = 'rest';
            set_config('webserviceprotocols', implode(',', array_unique($parts)));
            $restprotocol = true;
        }

        // Enable the 'mcp' web service if disabled.
        $service = $DB->get_record('external_services', ['shortname' => 'mcp']);
        $serviceenabled = false;
        if ($service) {
            $serviceenabled = (bool) $service->enabled;
            if (!$serviceenabled) {
                $DB->set_field('external_services', 'enabled', 1, ['id' => $service->id]);
                $serviceenabled = true;
            }
        }

        return [
            'enablewebservices' => $wsenabled,
            'rest_protocol' => $restprotocol,
            'service_enabled' => $serviceenabled,
        ];
    }

    /**
     * Ensure the MCP service user exists, holds the mcp_service role, is
     * authorised in the web service and has a permanent REST token.
     *
     * The generated token is returned to the caller only and is never stored
     * in the plugin configuration.
     *
     * @param string $username Service user name.
     * @param string $serviceshortname Shortname of the external service.
     * @param bool $rotatetoken When true, an existing permanent token is deleted and a new one issued.
     * @param string $iprestriction Optional IP restriction for the token.
     * @param int $validuntil Optional token expiry timestamp (0 = never).
     * @return array ['username' => string, 'userid' => int, 'roleid' => int, 'serviceid' => int,
     *               'token' => string, 'tokenid' => int|null, 'created' => bool,
     *               'token_rotated' => bool]
     */
    public static function ensure_service_user(
        string $username = 'mcp_service',
        string $serviceshortname = 'mcp',
        bool $rotatetoken = false,
        string $iprestriction = '',
        int $validuntil = 0
    ): array {
        global $DB, $CFG;

        require_once($CFG->dirroot . '/user/lib.php');
        require_once($CFG->dirroot . '/webservice/lib.php');

        $sysctx = context_system::instance();

        $user = $DB->get_record('user', ['username' => $username, 'deleted' => 0]);
        $created = false;
        if (!$user) {
            $newuser = new \stdClass();
            $newuser->username = $username;
            $newuser->password = hash_internal_user_password(uniqid('', true));
            $newuser->firstname = 'MCP';
            $newuser->lastname = 'Service';
            $newuser->email = 'mcp_service@example.com';
            $newuser->lang = 'ru';
            if (!array_key_exists($newuser->lang, get_string_manager()->get_list_of_translations())) {
                $newuser->lang = current_language();
            }
            $newuser->confirmed = 1;
            $newuser->mnethostid = $CFG->mnet_localhost_id;
            $newuser->auth = 'manual';
            if (method_exists(\core\user::class, 'create_user')) {
                $userid = \core\user::create_user($newuser, false, false);
            } else {
                $userid = (int) user_create_user($newuser, false, false);
            }
            $user = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
            $created = true;
        }
        $userid = (int) $user->id;

        $roleid = self::ensure_role();
        if (!user_has_role_assignment($userid, $roleid, $sysctx->id)) {
            role_assign($roleid, $userid, $sysctx->id);
        }

        $service = $DB->get_record('external_services', ['shortname' => $serviceshortname], '*', MUST_EXIST);
        $serviceid = (int) $service->id;

        $wsmanager = new \webservice();
        if (!$wsmanager->get_ws_authorised_user($serviceid, $userid)) {
            $wsuser = new \stdClass();
            $wsuser->externalserviceid = $serviceid;
            $wsuser->userid = $userid;
            $wsmanager->add_ws_authorised_user($wsuser);
        }

        $conditions = [
            'userid' => $userid,
            'externalserviceid' => $serviceid,
            'tokentype' => EXTERNAL_TOKEN_PERMANENT,
        ];

        $tokenrotated = false;
        if ($rotatetoken) {
            $tokenrotated = $DB->delete_records('external_tokens', $conditions) > 0;
        }

        $token = $DB->get_record('external_tokens', $conditions);
        if (!$token) {
            $tokenstr = \core_external\util::generate_token(
                EXTERNAL_TOKEN_PERMANENT,
                $service,
                $userid,
                $sysctx,
                $validuntil,
                $iprestriction
            );
            $token = $DB->get_record('external_tokens', $conditions);
        } else {
            $tokenstr = $token->token;
        }

        return [
            'username' => $username,
            'userid' => $userid,
            'roleid' => $roleid,
            'serviceid' => $serviceid,
            'token' => $tokenstr,
            'tokenid' => $token ? (int) $token->id : null,
            'created' => $created,
            'token_rotated' => $tokenrotated,
        ];
    }

    /**
     * Report the current state of the MCP service account setup.
     *
     * @param string $username Service user name.
     * @param string $serviceshortname Shortname of the external service.
     * @return array ['enablewebservices' => bool, 'rest_protocol' => bool,
     *               'service_enabled' => bool,
     *               'role_capabilities' => ['total' => int, 'assigned' => int, 'missing' => string[]],
     *               'user_and_token' => ['userid' => int|null, 'authorised' => bool,
     *               'has_valid_token' => bool]]
     */
    public static function run_diagnostics(
        string $username = 'mcp_service',
        string $serviceshortname = 'mcp'
    ): array {
        global $DB, $CFG;

        require_once($CFG->dirroot . '/webservice/lib.php');

        $wsenabled = (bool) get_config('core', 'enablewebservices');

        $protocols = get_config('core', 'webserviceprotocols');
        $parts = $protocols ? explode(',', $protocols) : [];
        $restprotocol = in_array('rest', $parts, true);

        $service = $DB->get_record('external_services', ['shortname' => $serviceshortname]);
        $serviceenabled = $service && (bool) $service->enabled;

        // Capabilities assigned to the role.
        $required = self::get_required_capabilities();
        $role = $DB->get_record('role', ['shortname' => self::ROLE_SHORTNAME]);
        $assignedcaps = [];
        if ($role) {
            $sysctx = context_system::instance();
            $records = $DB->get_records('role_capabilities', [
                'roleid' => $role->id,
                'contextid' => $sysctx->id,
            ]);
            foreach ($records as $record) {
                if ((int) $record->permission === CAP_ALLOW) {
                    $assignedcaps[$record->capability] = true;
                }
            }
        }
        $missing = [];
        $assignedcount = 0;
        foreach ($required as $cap) {
            if (isset($assignedcaps[$cap])) {
                $assignedcount++;
            } else {
                $missing[] = $cap;
            }
        }

        // Service user, WS authorisation and token.
        $user = $DB->get_record('user', ['username' => $username, 'deleted' => 0]);
        $userid = $user ? (int) $user->id : null;
        $authorised = false;
        $hasvalidtoken = false;
        if ($user && $service) {
            $wsmanager = new \webservice();
            $authorised = (bool) $wsmanager->get_ws_authorised_user((int) $service->id, $userid);
            $token = $DB->get_record('external_tokens', [
                'userid' => $userid,
                'externalserviceid' => $service->id,
                'tokentype' => EXTERNAL_TOKEN_PERMANENT,
            ]);
            if ($token) {
                $hasvalidtoken = empty($token->validuntil) || (int) $token->validuntil > time();
            }
        }

        return [
            'enablewebservices' => $wsenabled,
            'rest_protocol' => $restprotocol,
            'service_enabled' => (bool) $serviceenabled,
            'role_capabilities' => [
                'total' => count($required),
                'assigned' => $assignedcount,
                'missing' => $missing,
            ],
            'user_and_token' => [
                'userid' => $userid,
                'authorised' => $authorised,
                'has_valid_token' => $hasvalidtoken,
            ],
        ];
    }

    /**
     * Context levels where the role may be assigned.
     *
     * CONTEXT_* are define-constants, therefore they cannot be declared as
     * class constants here.
     *
     * @return int[]
     */
    private static function context_levels(): array {
        return [CONTEXT_SYSTEM, CONTEXT_COURSECAT, CONTEXT_COURSE];
    }
}
