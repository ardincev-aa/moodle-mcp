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

namespace local_mcp\external\populate;

defined('MOODLE_INTERNAL') || die();

/**
 * Assignment (mod_assign) helper extracted from populate_course.
 *
 * Maps the validated schema fields (duedate, allowsubmissionsfromdate, grade,
 * submissiontypes) onto the moduleinfo object read by assign_add_instance() and
 * assign_update_instance(). The assignsubmission_<type>_enabled flags are fed
 * into assign::save_plugin_settings() by the core moduleinfo plumbing.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class assign_helper {
    /**
     * Apply assignment-specific fields to the moduleinfo object.
     *
     * @param object $data Moduleinfo (or edit) object mutated in place.
     * @param array $module Validated schema definition of the module.
     */
    public static function apply_module_fields(object $data, array $module): void {
        $data->duedate = max(0, (int) ($module['duedate'] ?? 0));
        $data->allowsubmissionsfromdate = max(0, (int) ($module['allowsubmissionsfromdate'] ?? 0));
        // The assign.grade column is an integer (bigint), so a fractional schema value
        // is rounded before the insert/update (75.5 -> 76).
        $data->grade = (int) round((float) ($module['grade'] ?? 100.0));
        if ($data->grade <= 0) {
            $data->grade = 100;
        }
        $data->alwaysshowdescription = 1;
        $data->submissiondrafts = 0;
        $data->requiresubmissionstatement = 0;
        // The remaining form defaults: assign::add_instance()/update_instance() read these
        // properties directly and the assign table columns are NOT NULL.
        $data->sendnotifications = 0;
        $data->sendstudentnotifications = 1;
        $data->sendlatenotifications = 0;
        $data->cutoffdate = 0;
        $data->gradingduedate = 0;
        $data->teamsubmission = 0;
        $data->requireallteammemberssubmit = 0;
        $data->teamsubmissiongroupingid = 0;
        $data->blindmarking = 0;
        $data->hidegrader = 0;
        $data->attemptreopenmethod = 'untilpass';
        $data->maxattempts = 1;
        $data->markingworkflow = 0;
        $data->markingallocation = 0;
        $data->markinganonymous = 0;
        $data->activityformat = 0;
        $data->timelimit = 0;
        $data->submissionattachments = 0;

        $types = array_map('trim', explode(',', (string) ($module['submissiontypes'] ?? 'onlinetext')));
        $data->assignsubmission_onlinetext_enabled = in_array('onlinetext', $types, true) ? 1 : 0;
        $data->assignsubmission_file_enabled = in_array('file', $types, true) ? 1 : 0;
        $data->assignsubmission_file_maxfiles = 20;
        $data->assignsubmission_file_maxsizebytes = 0;
    }
}
