<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

$plugin->component = 'local_mcpquiz';
$plugin->version   = 2026121000;        // YYYYMMDDXX: idempotent import (skip duplicate names) & enforce target category.
$plugin->requires  = 2024100700;        // Moodle 5.0+ (branch point of MOODLE_500_STABLE).
$plugin->maturity  = MATURITY_ALPHA;    // Alpha stage plugin.
$plugin->release   = '0.1.0';           // Human friendly version name.
