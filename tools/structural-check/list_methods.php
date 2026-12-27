<?php
/**
 * Печать списка полных имён функций/методов (с областью видимости) в PHP-файле.
 *
 * Альтернатива list_methods.py для окружений с php CLI; паритет формата:
 * методы — `Класс::метод`, функции вне класса — голое имя. Дубль = одинаковое
 * ПОЛНОЕ имя в одной области (две `__construct` в разных классах — не дубль).
 * При дубле печатает "DUPLICATES: <полное-имя>" в stderr и выходит с кодом 1.
 *
 * Использование (php на хосте не нужен — через уже собранный образ):
 *   docker run --rm -v "$PWD":/work -w /work --entrypoint php moodle-mcp-moodle \
 *       tools/structural-check/list_methods.php moodle-code/public/local/mcp/classes/external/populate_course.php
 *
 * Либо внутри контейнера с примонтированным репозиторием:
 *   php tools/structural-check/list_methods.php <path>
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

// События `class NAME` и `function NAME(` в порядке появления (по смещению).
preg_match_all(
    '/\b(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/',
    $source,
    $classMatches,
    PREG_OFFSET_CAPTURE
);
preg_match_all('/\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $source, $funcMatches, PREG_OFFSET_CAPTURE);

$events = array();
foreach ($classMatches[0] as $i => $match) {
    $events[] = array($match[1], 0, $classMatches[1][$i][0]);
}
foreach ($funcMatches[0] as $i => $match) {
    $events[] = array($match[1], 1, $funcMatches[1][$i][0]);
}
usort($events, function ($a, $b) {
    return $a[0] <=> $b[0];
});

$qualified = array();
$currentClass = '';
foreach ($events as $event) {
    if ($event[1] === 0) {
        $currentClass = $event[2];
    } else {
        $qualified[] = $currentClass === '' ? $event[2] : $currentClass . '::' . $event[2];
    }
}

$seen = array();
$duplicates = array();
foreach ($qualified as $name) {
    if (isset($seen[$name])) {
        $duplicates[$name] = true;
    }
    $seen[$name] = true;
}

if ($duplicates) {
    foreach (array_keys($duplicates) as $name) {
        fwrite(STDERR, "DUPLICATES: {$name}" . PHP_EOL);
    }
    exit(1);
}

foreach ($qualified as $name) {
    echo $name, PHP_EOL;
}
