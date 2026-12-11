<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

$plugin->component = 'local_mcp';
$plugin->version   = 2026121103;        // YYYYMMDDXX: find_courses WS; addinstance gate in populate_course; ensure_course capability gate moved to execute().
$plugin->requires  = 2025100600;        // Moodle 5.1+ (branch point of MOODLE_501_STABLE).
$plugin->maturity  = MATURITY_ALPHA;    // Alpha stage plugin.
$plugin->release   = '0.3.1';           // Human friendly version name.
