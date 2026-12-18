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
 * Web service definitions for local_mcp.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_mcp_import_xml' => [
        'classname'     => \local_mcp\external\import_xml::class,
        'methodname'    => 'execute',
        'classpath'     => '',
        'description'   => 'Import quiz questions from Moodle XML format into the course question bank.',
        'type'          => 'write',
        'capabilities'  => 'moodle/question:add',
        'ajax'          => false,
    ],
    'local_mcp_create_quiz' => [
        'classname'     => \local_mcp\external\create_quiz::class,
        'methodname'    => 'execute',
        'classpath'     => '',
        'description'   => 'Create a Quiz activity in the course and attach existing questions to it.',
        'type'          => 'write',
        // No service-level capability on purpose: external_api::validate_context() requires ALL
        // declared capabilities, while execute()/create_module() check the exact per-module
        // capability (mod/quiz:addinstance + moodle/question:useall) inside the run.
        'capabilities'  => '',
        'ajax'          => false,
    ],
    'local_mcp_get_course_structure' => [
        'classname'     => \local_mcp\external\get_course_structure::class,
        'methodname'    => 'execute',
        'classpath'     => '',
        'description'   => 'Read course metadata and section/module structure (without content bodies).',
        'type'          => 'read',
        // No capability gate here on purpose: execute() allows either moodle/course:view or
        // an active enrolment, and a service-level gate would reject enrolled non-privileged users.
        'ajax'          => false,
    ],
    'local_mcp_get_module_content' => [
        'classname'     => \local_mcp\external\get_module_content::class,
        'methodname'    => 'execute',
        'classpath'     => '',
        'description'   => 'Read cleaned text/Markdown content of given course modules ' .
            '(page, book, label, resource, quiz, assign, url).',
        'type'          => 'read',
        // See local_mcp_get_course_structure: access control lives in execute().
        'ajax'          => false,
    ],
    'local_mcp_find_courses' => [
        'classname'     => \local_mcp\external\find_courses::class,
        'methodname'    => 'execute',
        'classpath'     => '',
        'description'   => 'Search courses by shortname/fullname (SQL-side filtering, paginated).',
        'type'          => 'read',
        // No capability gate on purpose: execute() filters hidden courses via viewhiddencourses check.
        'ajax'          => false,
    ],
    'local_mcp_find_or_create_category' => [
        'classname'     => \local_mcp\external\find_or_create_category::class,
        'methodname'    => 'execute',
        'classpath'     => '',
        'description'   => 'Find or create a course category by name (and optional parent).',
        'type'          => 'write',
        'capabilities'  => 'moodle/category:manage',
        'ajax'          => false,
    ],
    'local_mcp_ensure_course' => [
        'classname'     => \local_mcp\external\ensure_course::class,
        'methodname'    => 'execute',
        'classpath'     => '',
        'description'   => 'Find an existing course by short name and update its metadata, or create it idempotently.',
        'type'          => 'write',
        // No service-level capability on purpose: external_api::validate_context() requires ALL
        // declared capabilities on the validated context, so 'create,update' would demand both on
        // every branch. execute() checks the exact capability of the branch it takes instead
        // (create / update / changecategory).
        'capabilities'  => '',
        'ajax'          => false,
    ],
    'local_mcp_populate_course' => [
        'classname'     => \local_mcp\external\populate_course::class,
        'methodname'    => 'execute',
        'classpath'     => '',
        'description'   => 'Populate course sections and modules ' .
            '(label/page/book/quiz/resource/url/assign) in replace or append mode.',
        'type'          => 'write',
        // No service-level capability on purpose: execute() checks moodle/course:manageactivities
        // for the whole run, and create_module() additionally checks mod/<modtype>:addinstance
        // per module (plus moodle/question:useall for quiz questions).
        'capabilities'  => '',
        'ajax'          => false,
    ],
    'local_mcp_delete_empty_sections' => [
        'classname'     => \local_mcp\external\delete_empty_sections::class,
        'methodname'    => 'execute',
        'classpath'     => '',
        'description'   => 'Delete empty course sections (excluding section 0).',
        'type'          => 'write',
        // No service-level capability on purpose: execute() checks moodle/course:update
        // on the course context inside the run.
        'capabilities'  => '',
        'ajax'          => false,
    ],
    'local_mcp_upload_draft_file' => [
        'classname'     => \local_mcp\external\upload_draft_file::class,
        'methodname'    => 'execute',
        'classpath'     => '',
        'description'   => 'Upload a file into the current user draft area (filearea user/draft).',
        'type'          => 'write',
        // No service-level capability on purpose: validate_context(system) verifies the token,
        // while execute() requires moodle/user:manageownfiles on the system context itself.
        'capabilities'  => '',
        'ajax'          => false,
    ],
    'local_mcp_update_module' => [
        'classname'     => \local_mcp\external\update_module::class,
        'methodname'    => 'execute',
        'classpath'     => '',
        'description'   => 'Update a single course module (label/page/book/url/resource) in place by cmid.',
        'type'          => 'write',
        // No service-level capability on purpose: validate_context(system) verifies the token,
        // while module_updater::update() requires moodle/course:manageactivities on the module context.
        'capabilities'  => '',
        'ajax'          => false,
    ],
];

$services = [
    'mcp' => [
        'functions'       => [
            'local_mcp_import_xml',
            'local_mcp_create_quiz',
            'local_mcp_get_course_structure',
            'local_mcp_get_module_content',
            'local_mcp_find_courses',
            'local_mcp_find_or_create_category',
            'local_mcp_ensure_course',
            'local_mcp_populate_course',
            'local_mcp_delete_empty_sections',
            'local_mcp_upload_draft_file',
            'local_mcp_update_module',
        ],
        'restrictedusers' => 0,
        'enabled'         => 1,
        // Tokens for this service are scoped to the course context by default.
        'shortname'       => 'mcp',
    ],
];
