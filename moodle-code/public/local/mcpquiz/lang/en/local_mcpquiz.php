<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'MCP Quiz Importer';
$string['mcpquiz/import_xml_desc'] = 'Import quiz questions from Moodle XML format via MCP web service.';
$string['importerror_emptyxml'] = 'The provided XML content is empty.';
$string['importerror_nobankfound'] = 'Could not create or locate the system question bank of the course.';
$string['importerror_nocategory'] = 'The target question category could not be found or created.';
$string['importerror_cannotwritetmp'] = 'Could not write the temporary XML file on the server.';
$string['importerror_invalidfile'] = 'The provided content is not valid Moodle question XML.';
$string['import_warning_dupnames'] = 'Skipped {$a->count} duplicate question(s): a question with the same name already exists in the target category. Existing questions are never overwritten or duplicated. Skipped names: {$a->skipped}';

$string['privacy:metadata'] = 'The local_mcpquiz plugin only imports question content into the course question bank and does not store any personal data itself.';
