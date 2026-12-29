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
     * Must stay in sync with staging/setup_service_user.php and
     * docs/DEPLOYMENT.md 3.2 (8 course/category + 7 addinstance + 6
     * questions/quiz + 12 read + moodle/user:manageownfiles +
     * webservice/rest:use + moodle/course:activityvisibility = 36 capabilities).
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
            'moodle/course:activityvisibility',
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
            'mod/book:read',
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
     * Create (if missing) the mcp_service role and assign its 36 capabilities.
     *
     * @param bool $resetextra When true, all previously granted role
     *                          capabilities are deleted before the 35 are assigned.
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
     * @param string|null $iprestriction IP restriction for the token; null keeps the stored value,
     *                                   an empty string clears it.
     * @param int|null $validuntil Token expiry timestamp (0 = never); null keeps the stored value.
     * @return array ['username' => string, 'userid' => int, 'roleid' => int, 'serviceid' => int,
     *               'token' => string, 'tokenid' => int|null, 'created' => bool,
     *               'token_rotated' => bool]
     */
    public static function ensure_service_user(
        string $username = 'mcp_service',
        string $serviceshortname = 'mcp',
        bool $rotatetoken = false,
        ?string $iprestriction = null,
        ?int $validuntil = null
    ): array {
        global $DB, $CFG;

        require_once($CFG->dirroot . '/user/lib.php');
        require_once($CFG->dirroot . '/webservice/lib.php');

        // Reject malformed IP/subnet entries before the value reaches the token record.
        if ($iprestriction !== null) {
            $iprestriction = self::validate_iprestriction($iprestriction);
        }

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
            // Use the site default language rather than a hardcoded value so the service
            // user is valid on every installation; fall back to the current language when
            // the configured default is empty or not an installed language pack.
            $sitelang = !empty($CFG->lang) ? (string) $CFG->lang : current_language();
            if (!array_key_exists($sitelang, get_string_manager()->get_list_of_translations())) {
                $sitelang = current_language();
            }
            $newuser->lang = $sitelang;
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
                $validuntil ?? 0,
                $iprestriction ?? ''
            );
            $token = $DB->get_record('external_tokens', $conditions);
            if ($token) {
                // Audit token creation/rotation without logging the secret token value.
                // The event class sets its own context (context_system) in init(),
                // so passing 'context' here would trigger a debugging notice.
                \core\event\webservice_token_created::create([
                    'objectid' => (int) $token->id,
                    'relateduserid' => $userid,
                    'other' => ['auto' => false],
                ])->trigger();
            }
        } else {
            $tokenstr = $token->token;
            // Null means "keep the stored restriction"; an explicit empty string / 0 clears it
            // without rotating the token.
            $updates = [];
            if ($iprestriction !== null && (string) $token->iprestriction !== $iprestriction) {
                $updates['iprestriction'] = $iprestriction;
            }
            if ($validuntil !== null && (int) $token->validuntil !== $validuntil) {
                $updates['validuntil'] = $validuntil;
            }
            if ($updates !== []) {
                $updates['id'] = (int) $token->id;
                $DB->update_record('external_tokens', (object) $updates);
            }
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
     *               'role_capabilities' => ['total' => int, 'assigned' => int,
     *               'missing' => string[], 'extra' => string[]],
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
        $extra = array_values(array_diff(array_keys($assignedcaps), $required));
        sort($extra);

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
                'extra' => $extra,
            ],
            'user_and_token' => [
                'userid' => $userid,
                'authorised' => $authorised,
                'has_valid_token' => $hasvalidtoken,
            ],
        ];
    }

    /**
     * Validate and normalise an IP restriction list for the service token.
     *
     * The value is a list of subnet definitions understood by address_in_subnet(),
     * separated by commas, semicolons, whitespace or newlines. Every non-empty
     * entry must be syntactically valid; junk characters are rejected so garbage
     * cannot be stored in the token.
     *
     * @param string $iprestriction IP/subnet list (empty = unrestricted).
     * @return string Normalised list (trimmed entries joined by commas).
     * @throws \invalid_parameter_exception When an entry is not a valid subnet specification.
     */
    public static function validate_iprestriction(string $iprestriction): string {
        $entries = preg_split('/[\s,;]+/', trim($iprestriction), -1, PREG_SPLIT_NO_EMPTY);
        if ($entries === false || $entries === []) {
            return '';
        }
        $clean = [];
        foreach ($entries as $entry) {
            if (!self::is_valid_subnet_spec($entry)) {
                throw new \invalid_parameter_exception(
                    'Invalid IP restriction entry: ' . $entry
                );
            }
            $clean[] = $entry;
        }
        return implode(',', $clean);
    }

    /**
     * Check one subnet specification accepted by address_in_subnet().
     *
     * Supports the three formats of address_in_subnet(): ip/mask, ip-range and
     * an incomplete address such as "192.168" or "10.". Any other character than
     * IPv4/IPv6 digits and the delimiters is rejected.
     *
     * @param string $spec A single subnet specification.
     * @return bool True when the entry is syntactically valid.
     */
    private static function is_valid_subnet_spec(string $spec): bool {
        if (!preg_match('/^[0-9a-fA-F.:\/\-]+$/', $spec)) {
            return false;
        }
        if (strpos($spec, '/') !== false) {
            [$ip, $mask] = array_pad(explode('/', $spec, 2), 2, '');
            $mask = trim($mask);
            if (!is_numeric($mask)) {
                return false;
            }
            $normalised = cleanremoteaddr($ip, false);
            if ($normalised === null) {
                return false;
            }
            $maxmask = (strpos($normalised, ':') !== false) ? 128 : 32;
            $maskvalue = (int) $mask;
            return $maskvalue >= 0 && $maskvalue <= $maxmask;
        }
        if (strpos($spec, '-') !== false) {
            [$start, $end] = array_pad(explode('-', $spec, 2), 2, '');
            return cleanremoteaddr($start, false) !== null
                && cleanremoteaddr($end, false) !== null;
        }
        // Single IP or an incomplete (prefix) address such as "192.168" or "10.".
        return cleanremoteaddr($spec, false) !== null
            || (bool) preg_match('/^[0-9a-fA-F.:]+\.?$/', $spec);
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
