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
 * Version details for the local_mcp plugin.
 *
 * @package    local_mcp
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_mcp';
$plugin->version   = 2026122000;        // YYYYMMDDXX: v0.11.0 (#61 fixes, CI/CD gates, decomposition, release bookkeeping).
$plugin->requires  = 2026100500;        // Moodle 5.3+ (branch point of MOODLE_503_STABLE).
$plugin->maturity  = MATURITY_BETA;     // Beta stage plugin.
$plugin->release   = '0.11.0';          // Human friendly version name.
