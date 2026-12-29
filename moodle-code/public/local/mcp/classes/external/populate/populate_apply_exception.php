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

namespace local_mcp\external\populate;

/**
 * Apply-time failure carrying a controlled WS payload for delegated rollback.
 *
 * moodle_transaction::rollback() requires a Throwable and rethrows it. Failure arrays
 * must never be passed to rollback().
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class populate_apply_exception extends \moodle_exception {
    /** @var array Controlled populate_course failure payload. */
    protected array $payload;

    /**
     * Store the controlled failure payload and set a matching errorcode.
     *
     * @param array $payload Result of course_populator::failure().
     */
    public function __construct(array $payload) {
        $this->payload = $payload;
        $code = (string) (($payload['warnings'][0]['warningcode'] ?? '') ?: 'populatepartial');
        parent::__construct($code, 'local_mcp');
    }

    /**
     * Controlled WS payload (success=false) to return after rollback.
     *
     * @return array
     */
    public function get_payload(): array {
        return $this->payload;
    }
}
