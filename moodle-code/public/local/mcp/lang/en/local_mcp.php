<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'MCP Quiz Importer';
$string['mcp/import_xml_desc'] = 'Import quiz questions from Moodle XML format via MCP web service.';
$string['importerror_emptyxml'] = 'The provided XML content is empty.';
$string['importerror_nobankfound'] = 'Could not create or locate the system question bank of the course.';
$string['importerror_nocategory'] = 'The target question category could not be found or created.';
$string['importerror_cannotwritetmp'] = 'Could not write the temporary XML file on the server.';
$string['importerror_invalidfile'] = 'The provided content is not valid Moodle question XML.';
$string['importerror_noquestions'] = 'No questions to import: the file contains only category elements or an empty quiz section.';
$string['importerror_db'] = 'A database error occurred during the import. Check the server logs for details.';
$string['importerror_courseinvalid'] = 'The specified course could not be found or is not accessible.';
$string['domerror'] = 'Could not modify the XML document structure.';
$string['import_warning_dupnames'] = 'Skipped {$a->count} duplicate question(s): a question with the same name already exists in the target category. Existing questions are never overwritten or duplicated. Skipped names: {$a->skipped}';
$string['createquizerror_db'] = 'A database error occurred while creating the quiz. Check the server logs for details.';
$string['createquizerror_courseinvalid'] = 'The specified course could not be found or is not accessible.';
$string['createquizerror_emptyname'] = 'The quiz name cannot be empty.';
$string['createquizerror_unknown'] = 'An unexpected error prevented the quiz from being created. Check the server logs for details.';
$string['createquizerror_questionadd'] = 'Question could not be attached to the new quiz because it no longer exists or cannot be used in a quiz (for example, a random question without content).';
$string['contentwarning_pdftotextmissing'] = 'Could not read PDF: pdftotext is not installed on this server.';
$string['structureerror_courseinvalid'] = 'The specified course could not be found or is not accessible.';
$string['structureerror_db'] = 'A database error occurred while reading the course structure. Check the server logs for details.';
$string['structureerroraccessdenied'] = 'You do not have permission to view the structure of this course.';
$string['contentwarning_pdfempty'] = 'PDF contains no text layer and could not be extracted.';

$string['privacy:metadata'] = 'The local_mcp plugin only imports question content into the course question bank and does not store any personal data itself.';
