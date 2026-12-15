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

namespace local_mcp\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use core_external\external_warnings;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/lib.php');

/**
 * Web service function to find an existing course category by name or create it.
 *
 * The operation is idempotent: calling it twice with the same (name, parentname) pair
 * returns the same category record instead of creating a duplicate. Name comparison is
 * performed in PHP (not SQL) so behaviour stays identical on both PostgreSQL and MySQL.
 * Exact raw-name matches win first; a second pass then mimics the utf8mb4_unicode_ci
 * collation used by MySQL in production (case-insensitive, trailing spaces ignored,
 * U+00A0 treated as a space, punctuation still significant).
 * Category creation goes through \core_course_category::create() which runs all core
 * validation, events and grade/competency hooks for us.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class find_or_create_category extends external_api {
    /**
     * Capability required to read the category tree. Checked before any query so that
     * users without permission cannot probe which categories exist on the site.
     */
    protected const MANAGE_CAPABILITY = 'moodle/category:manage';

    /** @return external_function_parameters Function parameters definition. */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'name' => new external_value(PARAM_TEXT, 'Name of the category to find or create'),
            'parentname' => new external_value(
                PARAM_TEXT,
                'Exact name of an existing parent category; empty string means a top-level category',
                VALUE_DEFAULT,
                '',
            ),
        ]);
    }

    /** @return external_single_structure Function result structure. */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the category was found or created without fatal errors'),
            'categoryid' => new external_value(
                PARAM_INT,
                'ID of the existing or newly created course category (mdl_course_categories.id)',
            ),
            'created' => new external_value(PARAM_BOOL, 'True when a brand new category row was inserted'),
            'warnings' => new external_warnings(),
        ]);
    }

    /**
     * Find an existing course category by name, or create it under the given parent.
     *
     * @param string $name Category name to look up / create.
     * @param string $parentname Exact name of an existing parent category ('' = top level).
     * @return array {success, categoryid, created, warnings}
     */
    public static function execute(string $name, string $parentname = ''): array {
        global $DB;

        self::validate_parameters(self::execute_parameters(), [
            'name' => (string) $name,
            'parentname' => (string) $parentname,
        ]);

        $name = self::canonical_name($name);
        $parentname = self::canonical_name($parentname);

        if ($name === '') {
            return self::failure('categoryemptyname', 'name', get_string('categoryerror_emptyname', 'local_mcp'));
        }

        try {
            // Permission gate first: a user who cannot manage categories must not learn
            // whether some category name already exists on this site. This check therefore
            // happens before any database read.
            $systemcontext = \context_system::instance();
            self::validate_context($systemcontext);
            require_capability(self::MANAGE_CAPABILITY, $systemcontext);

            // One table read is reused for both the parent lookup and the idempotency check.
            // Matching happens in PHP (not SQL) so behaviour is identical on PostgreSQL/MySQL.
            $allcategories = $DB->get_records('course_categories', null, 'sortorder ASC');

            $parentcat = null;
            if ($parentname !== '') {
                // Pass 1: an exact raw-name match always wins over a collation-equivalent one.
                $parentrow = null;
                foreach ($allcategories as $row) {
                    if (trim((string) $row->name) === $parentname) {
                        $parentrow = $row;
                        break;
                    }
                }

                // Pass 2: fall back to the collation-equivalent comparison.
                if ($parentrow === null) {
                    $parentkey = self::category_name_key($parentname);
                    foreach ($allcategories as $row) {
                        if (self::category_name_key((string) $row->name) === $parentkey) {
                            $parentrow = $row;
                            break;
                        }
                    }
                }

                if ($parentrow !== null) {
                    $parentcat = \core_course_category::get((int) $parentrow->id, IGNORE_MISSING);
                }

                if ($parentcat === null) {
                    return self::failure(
                        'parentnotfound',
                        'parentname',
                        get_string('categoryerror_parentnotfound', 'local_mcp'),
                    );
                }

                // A new child category is created inside the parent, so the capability is
                // re-checked on the parent context as well.
                $parentcontext = $parentcat->get_context();
                self::validate_context($parentcontext);
                require_capability(self::MANAGE_CAPABILITY, $parentcontext);
            }

            // Resolve the target category by exact (name, parent) pair.
            $parentid = $parentcat !== null ? (int) $parentcat->id : 0;

            // Pass 1: exact raw-name match within the requested parent.
            $targetrow = null;
            foreach ($allcategories as $row) {
                if ((int) $row->parent === $parentid && trim((string) $row->name) === $name) {
                    $targetrow = $row;
                    break;
                }
            }

            // Pass 2: collation-equivalent match, only when no exact match was found.
            if ($targetrow === null) {
                $targetkey = self::category_name_key($name);
                foreach ($allcategories as $row) {
                    if (
                        (int) $row->parent === $parentid
                            && self::category_name_key((string) $row->name) === $targetkey
                    ) {
                        $targetrow = $row;
                        break;
                    }
                }
            }

            if ($targetrow !== null) {
                return [
                    'success' => true,
                    'categoryid' => (int) $targetrow->id,
                    'created' => false,
                    'warnings' => [],
                ];
            }

            // Not found: create it. core_course_category::create() handles validation,
            // visibility defaults and category events internally.
            try {
                $newcategory = \core_course_category::create((object) [
                    'name' => $name,
                    'parent' => $parentid,
                    'description' => '',
                    'visible' => 1,
                ]);
            } catch (\moodle_exception $e) {
                // Moodle exceptions carry sanitized, user-facing messages.
                error_log('MCPFindOrCreateCategory creation failure: ' . get_class($e) . ': "'
                    . $e->getMessage() . '" @ ' . $e->getFile() . ':' . $e->getLine());
                return self::failure(
                    'categorycreatefailed',
                    'name',
                    get_string('categoryerror_createfailed', 'local_mcp'),
                );
            }

            return [
                'success' => true,
                'categoryid' => (int) $newcategory->id,
                'created' => true,
                'warnings' => [],
            ];
        } catch (\dml_exception $e) {
            // Database failures may contain SQL and data: log the details, expose a generic message.
            error_log('MCPFindOrCreateCategory DB failure: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            return self::failure('categorydb', 'category', get_string('categoryerror_db', 'local_mcp'));
        } catch (\moodle_exception $e) {
            // Context/capability failures surface as controlled warnings instead of raw exceptions.
            error_log('MCPFindOrCreateCategory Moodle exception: ' . $e->getMessage());
            return self::failure(
                'categoryaccessdenied',
                'name',
                get_string('categoryerror_accessdenied', 'local_mcp'),
            );
        }
    }

    /**
     * Canonicalise a category name before lookup and creation.
     *
     * The stored name is normalised (NBSP/zero-width/BOM folded to plain spaces,
     * internal whitespace runs collapsed to a single space, trimmed) so that a
     * caller-supplied variant such as " qa  wiki stage " resolves to the existing
     * "QA Wiki Stage" row instead of creating a duplicate (issue #41). The same
     * canonical form is what core_course_category::create() persists, keeping the
     * stored value and the deduplication key consistent.
     *
     * @param string $name Raw category name.
     * @return string Canonical name, or an empty string when nothing remains.
     */
    protected static function canonical_name(string $name): string {
        $name = str_replace(["\u{00A0}", "\u{200B}", "\u{FEFF}"], ' ', $name);
        $name = preg_replace('/\s+/u', ' ', $name);
        return trim((string) $name);
    }

    /**
     * Normalise a category name to the equality semantics of utf8mb4_unicode_ci.
     *
     * Verified on MySQL 8.4.13 against the collation of mdl_course_categories.name
     * (utf8mb4_unicode_ci): equality ignores case and trailing spaces (PAD SPACE) and
     * treats U+00A0 (NBSP) as a space, while punctuation, internal whitespace and all
     * other characters remain significant ('C' != 'C++', 'e2e-staging' != 'e2e_staging').
     * PostgreSQL 17 compares case-sensitively, so folding happens in PHP for parity.
     *
     * @param string $name Raw category name.
     * @return string Comparison key matching the production collation.
     * @see \local_mcp\content_helper::collation_key()
     */
    protected static function category_name_key(string $name): string {
        return \local_mcp\content_helper::collation_key($name);
    }

    /**
     * Build a failed result carrying a single warning.
     *
     * @param string $code Warning code, alphanumeric only (external_warnings() PARAM_ALPHANUM).
     * @param string $item Name of the item the warning relates to.
     * @param string $message Human readable message explaining the warning.
     * @return array Result payload with success=false and zeroed identifiers.
     */
    protected static function failure(string $code, string $item, string $message): array {
        return [
            'success' => false,
            'categoryid' => 0,
            'created' => false,
            'warnings' => [['warningcode' => $code, 'item' => $item, 'message' => $message]],
        ];
    }
}
