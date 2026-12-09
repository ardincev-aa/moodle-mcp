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
 * Web service definitions for local_mcpquiz.
 *
 * @package    local_mcpquiz
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_mcpquiz_import_xml' => [
        'classname'     => \local_mcpquiz\external\import_xml::class,
        'methodname'    => 'execute',
        'classpath'     => '',
        'description'   => 'Import quiz questions from Moodle XML format into the course question bank.',
        'type'          => 'write',
        'capabilities'  => 'moodle/question:add,moodle/course:manageactivities',
        'ajax'          => false,
    ],
    'local_mcpquiz_create_quiz' => [
        'classname'     => \local_mcpquiz\external\create_quiz::class,
        'methodname'    => 'execute',
        'classpath'     => '',
        'description'   => 'Create a Quiz activity in the course and attach existing questions to it.',
        'type'          => 'write',
        'capabilities'  => 'moodle/question:add,moodle/course:manageactivities,mod/quiz:addinstance',
        'ajax'          => false,
    ],
];

$services = [
    'mcpquiz' => [
        'functions'       => ['local_mcpquiz_import_xml', 'local_mcpquiz_create_quiz'],
        'restrictedusers' => 0,
        'enabled'         => 1,
        // Tokens for this service are scoped to the course context by default.
        'shortname'       => 'mcpquiz',
    ],
];
