<?php
// This file is part of Moodle - http://moodle.org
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

namespace local_mcp;

use core_external\external_api;
use core_external\tests\externallib_testcase;
use local_mcp\content_helper;
use local_mcp\external\find_or_create_category;

defined('MOODLE_INTERNAL') || die();

/**
 * Integration tests for local_mcp: find_or_create_category web service and category collation dedup.
 *
 * @package    local_mcp
 * @category   test
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(find_or_create_category::class)]
final class category_test extends externallib_testcase {
    /**
     * Test find_or_create_category is idempotent: creating the same named category twice
     * returns the identical categoryid with created=true only on the first call, and no
     * duplicate rows are stored in the database.
     */
    public function test_find_or_create_category_idempotent(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // First call creates the category (created=true).
        $first = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Integration Category')
        );
        $this->assertTrue($first['success']);
        $this->assertTrue((bool) $first['created'], 'First call must create the category.');
        $categoryid = (int) $first['categoryid'];

        // Second call with identical name + empty parent must find, not duplicate.
        $second = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Integration Category')
        );
        $this->assertTrue($second['success']);
        $this->assertFalse((bool) $second['created'], 'Second call must not recreate the category.');
        $this->assertSame($categoryid, (int) $second['categoryid']);

        // Exactly one top-level row with this name exists in the DB.
        $rows = $DB->get_records_select('course_categories', 'name = ?', ['MCP Integration Category']);
        $this->assertCount(1, $rows, 'Category must exist exactly once regardless of call count.');
    }


    /**
     * Test find_or_create_category resolves a child under an explicitly named parent and
     * reports a structured failure with the 'parentnotfound' warning code when the requested
     * parent does not exist.
     */
    public function test_find_or_create_category_with_parent(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // Create the parent category first so it exists for lookup.
        $parent = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Parent Category')
        );
        $this->assertTrue($parent['success']);
        $parentid = (int) $parent['categoryid'];

        // Child resolves under the parent.
        $child = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Child Category', 'MCP Parent Category')
        );
        $this->assertTrue($child['success']);
        $parentidofchild = (int) $DB->get_field('course_categories', 'parent', ['id' => (int) $child['categoryid']]);
        $this->assertSame(
            $parentid,
            $parentidofchild,
            'Child category must be stored under the resolved parent.'
        );

        // A non-existent parent produces a structured failure with 'parentnotfound'.
        $missing = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Child Category', 'No Such Parent')
        );
        $this->assertFalse((bool) $missing['success']);
        $codes = array_column($missing['warnings'], 'warningcode');
        $this->assertContains('parentnotfound', (array) $codes);
    }


    /**
     * Test find_or_create_category refuses callers lacking moodle/category:manage: neither an
     * existing category name nor creation is allowed, so the caller cannot probe or create rows.
     */
    public function test_find_or_create_category_requires_capability(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // An existing category that the unprivileged user must not be able to resolve.
        $existing = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Secret Category')
        );
        $this->assertTrue($existing['success']);
        $existingid = (int) $existing['categoryid'];

        // Role that explicitly prevents moodle/category:manage at system context.
        $roleid = $this->getDataGenerator()->create_role(['shortname' => 'mcpnocatmanage']);
        $systemcontext = \context_system::instance();
        \assign_capability('moodle/category:manage', CAP_PREVENT, $roleid, $systemcontext->id);

        $user = $this->getDataGenerator()->create_user();
        \role_assign($roleid, $user->id, $systemcontext->id);
        // A second role assignment is not needed: authenticated users may read the site,
        // but the prevented capability blocks both lookup and creation.
        $this->setUser($user);

        // Probing an existing category name must fail without disclosing its id.
        $found = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Secret Category')
        );
        $this->assertFalse($found['success']);
        $this->assertSame(0, (int) $found['categoryid']);
        $this->assertFalse((bool) $found['created']);
        $this->assertSame('categoryaccessdenied', $found['warnings'][0]['warningcode']);

        // Attempting to create a new category must also be denied and must not insert a row.
        $created = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Forbidden New Category')
        );
        $this->assertFalse($created['success']);
        $this->assertSame(0, (int) $created['categoryid']);
        $this->assertFalse((bool) $created['created']);
        $this->assertSame('categoryaccessdenied', $created['warnings'][0]['warningcode']);
        $this->assertFalse(
            $DB->record_exists('course_categories', ['name' => 'MCP Forbidden New Category']),
            'A denied caller must not create categories.'
        );
        $this->assertTrue(
            $DB->record_exists('course_categories', ['id' => $existingid]),
            'The existing category must remain untouched.'
        );
    }


    /**
     * Issue #20: a repeat find_or_create_category call whose name differs only
     * in case must resolve the existing category instead of creating a duplicate,
     * including when the parent is referenced by a case-variant name.
     */
    public function test_find_or_create_category_case_insensitive(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // 1. First call creates the category (created=true).
        $first = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('E2E-Staging-MySQL84')
        );
        $this->assertTrue($first['success']);
        $this->assertTrue((bool) $first['created'], 'First call must create the category.');
        $categoryid = (int) $first['categoryid'];

        // 2. Repeat call with the same name in a different case must find, not duplicate.
        $second = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('e2e-staging-mysql84')
        );
        $this->assertTrue($second['success']);
        $this->assertFalse((bool) $second['created'], 'A case-variant name must not recreate the category.');
        $this->assertSame(
            $categoryid,
            (int) $second['categoryid'],
            'A case-variant category name must resolve to the existing category.'
        );

        // 3. A child resolves its parent by a case-variant name.
        $child = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('Child Cat', 'e2e-staging-mysql84')
        );
        $this->assertTrue($child['success']);
        $parentidofchild = (int) $DB->get_field('course_categories', 'parent', ['id' => (int) $child['categoryid']]);
        $this->assertSame(
            $categoryid,
            $parentidofchild,
            'Child category must be stored under the parent resolved by a case-variant name.'
        );

        // 4. Exactly one top-level row carries the name, regardless of case.
        $matches = 0;
        foreach ($DB->get_records('course_categories', ['parent' => 0]) as $row) {
            if (mb_strtolower(trim((string) $row->name)) === 'e2e-staging-mysql84') {
                $matches++;
            }
        }
        $this->assertSame(1, $matches, 'Exactly one top-level category must carry the name regardless of case.');
    }


    /**
     * Issue #33: find_or_create_category must use the equality semantics of the production
     * collation (MySQL 8.4, utf8mb4_unicode_ci) instead of raw byte equality.
     *
     * Collation-equivalent names (case, trailing spaces, NBSP instead of a space) must
     * resolve the existing category, while punctuation stays significant: 'C' and 'C++'
     * are two different categories on MySQL and must stay two categories here as well.
     */
    public function test_find_or_create_category_collation_equivalence(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // 1. First call creates the category (created=true).
        $first = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('Collation Probe Category')
        );
        $this->assertTrue($first['success']);
        $this->assertTrue((bool) $first['created'], 'First call must create the category.');
        $categoryid = (int) $first['categoryid'];

        // 2-4. Collation-equivalent variants must resolve the existing category.
        $variants = [
            'case' => 'collation probe category',
            'trailing spaces' => 'Collation Probe Category   ',
            'non-breaking space' => "Collation\u{00A0}Probe Category",
        ];
        foreach ($variants as $label => $variant) {
            $result = external_api::clean_returnvalue(
                find_or_create_category::execute_returns(),
                find_or_create_category::execute($variant)
            );
            $this->assertTrue($result['success'], "Variant '{$label}' must succeed.");
            $this->assertFalse((bool) $result['created'], "Variant '{$label}' must not recreate the category.");
            $this->assertSame(
                $categoryid,
                (int) $result['categoryid'],
                "Variant '{$label}' must resolve to the existing category."
            );
        }

        // 5. Punctuation is significant: 'C' and 'C++' must remain two different categories.
        $singlechar = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('C')
        );
        $this->assertTrue($singlechar['success']);
        $this->assertTrue((bool) $singlechar['created'], "'C' must be created.");

        $punctuated = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('C++')
        );
        $this->assertTrue($punctuated['success']);
        $this->assertTrue((bool) $punctuated['created'], "'C++' must not reuse the 'C' category.");
        $this->assertNotSame(
            (int) $singlechar['categoryid'],
            (int) $punctuated['categoryid'],
            "'C' and 'C++' must be stored as two different categories."
        );

        // 6. Exactly one top-level row carries the canonical name, regardless of case.
        $matches = 0;
        foreach ($DB->get_records('course_categories', ['parent' => 0]) as $row) {
            if (mb_strtolower(trim((string) $row->name)) === 'collation probe category') {
                $matches++;
            }
        }
        $this->assertSame(1, $matches, 'Exactly one top-level category must carry the name regardless of case.');
    }


    /**
     * Issue #41: a name with leading/trailing and doubled internal whitespace
     * must resolve to an existing category instead of creating a duplicate,
     * and the canonical (whitespace-collapsed) name must be the one stored.
     */
    public function test_find_or_create_category_whitespace_normalisation(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        // 1. Create the category with a canonical name.
        $first = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('QA Wiki Stage')
        );
        $this->assertTrue($first['success']);
        $this->assertTrue((bool) $first['created'], 'First call must create the category.');
        $categoryid = (int) $first['categoryid'];

        // 2. A whitespace-heavy variant must find the existing row, not duplicate it.
        $second = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute(' qa  wiki stage ')
        );
        $this->assertTrue($second['success']);
        $this->assertFalse((bool) $second['created'], 'A whitespace-variant name must not recreate the category.');
        $this->assertSame(
            $categoryid,
            (int) $second['categoryid'],
            'A whitespace-variant category name must resolve to the existing category.'
        );

        // 3. The stored name must be canonical (no doubled/edge whitespace).
        $storedname = (string) $DB->get_field('course_categories', 'name', ['id' => $categoryid]);
        $this->assertSame('QA Wiki Stage', $storedname, 'The stored name must keep its canonical form.');

        // 4. Creating a new category through a whitespace-heavy name stores the
        // canonical form, so later lookups stay consistent.
        $third = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('  New   Docs  Category  ')
        );
        $this->assertTrue($third['success']);
        $this->assertTrue((bool) $third['created'], 'A brand-new category must be created.');
        $storednew = (string) $DB->get_field('course_categories', 'name', ['id' => (int) $third['categoryid']]);
        $this->assertSame('New Docs Category', $storednew, 'A created category must be stored in canonical form.');

        // 5. Exactly one top-level row matches the canonical name.
        $matches = 0;
        foreach ($DB->get_records('course_categories', ['parent' => 0]) as $row) {
            if (\local_mcp\content_helper::collation_key((string) $row->name) === 'qa wiki stage') {
                $matches++;
            }
        }
        $this->assertSame(1, $matches, 'Exactly one top-level category must match after whitespace folding.');
    }

    /**
     * Test find_or_create_category rejects an empty (whitespace only) name before any lookup.
     */
    public function test_find_or_create_category_empty_name(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $result = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('   ')
        );
        $this->assertFalse((bool) $result['success']);
        $this->assertSame(0, (int) $result['categoryid']);
        $this->assertFalse((bool) $result['created']);
        $this->assertSame('categoryemptyname', $result['warnings'][0]['warningcode']);
    }

    /**
     * Test the parent and child lookups resolve the same row through the exact SQL path and
     * through the collation fallback, so a case difference never creates a duplicate.
     */
    public function test_find_or_create_category_parent_lookup_case_insensitive(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();

        $parent = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Parent Collation')
        );
        $this->assertTrue($parent['success']);
        $parentid = (int) $parent['categoryid'];

        // Exact-case parent name: the narrowed SQL lookup resolves the existing parent.
        $child = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Child Exact', 'MCP Parent Collation')
        );
        $this->assertTrue($child['success']);
        $this->assertSame(
            $parentid,
            (int) $DB->get_field('course_categories', 'parent', ['id' => (int) $child['categoryid']])
        );

        // Lower-case parent name: only the collation fallback can match it.
        $collated = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('MCP Child Collated', 'mcp parent collation')
        );
        $this->assertTrue($collated['success']);
        $this->assertSame(
            $parentid,
            (int) $DB->get_field('course_categories', 'parent', ['id' => (int) $collated['categoryid']]),
            'A case-insensitive parent match must resolve to the existing parent.'
        );

        // The child lookup also falls back to the collation key: no duplicate child is created.
        $again = external_api::clean_returnvalue(
            find_or_create_category::execute_returns(),
            find_or_create_category::execute('mcp child collated', 'MCP PARENT COLLATION')
        );
        $this->assertTrue($again['success']);
        $this->assertFalse((bool) $again['created'], 'A collation-equal child must not be recreated.');
        $this->assertSame((int) $collated['categoryid'], (int) $again['categoryid']);
    }
}
