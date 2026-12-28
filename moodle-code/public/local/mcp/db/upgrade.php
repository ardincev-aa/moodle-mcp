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
 * Upgrade steps for the local_mcp plugin.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die(); // phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalNotNeeded

/**
 * Upgrade the local_mcp plugin.
 *
 * @param int $oldversion The old version of the local_mcp plugin.
 * @return bool
 */
function xmldb_local_mcp_upgrade($oldversion) {
    global $DB;

    $result = true;

    if ($oldversion < 2026122001) {
        $DB->set_field('external_services', 'restrictedusers', 1, ['shortname' => 'mcp']);
        upgrade_plugin_savepoint(true, 2026122001, 'local', 'mcp');
    }

    if ($oldversion < 2026122002) {
        upgrade_plugin_savepoint(true, 2026122002, 'local', 'mcp');
    }

    if ($oldversion < 2026122003) {
        upgrade_plugin_savepoint(true, 2026122003, 'local', 'mcp');
    }

    // Unconditionally (re)create and re-sync the mcp_service role on every plugin
    // upgrade: ensure_role() is idempotent, so an accidentally deleted role is
    // restored regardless of the version the installation is upgrading from (#65).
    \local_mcp\setup\role_manager::ensure_role();

    return $result;
}
