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
 * Strings for component 'local_mcp', language 'en'.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['assigncontent_allowfrom'] = 'Submissions start: {$a}';
$string['assigncontent_duedate'] = 'Due date: {$a}';
$string['assigncontent_maxgrade'] = 'Max grade: {$a}';
$string['assigncontent_submissiontypes'] = 'Submission types: {$a}';
$string['categoryerror_accessdenied'] = 'You do not have permission to manage course categories.';
$string['categoryerror_createfailed'] = 'The course category could not be created. Check the server logs for details.';
$string['categoryerror_db'] = 'A database error occurred while working with categories. Check the server logs for details.';
$string['categoryerror_emptyname'] = 'The category name cannot be empty.';
$string['categoryerror_parentnotfound'] = 'A parent category with the specified exact name was not found.';
$string['contenterror_readfailed'] = 'The course module structure could not be read.';
$string['contentwarning_accessdenied'] = 'You do not have permission to read the content of this course.';
$string['contentwarning_cmhidden'] = 'Course module is hidden or otherwise not available and its content was skipped.';
$string['contentwarning_cmnotfound'] = 'Course module was not found in this course.';
$string['contentwarning_coursenotfound'] = 'The specified course could not be found or is not accessible.';
$string['contentwarning_docxparse'] = 'The DOCX resource could not be parsed and its content could not be extracted.';
$string['contentwarning_filemissing'] = 'The resource file could not be read from the file storage.';
$string['contentwarning_filetoolarge'] = 'The resource file is too large to be extracted as text (limit: 15 MB).';
$string['contentwarning_pdfempty'] = 'PDF contains no text layer and could not be extracted.';
$string['contentwarning_pdftotextfailed'] = 'PDF text extraction failed with a non-zero exit code of pdftotext.';
$string['contentwarning_pdftotextmissing'] = 'Could not read PDF: pdftotext is not installed on this server.';
$string['contentwarning_unsupportedfile'] = 'The resource file type is not supported for text extraction (supported: .txt, .md, .html, .docx, .pdf).';
$string['contentwarning_unsupportedmod'] = 'This activity type has no readable text content supported by the MCP reader.';
$string['contentwarning_urlmissing'] = 'The url activity has no external URL stored, so there is nothing to read.';
$string['courseerror_accessdenied'] = 'You do not have permission to create or update courses.';
$string['courseerror_categoryinvalid'] = 'The specified target course category could not be found or is inaccessible.';
$string['courseerror_createfailed'] = 'The course could not be created. Check the server logs for details.';
$string['courseerror_db'] = 'A database error occurred while working with courses. Check the server logs for details.';
$string['courseerror_emptyfullname'] = 'The full course name cannot be empty.';
$string['courseerror_emptyshortname'] = 'The course short name cannot be empty.';
$string['courseerror_updatefailed'] = 'The existing course could not be updated. Check the server logs for details.';
$string['createquizerror_courseinvalid'] = 'The specified course could not be found or is not accessible.';
$string['createquizerror_db'] = 'A database error occurred while creating the quiz. Check the server logs for details.';
$string['createquizerror_emptyname'] = 'The quiz name cannot be empty.';
$string['createquizerror_questionadd'] = 'Question could not be attached to the new quiz because it no longer exists or cannot be used in a quiz (for example, a random question without content).';
$string['createquizerror_unknown'] = 'An unexpected error prevented the quiz from being created. Check the server logs for details.';
$string['deletecourseinvalid'] = 'The specified course could not be found or is not accessible.';
$string['deletedb'] = 'A database error occurred while reading the course sections. Check the server logs for details.';
$string['deletesectionfailed'] = 'A course section could not be deleted and was skipped. Check the server logs for details.';
$string['domerror'] = 'Could not modify the XML document structure.';
$string['findcourseserror_db'] = 'A database error occurred while searching for courses. Check the server logs for details.';
$string['import_warning_dupnames'] = 'Skipped {$a->count} duplicate question(s): a question with the same name already exists in the target category. Existing questions are never overwritten or duplicated. Skipped names: {$a->skipped}';
$string['importerror_cannotwritetmp'] = 'Could not write the temporary XML file on the server.';
$string['importerror_courseinvalid'] = 'The specified course could not be found or is not accessible.';
$string['importerror_db'] = 'A database error occurred during the import. Check the server logs for details.';
$string['importerror_emptyxml'] = 'The provided XML content is empty.';
$string['importerror_invalidfile'] = 'The provided content is not valid Moodle question XML.';
$string['importerror_nobankfound'] = 'Could not create or locate the system question bank of the course.';
$string['importerror_nocategory'] = 'The target question category could not be found or created.';
$string['importerror_noquestions'] = 'No questions to import: the file contains only category elements or an empty quiz section.';
$string['pluginname'] = 'MCP Quiz Importer';
$string['populateerror_bookchaptersfailed'] = 'Book chapters could not be written into the newly created book instance. Check the server logs for details.';
$string['populateerror_bookchapterssyncfailed'] = 'Book chapters could not be synchronised on the updated book instance. Check the server logs for details.';
$string['populateerror_cmidconflict'] = 'Two schema modules resolved to the same course module id.';
$string['populateerror_courseinvalid'] = 'The specified course could not be found or is not accessible.';
$string['populateerror_db'] = 'A database error occurred while populating the course. Check the server logs for details.';
$string['populateerror_dupsection'] = 'The same section number is listed more than once in this request.';
$string['populateerror_emptyreplace'] = 'Replace mode with an empty section list is not allowed.';
$string['populateerror_idnumberdup'] = 'Multiple modules share this idnumber; falling back to name-based matching.';
$string['populateerror_idnumbertoolong'] = 'The activity idnumber exceeds 100 characters and was not applied.';
$string['populateerror_invalidmode'] = 'Unsupported population mode: only "replace" and "append" are accepted.';
$string['populateerror_modcreatefailed'] = 'The activity module could not be created. Check the server logs for details.';
$string['populateerror_moddeletefailed'] = 'An existing module in the replaced section could not be deleted. Check the server logs for details.';
$string['populateerror_modupdatefailed'] = 'The existing activity module could not be updated in place. Check the server logs for details.';
$string['populateerror_namerequired'] = 'The activity module name cannot be empty.';
$string['populateerror_partial'] = 'The population request could not be completed safely. A Moodle delegated database transaction was rolled back; files, cache or events outside that transaction may remain. Earlier REST calls in the same MCP cycle are not undone.';
$string['populateerror_quizattempts'] = 'The quiz has existing attempts, so its question slots were not rebuilt; only the quiz settings were updated.';
$string['populateerror_quizcreationfailed'] = 'The quiz could not be created. Check the server logs for details.';
$string['populateerror_quizupdatefailed'] = 'The quiz could not be updated in place. Check the server logs for details.';
$string['populateerror_reorderfailed'] = 'Failed to reorder section modules.';
$string['populateerror_sectionconflict'] = 'The requested section name and number do not identify one unique course section.';
$string['populateerror_sectionnotfound'] = 'The requested section number could not be created in this course; the whole section entry was skipped.';
$string['populateerror_unsupportedmod'] = 'This activity type is not supported by the course population web service (supported: label, page, book, quiz, resource, url, assign).';
$string['populateerror_urlrequired'] = 'The external URL is required for url activities and cannot be empty.';

$string['privacy:metadata'] = 'The local_mcp plugin does not store personal data in its own tables. It reads and writes Moodle course data through web services.';
$string['quizshrinkblocked'] = 'Refusing to shrink the quiz from {$a->existing} to {$a->incoming} question(s). Pass allow_shrink=true to override.';
$string['quizstructureblocked'] = 'The quiz structure cannot be changed safely with the current slots or attempt data.';
$string['setupauthorisedlabel'] = 'authorised: {$a}';
$string['setupcheckrestprotocol'] = 'REST protocol enabled';
$string['setupcheckrolecapabilities'] = 'Role capabilities (mcp_service)';
$string['setupcheckserviceenabled'] = 'Web service "mcp" enabled';
$string['setupcheckuserandtoken'] = 'Service user and token';
$string['setupcheckwebservices'] = 'Web services enabled';
$string['setupcolcheck'] = 'Check';
$string['setupcolstatus'] = 'Status';
$string['setupconfirmrotate'] = 'Rotate the existing token? The old token will stop working immediately.';
$string['setupconfirmsyncrole'] = 'Synchronise the mcp_service role capabilities? Extra capabilities granted to the role will be removed.';
$string['setupcreated'] = ' (created)';
$string['setupdiagnostics'] = 'Setup diagnostics';
$string['setupenvblock'] = 'Copy these values into the MCP server .env file (the token is shown only once):';
$string['setupiprestrictioninvalid'] = 'Invalid IP restriction';
$string['setupiprestrictionlabel'] = 'IP restriction (optional)';
$string['setuppagetitle'] = 'MCP service account setup';
$string['setupprovisionbutton'] = 'Enable web services and provision service user';
$string['setupprovisioned'] = 'Service user provisioned: {$a}';
$string['setuproleextras'] = 'Extra capabilities: {$a}';
$string['setuprolesynced'] = 'Role capabilities synchronised.';
$string['setuprotatetoken'] = 'Rotate existing token';
$string['setupservicetokenintro'] = 'The token below is shown only once. Store it in the MCP server .env file and never commit it to the repository.';
$string['setupstatuserror'] = 'ERROR';
$string['setupstatusok'] = 'OK';
$string['setupstatuswarning'] = 'WARNING';
$string['setupsyncrole'] = 'Sync mcp_service role capabilities';
$string['setuptokenrotated'] = ', token rotated';
$string['setupunknownaction'] = 'Unknown action.';
$string['setupuseridlabel'] = 'user id: {$a}';
$string['setupusernamelabel'] = 'Service username';
$string['setupusernotfound'] = 'user: not found';
$string['setupvalidtokenlabel'] = 'valid token: {$a}';
$string['setupwsenabled'] = 'Web services settings applied.';
$string['structureerror_courseinvalid'] = 'The specified course could not be found or is not accessible.';
$string['structureerror_readfailed'] = 'The course structure could not be read.';
$string['structureerroraccessdenied'] = 'You do not have permission to view the structure of this course.';
$string['updatemoderror_unsupported'] = 'This activity type is not supported by the module update web service (supported: label, page, book, resource, url).';
$string['updatemodnotfound'] = 'The course module could not be found or could not be updated.';
$string['uploaderror_draftsavefailed'] = 'The file could not be saved into the draft area. Check the server logs for details.';
$string['uploaderror_emptyname'] = 'The file name cannot be empty.';
$string['uploaderror_filetoolarge'] = 'The provided file is too large (limit: 15 MB).';
$string['uploaderror_invalidbase64'] = 'The provided file content is not valid base64-encoded data.';
