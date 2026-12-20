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
 * Book chapter helper extracted from populate_course.
 *
 * Inserts chapters for a freshly created book and re-synchronises the chapter set on
 * update (cleaning the chapter filearea and firing chapter_deleted/chapter_created events).
 * The book revision bump is left to book_update_instance() inside update_moduleinfo().
 *
 * NOTE: Moodle 5.3 exposes no public API to add chapters, so chapters are written directly
 * to book_chapters (insert_record/delete_records) while firing chapter_created/chapter_deleted
 * events manually. Keep the column set in sync with mod/book/db/install.xml on Moodle upgrades.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class book_helper {
    /**
     * Insert chapters into a book and reset the course cache.
     *
     * @param int $bookid Book instance id.
     * @param int $courseid Course id used to reset the course cache after chapter changes.
     * @param string $title Book title (used in warning messages).
     * @param array $chapters Chapter definitions.
     * @param array &$warnings Warning list, appended on recoverable failures.
     */
    public static function add_book_chapters(
        int $bookid,
        int $courseid,
        string $title,
        array $chapters,
        array &$warnings
    ): void {
        global $DB;

        try {
            // Resolve the course module so chapter_created events carry the module context.
            $cm = get_coursemodule_from_instance('book', $bookid);
            if ($cm === false) {
                $warnings[] = ['warningcode' => 'populatebookchaptersfailed', 'item' => $title,
                    'message' => get_string('populateerror_bookchaptersfailed', 'local_mcp')];
                return;
            }
            $context = \context_module::instance($cm->id);
            $book = $DB->get_record('book', ['id' => $bookid], '*', MUST_EXIST);

            // Chapter order is stored in pagenum: the first chapter gets 1.
            $pagenum = 0;
            $now = time();
            foreach ($chapters as $rawchap) {
                $chaptername = trim((string) ($rawchap['title'] ?? ''));
                if ($chaptername === '') {
                    // A chapter without a title would break the book navigation.
                    continue;
                }
                $contenttext = (string) ($rawchap['content'] ?? '');
                $subchapter = max(0, (int) ($rawchap['subchapter'] ?? 0));

                // Column set matching the mod/book book_chapters schema in Moodle 5.3.
                $newid = $DB->insert_record('book_chapters', [
                    'bookid' => $bookid,
                    'pagenum' => ++$pagenum,
                    'subchapter' => $subchapter,
                    'title' => $chaptername,
                    'content' => $contenttext,
                    'contentformat' => FORMAT_HTML,
                    'hidden' => 0,
                    'timecreated' => $now,
                    'timemodified' => $now,
                    'importsrc' => '',
                ]);

                // Fire chapter_created event for the newly inserted chapter (mirrors sync_book_chapters).
                $newchapter = (object) [
                    'id' => (int) $newid,
                    'bookid' => $bookid,
                    'pagenum' => $pagenum,
                    'subchapter' => $subchapter,
                    'title' => $chaptername,
                    'content' => $contenttext,
                    'contentformat' => FORMAT_HTML,
                    'hidden' => 0,
                    'timecreated' => $now,
                    'timemodified' => $now,
                    'importsrc' => '',
                ];
                \mod_book\event\chapter_created::create_from_chapter($book, $context, $newchapter)->trigger();
            }

            // Reset the course cache so the freshly inserted chapters are visible immediately.
            // book_preload_chapters() reads the DB directly, but the coursemodinfo cache must be
            // invalidated after a content change (see rebuild_course_cache() docblock).
            rebuild_course_cache($courseid, true);
        } catch (\moodle_exception $e) {
            // The \dml_exception class extends \moodle_exception, so this also covers database failures.
            debugging('MCPPopulateCourse add_book_chapters failure (book id=' . $bookid . '): ' .
                $e->getMessage(), DEBUG_DEVELOPER);
            $warnings[] = ['warningcode' => 'populatebookchaptersfailed', 'item' => $title,
                'message' => get_string('populateerror_bookchaptersfailed', 'local_mcp')];
        }
    }

    /**
     * Re-synchronise the chapters of a book in place and reset the course cache.
     *
     * Existing chapters are matched by position (pagenum) and updated in place so their row
     * ids — and therefore the mod_book/chapter/<id> files and @@PLUGINFILE@@ links — survive
     * the update. New chapters are inserted, surplus chapters are deleted together with
     * their own files. The revision bump is handled by book_update_instance() inside
     * update_moduleinfo(); this method only rewrites the chapter rows and invalidates the
     * coursemodinfo cache.
     *
     * @param int $bookid Book instance id.
     * @param int $courseid Course id used to reset the course cache after chapter changes.
     * @param string $title Book title (used in warning messages).
     * @param array $chapters Chapter definitions.
     * @param array &$warnings Warning list, appended on recoverable failures.
     */
    public static function sync_book_chapters(
        int $bookid,
        int $courseid,
        string $title,
        array $chapters,
        array &$warnings
    ): void {
        global $DB;

        try {
            // Resolve the course module for context and events.
            $cm = get_coursemodule_from_instance('book', $bookid);
            if ($cm === false) {
                $warnings[] = ['warningcode' => 'populatebookchaptersyncfailed', 'item' => $title,
                    'message' => get_string('populateerror_bookchapterssyncfailed', 'local_mcp')];
                return;
            }
            $context = \context_module::instance($cm->id);
            $book = $DB->get_record('book', ['id' => $bookid], '*', MUST_EXIST);

            // Re-synchronise chapters in place by pagenum so existing chapter ids survive the
            // update. Chapter files live in mod_book/chapter/<chapterid> (itemid = chapter id),
            // so keeping the row id preserves the files and @@PLUGINFILE@@ references.
            $existinglist = array_values(
                $DB->get_records('book_chapters', ['bookid' => $bookid], 'pagenum ASC')
            );

            // Normalise the incoming chapters: empty titles are skipped (they would break nav).
            $desired = [];
            foreach ($chapters as $rawchap) {
                $chaptername = trim((string) ($rawchap['title'] ?? ''));
                if ($chaptername === '') {
                    continue;
                }
                $desired[] = [
                    'title' => $chaptername,
                    'content' => (string) ($rawchap['content'] ?? ''),
                    'subchapter' => max(0, (int) ($rawchap['subchapter'] ?? 0)),
                ];
            }

            // Delta step 1: update existing chapters in place and insert genuinely new ones.
            $pagenum = 0;
            $now = time();
            $kept = 0;
            $existingcount = count($existinglist);
            foreach ($desired as $chap) {
                $pagenum++;
                if ($kept < $existingcount) {
                    // Update in place: the row id (and thus the chapter filearea itemid) stays.
                    $chapter = $existinglist[$kept];
                    $kept++;
                    $chapter->pagenum = $pagenum;
                    $chapter->subchapter = $chap['subchapter'];
                    $chapter->title = $chap['title'];
                    $chapter->content = $chap['content'];
                    $chapter->contentformat = FORMAT_HTML;
                    $chapter->timemodified = $now;
                    $DB->update_record('book_chapters', $chapter);
                    \mod_book\event\chapter_updated::create_from_chapter($book, $context, $chapter)->trigger();
                    continue;
                }

                // Column set matching the mod/book book_chapters schema in Moodle 5.3.
                $newid = $DB->insert_record('book_chapters', [
                    'bookid' => $bookid,
                    'pagenum' => $pagenum,
                    'subchapter' => $chap['subchapter'],
                    'title' => $chap['title'],
                    'content' => $chap['content'],
                    'contentformat' => FORMAT_HTML,
                    'hidden' => 0,
                    'timecreated' => $now,
                    'timemodified' => $now,
                    'importsrc' => '',
                ]);

                // Fire chapter_created event for the newly inserted chapter.
                $newchapter = (object) [
                    'id' => (int) $newid,
                    'bookid' => $bookid,
                    'pagenum' => $pagenum,
                    'subchapter' => $chap['subchapter'],
                    'title' => $chap['title'],
                    'content' => $chap['content'],
                    'contentformat' => FORMAT_HTML,
                    'hidden' => 0,
                    'timecreated' => $now,
                    'timemodified' => $now,
                    'importsrc' => '',
                ];
                \mod_book\event\chapter_created::create_from_chapter($book, $context, $newchapter)->trigger();
            }

            // Delta step 2: delete surplus chapters and clean up only their own files.
            for ($i = $kept; $i < $existingcount; $i++) {
                $chapter = $existinglist[$i];
                get_file_storage()->delete_area_files($context->id, 'mod_book', 'chapter', (int) $chapter->id);
                \mod_book\event\chapter_deleted::create_from_chapter($book, $context, $chapter)->trigger();
                $DB->delete_records('book_chapters', ['id' => (int) $chapter->id]);
            }

            // Reset the course cache so the replaced chapter set is visible immediately.
            // The revision bump itself is already done by book_update_instance() inside
            // update_moduleinfo(); bumping it here again would double-count.
            rebuild_course_cache($courseid, true);
        } catch (\moodle_exception $e) {
            // The \dml_exception class extends \moodle_exception, so this also covers database failures.
            debugging('MCPPopulateCourse sync_book_chapters failure (book id=' . $bookid . '): ' .
                $e->getMessage(), DEBUG_DEVELOPER);
            $warnings[] = ['warningcode' => 'populatebookchaptersyncfailed', 'item' => $title,
                'message' => get_string('populateerror_bookchapterssyncfailed', 'local_mcp')];
        }
    }
}
