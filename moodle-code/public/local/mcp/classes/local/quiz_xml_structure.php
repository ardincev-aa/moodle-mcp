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
 * Shared Moodle quiz XML structure checks for local_mcp imports.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\local;

/**
 * Validates structural rules common to core qformat_xml and MCP clients.
 */
class quiz_xml_structure {
    /**
     * Validate document structure after well-formed parsing.
     *
     * @param \DOMDocument $dom Parsed quiz XML (LIBXML_NONET).
     * @return array{code: string, item: string, message: string}|null Null when structure passes.
     */
    public static function validate(\DOMDocument $dom): ?array {
        $root = $dom->documentElement;
        if (!$root instanceof \DOMElement || !self::is_acceptable_tag($root, 'quiz')) {
            return self::structure_failure();
        }

        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query('//*');
        if ($nodes === false) {
            return self::structure_failure();
        }
        foreach ($nodes as $node) {
            if (!$node instanceof \DOMElement || $node === $root) {
                continue;
            }
            if (!self::is_question_like($node)) {
                continue;
            }
            if ($node->parentNode !== $root || !self::is_acceptable_tag($node, 'question')) {
                return self::structure_failure();
            }
        }

        return null;
    }

    /**
     * Whether the element uses the expected local tag name without namespaces or prefixes.
     *
     * @param \DOMElement $element Candidate node.
     * @param string $expectedlocal Exact local name (case-sensitive).
     * @return bool
     */
    protected static function is_acceptable_tag(\DOMElement $element, string $expectedlocal): bool {
        $local = (string) $element->localName;
        if ($local === '') {
            $local = (string) $element->nodeName;
        }
        if ($local !== $expectedlocal) {
            return false;
        }
        if ((string) $element->nodeName !== $expectedlocal) {
            return false;
        }
        $namespace = $element->namespaceURI;
        if ($namespace !== null && $namespace !== '') {
            return false;
        }
        $prefix = $element->prefix;
        if ($prefix !== null && $prefix !== '') {
            return false;
        }
        return true;
    }

    /**
     * Whether the element looks like a question node, including namespaced or prefixed names.
     *
     * @param \DOMElement $element Candidate node.
     * @return bool
     */
    protected static function is_question_like(\DOMElement $element): bool {
        $local = (string) $element->localName;
        if ($local === '') {
            $local = (string) $element->nodeName;
        }
        if ($local === 'question') {
            return true;
        }
        $nodename = (string) $element->nodeName;
        $colon = strrpos($nodename, ':');
        return $colon !== false && substr($nodename, $colon + 1) === 'question';
    }

    /**
     * Standard invalid-structure payload for import_xml::failure().
     *
     * @return array{code: string, item: string, message: string}
     */
    protected static function structure_failure(): array {
        return [
            'code' => 'invalidxml',
            'item' => 'xmlcontent',
            'message' => get_string('importerror_invalidfile', 'local_mcp'),
        ];
    }
}
