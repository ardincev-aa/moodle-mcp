<?php
/**
 * Печать списка имён функций/методов в PHP-файле.
 *
 * Альтернатива list_methods.py для окружений, где доступен php CLI.
 * Сверка структурной целостности до/после правки (db-and-workflow.md §13).
 *
 * Использование (php на хосте не нужен — через уже собранный образ):
 *   docker run --rm -v "$PWD":/work -w /work --entrypoint php moodle-mcp-moodle \
 *       .clinerules/tools/list_methods.php moodle-code/public/local/mcp/classes/external/populate_course.php
 *
 * Либо внутри контейнера с примонтированным репозиторием:
 *   php .clinerules/tools/list_methods.php <path>
 */

if ($argc < 2) {
    fwrite(STDERR, "Usage: php list_methods.php <path-to-php-file>" . PHP_EOL);
    exit(2);
}

$path = $argv[1];
if (!is_readable($path)) {
    fwrite(STDERR, "File not readable: {$path}" . PHP_EOL);
    exit(2);
}

$source = file_get_contents($path);
if ($source === false) {
    fwrite(STDERR, "Failed to read: {$path}" . PHP_EOL);
    exit(2);
}

// Имена функций/методов: `function foo(`. Анонимные функции не попадают.
preg_match_all('/\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $source, $matches);

foreach ($matches[1] as $name) {
    echo $name, PHP_EOL;
}
