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
 * CLI-инициализация сервисного пользователя mcp_service (strict RBAC, docs/DEPLOYMENT.md §3.2).
 *
 * Скрипт:
 * 1. создаёт пользователя mcp_service (если ещё нет);
 * 2. создаёт (если ещё нет) кастомную роль mcp_service с уровнями контекста
 *    CONTEXT_SYSTEM / CONTEXT_COURSECAT / CONTEXT_COURSE и строго минимальным набором capability;
 * 3. снимает с пользователя роль manager (во всех контекстах) и назначает только mcp_service;
 * 4. авторизует пользователя в сервисе 'mcp' и печатает постоянный REST-токен.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require('/var/www/moodle/config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/webservice/lib.php');

/** Username сервисного пользователя Moodle. */
const MCP_SERVICE_USERNAME = 'mcp_service';
/** Shortname кастомной роли с минимальным профилем RBAC. */
const MCP_SERVICE_ROLE_SHORTNAME = 'mcp_service';
/** Отображаемое имя кастомной роли. */
const MCP_SERVICE_ROLE_NAME = 'MCP Service (minimal RBAC)';

/**
 * Единственный источник истины по правам роли mcp_service.
 * Список обязан совпадать с таблицей capability в docs/DEPLOYMENT.md §3.2.
 *
 * @return string[]
 */
function mcp_service_capabilities(): array {
    return [
        // 1. Управление курсами и категориями.
        'moodle/course:create',
        'moodle/course:update',
        'moodle/course:changecategory',
        'moodle/course:manageactivities',
        'moodle/course:movesections',
        'moodle/course:sectionvisibility',
        'moodle/category:manage',
        'moodle/category:viewhiddencategories',
        // 2. Создание модулей (mod/assign:addinstance — с v0.8.0).
        'mod/label:addinstance',
        'mod/page:addinstance',
        'mod/book:addinstance',
        'mod/quiz:addinstance',
        'mod/resource:addinstance',
        'mod/url:addinstance',
        'mod/assign:addinstance',
        // 3. Банк вопросов и тесты.
        'moodle/question:add',
        'moodle/question:useall',
        'moodle/question:viewall',
        'moodle/question:managecategory',
        'mod/quiz:manage',
        'mod/quiz:viewreports',
        // 4. Чтение курсов и материалов.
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
        // 5. Загрузка draft-файлов (upload_course_resource).
        'moodle/user:manageownfiles',
        // 6. Веб-сервисы.
        'webservice/rest:use',
    ];
}

$user = $DB->get_record('user', ['username' => MCP_SERVICE_USERNAME, 'deleted' => 0]);

if (!$user) {
    $newuser = new stdClass();
    $newuser->username   = MCP_SERVICE_USERNAME;
    $newuser->password   = hash_internal_user_password('McpService123!');
    $newuser->firstname  = 'MCP';
    $newuser->lastname   = 'Service';
    $newuser->email      = 'mcp_service@example.com';
    $newuser->lang       = 'ru';
    $newuser->confirmed  = 1;
    $newuser->mnethostid = $CFG->mnet_localhost_id;
    $userid = user_create_user($newuser, false, false);
    $user = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
    cli_writeln("Created user '" . MCP_SERVICE_USERNAME . "' (id={$user->id}, lang=ru)");
} else {
    cli_writeln("User '" . MCP_SERVICE_USERNAME . "' already exists (id={$user->id})");
}

$sysctx = context_system::instance();

// 1. Кастомная роль mcp_service (без архетипа: права задаются только явным списком ниже).
$role = $DB->get_record('role', ['shortname' => MCP_SERVICE_ROLE_SHORTNAME]);
if (!$role) {
    $roleid = create_role(
        MCP_SERVICE_ROLE_NAME,
        MCP_SERVICE_ROLE_SHORTNAME,
        'Minimal capability set for the Moodle MCP service account (docs/DEPLOYMENT.md 3.2)'
    );
    cli_writeln("Created role '" . MCP_SERVICE_ROLE_SHORTNAME . "' (id={$roleid})");
} else {
    $roleid = (int) $role->id;
    cli_writeln("Role '" . MCP_SERVICE_ROLE_SHORTNAME . "' already exists (id={$roleid})");
}
$roleid = (int) $roleid;

set_role_contextlevels($roleid, [CONTEXT_SYSTEM, CONTEXT_COURSECAT, CONTEXT_COURSE]);

// 2. Строго минимальный профиль: сбрасываем прежние выдачи роли и назначаем только список.
$DB->delete_records('role_capabilities', ['roleid' => $roleid]);
$capabilities = mcp_service_capabilities();
foreach ($capabilities as $capability) {
    assign_capability($capability, CAP_ALLOW, $roleid, $sysctx->id, true);
}
cli_writeln('Configured role with ' . count($capabilities) . ' capabilities');

// 3. Снимаем роль manager с сервисного пользователя (во всех контекстах, если была назначена ранее).
$managerrole = $DB->get_record('role', ['shortname' => 'manager']);
if ($managerrole) {
    $assignments = $DB->get_records('role_assignments', [
        'roleid' => $managerrole->id,
        'userid' => $user->id,
    ]);
    foreach ($assignments as $assignment) {
        role_unassign(
            (int) $managerrole->id,
            (int) $user->id,
            (int) $assignment->contextid,
            (string) $assignment->component,
            (int) $assignment->itemid
        );
        cli_writeln("Unassigned 'manager' role from '" . MCP_SERVICE_USERNAME
            . "' (contextid={$assignment->contextid})");
    }
    // 3.1. Прежний скрипт выдавал роли manager право веб-сервисов; возвращаем роль к штатному
    // состоянию (в ядре у manager нет webservice/rest:use — архетипы пусты).
    $managercap = $DB->get_record('role_capabilities', [
        'roleid' => $managerrole->id,
        'contextid' => $sysctx->id,
        'capability' => 'webservice/rest:use',
    ]);
    if ($managercap && (int) $managercap->permission === CAP_ALLOW) {
        assign_capability('webservice/rest:use', CAP_INHERIT, (int) $managerrole->id, $sysctx->id, true);
        cli_writeln("Reverted leftover 'webservice/rest:use' allow on 'manager' role");
    }
}

// 4. Назначаем только роль mcp_service в системном контексте (capability наследуются ниже).
if (!user_has_role_assignment($user->id, $roleid, $sysctx->id)) {
    role_assign($roleid, $user->id, $sysctx->id);
    cli_writeln("Assigned '" . MCP_SERVICE_ROLE_SHORTNAME . "' role to '" . MCP_SERVICE_USERNAME . "'");
}

// 5. Авторизуем пользователя в сервисе 'mcp' и выпускаем постоянный REST-токен.
$service = $DB->get_record('external_services', ['shortname' => 'mcp'], '*', MUST_EXIST);
$wsmanager = new webservice();
if (!$wsmanager->get_ws_authorised_user($service->id, $user->id)) {
    $wsuser = new stdClass();
    $wsuser->externalserviceid = $service->id;
    $wsuser->userid = $user->id;
    $wsmanager->add_ws_authorised_user($wsuser);
    cli_writeln("Authorised '" . MCP_SERVICE_USERNAME . "' for service 'mcp'");
}

$token = $DB->get_record('external_tokens', [
    'userid' => $user->id,
    'externalserviceid' => $service->id,
    'tokentype' => EXTERNAL_TOKEN_PERMANENT,
]);
if (!$token) {
    $tokenstr = \core_external\util::generate_token(
        EXTERNAL_TOKEN_PERMANENT,
        $service,
        $user->id,
        $sysctx
    );
} else {
    $tokenstr = $token->token;
}

cli_writeln("MOODLE_URL=http://localhost:8081");
cli_writeln("MOODLE_TOKEN={$tokenstr}");
cli_writeln("MOODLE_SERVICE=mcp");
