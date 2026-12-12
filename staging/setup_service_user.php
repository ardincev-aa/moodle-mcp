<?php
define('CLI_SCRIPT', true);
require('/var/www/moodle/config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/webservice/lib.php');

$username = 'mcp_service';
$user = $DB->get_record('user', ['username' => $username, 'deleted' => 0]);

if (!$user) {
    $newuser = new stdClass();
    $newuser->username   = $username;
    $newuser->password   = hash_internal_user_password('McpService123!');
    $newuser->firstname  = 'MCP';
    $newuser->lastname   = 'Service';
    $newuser->email      = 'mcp_service@example.com';
    $newuser->lang       = 'ru';
    $newuser->confirmed  = 1;
    $newuser->mnethostid = $CFG->mnet_localhost_id;
    $userid = user_create_user($newuser, false, false);
    $user = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
    cli_writeln("Created user '{$username}' (id={$user->id}, lang=ru)");
} else {
    cli_writeln("User '{$username}' already exists (id={$user->id})");
}

// Назначаем роль Manager (Управляющий) в системном контексте (не суперадмин).
$sysctx = context_system::instance();
$managerrole = $DB->get_record('role', ['shortname' => 'manager'], '*', MUST_EXIST);
role_assign($managerrole->id, $user->id, $sysctx->id);
assign_capability('webservice/rest:use', CAP_ALLOW, $managerrole->id, $sysctx->id, true);
cli_writeln("Assigned 'manager' role to '{$username}'");

// Авторизуем пользователя в сервисе 'mcp' и выпускаем постоянный REST-токен.
$service = $DB->get_record('external_services', ['shortname' => 'mcp'], '*', MUST_EXIST);
$wsmanager = new webservice();
if (!$wsmanager->get_ws_authorised_user($service->id, $user->id)) {
    $wsuser = new stdClass();
    $wsuser->externalserviceid = $service->id;
    $wsuser->userid = $user->id;
    $wsmanager->add_ws_authorised_user($wsuser);
    cli_writeln("Authorised '{$username}' for service 'mcp'");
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
