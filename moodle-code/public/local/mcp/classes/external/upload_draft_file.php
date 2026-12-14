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
 * External function to upload a file into the user's draft file area.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\external;

use context_system;
use context_user;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use core_external\external_warnings;

defined('MOODLE_INTERNAL') || die();

/**
 * External function to upload a file into the user's draft file area.
 *
 * The decoded base64 content is validated against a 15 MB limit before anything
 * is written to storage, so oversized payloads are rejected without a file I/O.
 * When the same filename already exists in the given draft item, it is deleted
 * first, which makes repeated uploads of one filename idempotent.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class upload_draft_file extends external_api {
    /**
     * Maximum accepted size of the decoded file content in bytes (15 MB).
     */
    private const MAX_FILESIZE = 15 * 1024 * 1024;

    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'filename' => new external_value(PARAM_FILE, 'The name of the file to store in the draft area'),
            'contentbase64' => new external_value(PARAM_RAW, 'The base64-encoded file content'),
            'draftitemid' => new external_value(
                PARAM_INT,
                'The draft item id to upload into, or 0 to allocate a new one',
                VALUE_DEFAULT,
                0
            ),
        ]);
    }

    /**
     * Returns description of method result value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the file was stored in the draft area'),
            'draftitemid' => new external_value(PARAM_INT, 'The draft item id holding the uploaded file'),
            'filename' => new external_value(PARAM_TEXT, 'The name the file was stored under'),
            'filesize' => new external_value(PARAM_INT, 'Size of the stored file in bytes'),
            'warnings' => new external_warnings(),
        ]);
    }

    /**
     * Decode and store the provided content in the user's draft file area.
     *
     * @param string $filename The name of the file to store in the draft area.
     * @param string $contentbase64 The base64-encoded file content.
     * @param int $draftitemid The draft item id to upload into, or 0 to allocate a new one.
     * @return array The result structure as defined by execute_returns().
     */
    public static function execute(string $filename, string $contentbase64, int $draftitemid = 0): array {
        global $CFG, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'filename' => $filename,
            'contentbase64' => $contentbase64,
            'draftitemid' => $draftitemid,
        ]);
        $filename = trim((string) $params['filename']);
        $draftitemid = (int) $params['draftitemid'];

        require_once($CFG->dirroot . '/lib/filelib.php');

        self::validate_context(context_system::instance());
        // The draft area is the user's private file area: the capability is
        // checked at the user context (its contextlevel is CONTEXT_USER), so
        // non-admin users with the default authenticated role can upload.
        require_capability('moodle/user:manageownfiles', context_user::instance($USER->id));

        if ($filename === '') {
            return self::failure('uploademptyname', 'uploaderror_emptyname');
        }

        $decoded = base64_decode((string) $params['contentbase64'], true);
        if ($decoded === false) {
            return self::failure('uploadinvalidbase64', 'uploaderror_invalidbase64');
        }

        $filesize = strlen($decoded);
        if ($filesize > self::MAX_FILESIZE) {
            return self::failure('uploadfiletoolarge', 'uploaderror_filetoolarge');
        }

        if ($draftitemid <= 0) {
            $draftitemid = file_get_unused_draft_itemid();
        }

        $contextid = context_user::instance($USER->id)->id;
        $fs = get_file_storage();

        // Overwrite support: a file with the same name in this draft item is
        // removed first so that uploading the same filename twice stays
        // idempotent instead of leaving a duplicate in the draft area.
        $existing = $fs->get_area_files(
            $contextid,
            'user',
            'draft',
            $draftitemid,
            'itemid, filepath, filename',
            false
        );
        foreach ($existing as $file) {
            if ($file->get_filename() === $filename) {
                $file->delete();
            }
        }

        try {
            $fs->create_file_from_string([
                'contextid' => $contextid,
                'component' => 'user',
                'filearea' => 'draft',
                'itemid' => $draftitemid,
                'filepath' => '/',
                'filename' => $filename,
            ], $decoded);
        } catch (\Throwable $e) {
            error_log('local_mcp_upload_draft_file storage failure: ' . get_class($e) . ': ' . $e->getMessage());
            return self::failure('uploaddraftsavefailed', 'uploaderror_draftsavefailed');
        }

        return [
            'success' => true,
            'draftitemid' => $draftitemid,
            'filename' => $filename,
            'filesize' => $filesize,
            'warnings' => [],
        ];
    }

    /**
     * Build a fatal failure payload for draft file upload.
     *
     * @param string $warningcode The alphanumeric warning code reported to the caller.
     * @param string $stringkey The lang string key used for the warning message.
     * @return array Failure result matching execute_returns().
     */
    private static function failure(string $warningcode, string $stringkey): array {
        return [
            'success' => false,
            'draftitemid' => 0,
            'filename' => '',
            'filesize' => 0,
            'warnings' => [
                [
                    'warningcode' => $warningcode,
                    'item' => '',
                    'message' => get_string($stringkey, 'local_mcp'),
                ],
            ],
        ];
    }
}
