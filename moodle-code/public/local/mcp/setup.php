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
 * Setup wizard for the MCP service account (role mcp_service, WS service, token).
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_mcp\setup\role_manager;

global $DB;

require_login();
$context = context_system::instance();
require_capability('moodle/site:config', $context);

admin_externalpage_setup('local_mcp_setup');
$PAGE->set_url(new moodle_url('/local/mcp/setup.php'));
$PAGE->set_title(get_string('setuppagetitle', 'local_mcp'));
$PAGE->set_heading(get_string('setuppagetitle', 'local_mcp'));

$token = null;
$notices = [];
$errors = [];
$iprestriction = '';

if (data_submitted() && confirm_sesskey()) {
    $action = required_param('action', PARAM_ALPHA);
    if ($action === 'syncrole') {
        role_manager::ensure_role(true);
        $notices[] = get_string('setuprolesynced', 'local_mcp');
    } else if ($action === 'enablews') {
        role_manager::enable_webservices_and_rest();
        $notices[] = get_string('setupwsenabled', 'local_mcp');
    } else if ($action === 'provision') {
        $username = optional_param('username', 'mcp_service', PARAM_USERNAME);
        $rotatetoken = optional_param('rotatetoken', 0, PARAM_BOOL);
        // Raw input is accepted only because validate_iprestriction() enforces a strict whitelist.
        $iprestriction = optional_param('iprestriction', '', PARAM_RAW);
        $ipvalid = true;
        try {
            $iprestriction = role_manager::validate_iprestriction($iprestriction);
        } catch (\invalid_parameter_exception $e) {
            $ipvalid = false;
            $detail = trim((string) $e->debuginfo);
            $errors[] = get_string('setupiprestrictioninvalid', 'local_mcp')
                . ': ' . s($e->getMessage())
                . ($detail === '' ? '' : ' (' . s($detail) . ')');
        }
        if ($ipvalid) {
            role_manager::enable_webservices_and_rest();
            $result = role_manager::ensure_service_user($username, 'mcp', $rotatetoken, $iprestriction);
            $token = $result['token'];
            $notices[] = get_string('setupprovisioned', 'local_mcp', $result['username'])
                . ($result['created'] ? get_string('setupcreated', 'local_mcp') : '')
                . ($result['token_rotated'] ? get_string('setuptokenrotated', 'local_mcp') : '');
        }
    } else {
        $notices[] = get_string('setupunknownaction', 'local_mcp');
    }
}

$diagnostics = role_manager::run_diagnostics();
if ($iprestriction === '' && !data_submitted()) {
    $tokenuserid = $diagnostics['user_and_token']['userid'];
    if ($tokenuserid !== null) {
        $storedtoken = $DB->get_record('external_tokens', [
            'userid' => $tokenuserid,
            'tokentype' => EXTERNAL_TOKEN_PERMANENT,
        ], 'iprestriction', IGNORE_MISSING);
        if ($storedtoken) {
            $iprestriction = (string) $storedtoken->iprestriction;
        }
    }
}

echo $OUTPUT->header();

foreach ($errors as $error) {
    echo \core\notification::error($error);
}
foreach ($notices as $notice) {
    echo \core\notification::success($notice);
}

if ($token !== null) {
    $envblock = 'MOODLE_URL=' . $CFG->wwwroot . "\n"
        . 'MOODLE_TOKEN=' . $token . "\n"
        . 'MOODLE_SERVICE=mcp';
    $banner = html_writer::start_div('local-mcp-token-banner')
        . html_writer::tag('p', get_string('setupservicetokenintro', 'local_mcp'))
        . html_writer::tag('pre', s($envblock), [
            'class' => 'bg-light p-2 border rounded text-break',
            'style' => 'white-space: pre-wrap;',
        ])
        . html_writer::tag('p', get_string('setupenvblock', 'local_mcp'), ['class' => 'mb-0'])
        . html_writer::end_div();
    echo \core\notification::warning($banner);
}

// Diagnostics table.
echo $OUTPUT->heading(get_string('setupdiagnostics', 'local_mcp'), 3);

$ok = html_writer::span(get_string('setupstatusok', 'local_mcp'), 'badge badge-success');
$warn = html_writer::span(get_string('setupstatuswarning', 'local_mcp'), 'badge badge-warning');
$err = html_writer::span(get_string('setupstatuserror', 'local_mcp'), 'badge badge-danger');

$rows = [
    [
        get_string('setupcheckwebservices', 'local_mcp'),
        $diagnostics['enablewebservices'] ? $ok : $err,
    ],
    [
        get_string('setupcheckrestprotocol', 'local_mcp'),
        $diagnostics['rest_protocol'] ? $ok : $err,
    ],
    [
        get_string('setupcheckserviceenabled', 'local_mcp'),
        $diagnostics['service_enabled'] ? $ok : $err,
    ],
];

$caps = $diagnostics['role_capabilities'];
$capshasextra = !empty($caps['extra']);
$capsstatus = ($caps['assigned'] === $caps['total'] && !$capshasextra)
    ? $ok
    : ($caps['assigned'] > 0 ? $warn : $err);
$capsdetail = $caps['assigned'] . '/' . $caps['total'];
if ($caps['missing']) {
    $capsdetail .= html_writer::empty_tag('br')
        . html_writer::tag('small', s(implode(', ', $caps['missing'])), ['class' => 'text-break d-block']);
}
if (!empty($caps['extra'])) {
    $capsdetail .= html_writer::empty_tag('br')
        . html_writer::tag('small', s(get_string('setuproleextras', 'local_mcp', implode(', ', $caps['extra']))), [
            'class' => 'text-break d-block',
        ]);
}
$rows[] = [get_string('setupcheckrolecapabilities', 'local_mcp'), $capsstatus . ' ' . $capsdetail];

$ut = $diagnostics['user_and_token'];
$utstatus = ($ut['authorised'] && $ut['has_valid_token']) ? $ok : $warn;
$yesno = static function (bool $flag): string {
    return get_string($flag ? 'yes' : 'no');
};
$utdetail = ($ut['userid'] === null
        ? get_string('setupusernotfound', 'local_mcp')
        : get_string('setupuseridlabel', 'local_mcp', $ut['userid']))
    . ', ' . get_string('setupauthorisedlabel', 'local_mcp', $yesno((bool) $ut['authorised']))
    . ', ' . get_string('setupvalidtokenlabel', 'local_mcp', $yesno((bool) $ut['has_valid_token']));
$rows[] = [
    get_string('setupcheckuserandtoken', 'local_mcp'),
    $utstatus . ' ' . html_writer::tag('small', $utdetail),
];

$table = new html_table();
$table->head = [get_string('setupcolcheck', 'local_mcp'), get_string('setupcolstatus', 'local_mcp')];
$table->data = $rows;
echo html_writer::start_div('table-responsive');
echo html_writer::table($table);
echo html_writer::end_div();

// Actions.
$actionurl = new moodle_url('/local/mcp/setup.php');
$sesskeyfield = html_writer::empty_tag('input', [
    'type' => 'hidden',
    'name' => 'sesskey',
    'value' => sesskey(),
]);

$syncurl = new moodle_url('/local/mcp/setup.php', ['action' => 'syncrole']);
$syncconfirm = get_string('setupconfirmsyncrole', 'local_mcp');
echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => $syncurl,
    'class' => 'singlebutton mt-3 mw-100',
]);
echo $sesskeyfield;
echo html_writer::empty_tag('input', [
    'type' => 'submit',
    'class' => 'btn btn-secondary text-wrap',
    'style' => 'white-space: normal; max-width: 100%;',
    'value' => get_string('setupsyncrole', 'local_mcp'),
    'data-confirmation-content' => $syncconfirm,
    'data-confirmation' => 'modal',
]);
echo html_writer::end_tag('form');

echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => $actionurl,
    'class' => 'mt-3 mw-100',
]);
echo $sesskeyfield;
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'provision']);
echo html_writer::start_div('row g-3 align-items-end');

echo html_writer::start_div('col-12 col-md-6 col-lg-4');
echo html_writer::start_div('form-group mb-0');
echo html_writer::label(get_string('setupusernamelabel', 'local_mcp'), 'mcpusername', false, [
    'class' => 'form-label',
]);
echo html_writer::empty_tag('input', [
    'type' => 'text',
    'name' => 'username',
    'id' => 'mcpusername',
    'value' => 'mcp_service',
    'class' => 'form-control',
]);
echo html_writer::end_div();
echo html_writer::end_div();

echo html_writer::start_div('col-12 col-md-6 col-lg-4');
echo html_writer::start_div('form-group mb-0');
echo html_writer::label(get_string('setupiprestrictionlabel', 'local_mcp'), 'mcpiptestriction', false, [
    'class' => 'form-label',
]);
echo html_writer::empty_tag('input', [
    'type' => 'text',
    'name' => 'iprestriction',
    'id' => 'mcpiptestriction',
    'value' => s($iprestriction),
    'class' => 'form-control',
]);
echo html_writer::end_div();
echo html_writer::end_div();

echo html_writer::start_div('col-12 col-lg-4');
echo html_writer::start_div(
    'form-group mb-0 d-flex flex-column flex-sm-row flex-wrap align-items-sm-center gap-3 mw-100',
    ['style' => 'min-width: 0;']
);
echo html_writer::start_div('form-check mb-0 text-break', ['style' => 'min-width: 0;']);
echo html_writer::checkbox('rotatetoken', 1, false, get_string('setuprotatetoken', 'local_mcp'), [
    'class' => 'form-check-input',
    'id' => 'mcpRotateToken',
    'data-confirm' => get_string('setupconfirmrotate', 'local_mcp'),
]);
echo html_writer::end_div();
echo html_writer::empty_tag('input', [
    'type' => 'submit',
    'class' => 'btn btn-primary text-wrap',
    'style' => 'white-space: normal; max-width: 100%;',
    'value' => get_string('setupprovisionbutton', 'local_mcp'),
]);
echo html_writer::end_div();
echo html_writer::end_div();

echo html_writer::end_div();
echo html_writer::end_tag('form');

echo $OUTPUT->footer();
