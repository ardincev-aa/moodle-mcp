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
 * External function to update a single course module in place.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use core_external\external_warnings;
use local_mcp\local\module_updater;
use required_capability_exception;

/**
 * External function to update a single course module in place.
 *
 * The heavy lifting (instance update, chapter sync, idnumber handling and
 * cache rebuild) lives in \local_mcp\local\module_updater::update(); this
 * class only validates the web service payload and shapes the response.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class update_module extends external_api {
    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The id of the course module to update'),
            'name' => new external_value(PARAM_TEXT, 'New activity name', VALUE_DEFAULT, ''),
            'intro' => new external_value(PARAM_RAW, 'New activity description (HTML)', VALUE_DEFAULT, ''),
            'content' => new external_value(
                PARAM_RAW,
                'New content body (page/label content, book chapter text)',
                VALUE_DEFAULT,
                ''
            ),
            'chapters' => new external_multiple_structure(
                new external_single_structure([
                    'title' => new external_value(PARAM_TEXT, 'Chapter title'),
                    'content' => new external_value(PARAM_RAW, 'Chapter content', VALUE_DEFAULT, ''),
                    'subchapter' => new external_value(
                        PARAM_INT,
                        'Chapter depth (0 = top level)',
                        VALUE_DEFAULT,
                        0
                    ),
                ]),
                'Book chapters to sync (book modules only)',
                VALUE_DEFAULT,
                []
            ),
            'externalurl' => new external_value(PARAM_URL, 'External URL (url modules only)', VALUE_DEFAULT, ''),
            'draftitemid' => new external_value(
                PARAM_INT,
                'Draft file id to attach (resource modules only)',
                VALUE_DEFAULT,
                0
            ),
            'display' => new external_value(PARAM_INT, 'Resource display options', VALUE_DEFAULT, 0),
            'idnumber' => new external_value(PARAM_RAW_TRIMMED, 'New course module idnumber', VALUE_DEFAULT, ''),
            'visible' => new external_value(PARAM_INT, 'Visibility (1 = visible, 0 = hidden)', VALUE_DEFAULT, 1),
        ]);
    }

    /**
     * Returns description of method result value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the module was updated'),
            'cmid' => new external_value(PARAM_INT, 'The course module id that was updated (0 on failure)'),
            'action' => new external_value(PARAM_ALPHA, 'Action performed (updated; empty on failure)'),
            'warnings' => new external_warnings(),
        ]);
    }

    /**
     * Update a single course module in place.
     *
     * @param int $cmid The id of the course module to update.
     * @param string $name New activity name.
     * @param string $intro New activity description (HTML).
     * @param string $content New content body.
     * @param array $chapters Book chapters to sync.
     * @param string $externalurl External URL for url modules.
     * @param int $draftitemid Draft file id to attach for resource modules.
     * @param int $display Resource display options.
     * @param string $idnumber New course module idnumber.
     * @param int $visible Visibility (1 = visible, 0 = hidden).
     * @return array The result structure as defined by execute_returns().
     */
    public static function execute(
        int $cmid,
        string $name = '',
        string $intro = '',
        string $content = '',
        array $chapters = [],
        string $externalurl = '',
        int $draftitemid = 0,
        int $display = 0,
        string $idnumber = '',
        int $visible = 1
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'name' => $name,
            'intro' => $intro,
            'content' => $content,
            'chapters' => $chapters,
            'externalurl' => $externalurl,
            'draftitemid' => $draftitemid,
            'display' => $display,
            'idnumber' => $idnumber,
            'visible' => $visible,
        ]);

        // Verify the caller's token before any module lookup so an invalid token
        // never learns whether a course module id exists.
        self::validate_context(\context_system::instance());

        $warnings = [];
        try {
            $result = module_updater::update((int) $params['cmid'], $params, $warnings);
        } catch (required_capability_exception $e) {
            // A capability denial must propagate as a web service fault, not a warning.
            throw $e;
        } catch (\moodle_exception $e) {
            // An unknown cmid (and other recoverable Moodle errors) must not escape
            // the web service as a raw exception.
            debugging(
                'local_mcp_update_module failure for cmid ' . $cmid . ': ' . $e->getMessage(),
                DEBUG_DEVELOPER
            );
            return self::failure($warnings);
        }

        if ($result === false) {
            // Recoverable failure: module_updater already appended the warnings.
            return self::failure($warnings);
        }

        return [
            'success' => true,
            'cmid' => (int) $result['cmid'],
            'action' => (string) $result['action'],
            'warnings' => $warnings,
        ];
    }

    /**
     * Build a failure payload for the update run.
     *
     * @param array $warnings Warning list collected so far; a not-found warning is appended when empty.
     * @return array Failure result matching execute_returns().
     */
    protected static function failure(array $warnings): array {
        if ($warnings === []) {
            $warnings[] = self::warning('updatemodnotfound', '');
        }
        return [
            'success' => false,
            'cmid' => 0,
            'action' => '',
            'warnings' => $warnings,
        ];
    }

    /**
     * Build a single warning entry whose message is the translated warning code.
     *
     * @param string $code The warning code, which is also the lang string key (alphanumeric only).
     * @param string $item Free-form item reference, e.g. the course module id.
     * @return array Warning entry matching external_warnings().
     */
    protected static function warning(string $code, string $item): array {
        return [
            'warningcode' => $code,
            'item' => $item,
            'message' => get_string($code, 'local_mcp'),
        ];
    }
}
