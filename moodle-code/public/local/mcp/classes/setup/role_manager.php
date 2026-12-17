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
