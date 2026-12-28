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
 * CLI setup of the MCP service account (role mcp_service, WS service, token).
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
if (!defined('MOODLE_INTERNAL')) {
    define('CLI_SCRIPT', true);
    require(__DIR__ . '/../../../config.php');
}
// phpcs:enable
require_once($CFG->libdir . '/clilib.php');

$help = <<<EOT
Sets up the Moodle MCP service account: enables web services and the REST
protocol, creates the mcp_service role with its minimal capability set,
creates the service user, authorises it in the web service and issues a
permanent REST token (printed once, never stored).

Options:
  --username       Service user name (default: mcp_service)
  --service        External service shortname (default: mcp)
  --rotate-token   Delete the existing permanent token and issue a new one
  --iprestriction  Allowed IP address/subnet for the token (omit to keep; empty clears)
  --validuntil     Token expiry unix timestamp, 0 = never (omit to keep)
  --check          Only report the current setup state (no changes)
  --show-token     Print the issued token to stdout (default: masked)
  --token-file     Write the issued token to a file with 0600 permissions
  -h, --help       Print this help

Example:
  php local/mcp/cli/setup_service_user.php --username=mcp_service --check

EOT;

[$options, $unrecognized] = cli_get_params(
    [
        'username' => 'mcp_service',
        'service' => 'mcp',
        'rotate-token' => false,
        'iprestriction' => '',
        'validuntil' => 0,
        'check' => false,
        'show-token' => false,
        'token-file' => '',
        'help' => false,
    ],
    [
        'rotate-token' => 'rotate-token',
        'check' => 'check',
        'show-token' => 'show-token',
        'token-file' => 'token-file',
        'help' => 'help',
    ]
);

if ($unrecognized) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error(get_string('cliunknowoption', 'admin', $unrecognized));
}

if ($options['help']) {
    echo $help;
    exit(0);
}

$username = (string) $options['username'];
$service = (string) $options['service'];

$iprestrictionprovided = false;
$validuntilprovided = false;
foreach ($_SERVER['argv'] ?? [] as $arg) {
    if ($arg === '--iprestriction' || str_starts_with((string) $arg, '--iprestriction=')) {
        $iprestrictionprovided = true;
    }
    if ($arg === '--validuntil' || str_starts_with((string) $arg, '--validuntil=')) {
        $validuntilprovided = true;
    }
}

if ($options['check']) {
    $diag = \local_mcp\setup\role_manager::run_diagnostics($username, $service);
    cli_writeln('Web services enabled: ' . ($diag['enablewebservices'] ? 'OK' : 'FAIL'));
    cli_writeln('REST protocol enabled: ' . ($diag['rest_protocol'] ? 'OK' : 'FAIL'));
    cli_writeln('Service enabled: ' . ($diag['service_enabled'] ? 'OK' : 'FAIL'));
    cli_writeln('Role capabilities: ' . $diag['role_capabilities']['assigned'] . '/'
        . $diag['role_capabilities']['total']);
    foreach ($diag['role_capabilities']['missing'] as $missingcap) {
        cli_writeln('  missing: ' . $missingcap);
    }
    cli_writeln('Service user: ' . ($diag['user_and_token']['userid'] ?? 'not found'));
    cli_writeln('User authorised in service: ' . ($diag['user_and_token']['authorised'] ? 'OK' : 'FAIL'));
    cli_writeln('Valid permanent token: ' . ($diag['user_and_token']['has_valid_token'] ? 'OK' : 'FAIL'));
    exit(0);
}

$wsstate = \local_mcp\setup\role_manager::enable_webservices_and_rest();
cli_writeln('Web services enabled: ' . ($wsstate['enablewebservices'] ? 'OK' : 'FAIL'));
cli_writeln('REST protocol enabled: ' . ($wsstate['rest_protocol'] ? 'OK' : 'FAIL'));
cli_writeln('Service enabled: ' . ($wsstate['service_enabled'] ? 'OK' : 'FAIL'));

$roleid = \local_mcp\setup\role_manager::ensure_role();
cli_writeln("Role '" . \local_mcp\setup\role_manager::ROLE_SHORTNAME . "' ready (id={$roleid})");

$result = \local_mcp\setup\role_manager::ensure_service_user(
    $username,
    $service,
    (bool) $options['rotate-token'],
    $iprestrictionprovided ? (string) $options['iprestriction'] : null,
    $validuntilprovided ? (int) $options['validuntil'] : null
);
cli_writeln("Service user '{$result['username']}' ready (id={$result['userid']}"
    . ($result['created'] ? ', created' : '') . ')');
cli_writeln('Token rotated: ' . ($result['token_rotated'] ? 'yes' : 'no'));

cli_writeln('');
cli_writeln('MOODLE_URL=' . $CFG->wwwroot);
cli_writeln('MOODLE_SERVICE=' . $service);

// A permanent service token is a secret: never print it by default. Write it to a
// 0600 file (--token-file) or opt in to printing it (--show-token) explicitly.
$tokenfile = (string) $options['token-file'];
$showtoken = (bool) $options['show-token'];
if ($tokenfile !== '') {
    $previousumask = umask(0077);
    $written = file_put_contents($tokenfile, $result['token'] . "\n", LOCK_EX);
    umask($previousumask);
    if ($written === false) {
        cli_error('Could not write the token file: ' . $tokenfile);
    }
    if (!chmod($tokenfile, 0600)) {
        cli_error('Could not set permissions 0600 on the token file: ' . $tokenfile);
    }
    cli_writeln('MOODLE_TOKEN written to ' . $tokenfile . ' (permissions 0600)');
} else if ($showtoken) {
    cli_writeln('MOODLE_TOKEN=' . $result['token']);
} else {
    cli_writeln('MOODLE_TOKEN=*** (masked; use --show-token or --token-file to reveal)');
}
