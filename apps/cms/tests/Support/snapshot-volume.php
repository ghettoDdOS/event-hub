<?php

declare(strict_types=1);

$root = '/snapshot';
$entries = ['.' => $root];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST,
);
foreach ($iterator as $entry) {
    $entries[substr($entry->getPathname(), strlen($root) + 1)] = $entry->getPathname();
}
ksort($entries, SORT_STRING);
$snapshot = [];
foreach ($entries as $name => $path) {
    $stat = lstat($path);
    $type = filetype($path);
    if ($stat === false || !in_array($type, ['dir', 'file', 'link'], true)) {
        throw new RuntimeException('Unsupported or unreadable snapshot entry');
    }
    if (($argv[1] ?? '') === 'database' && $type === 'link') {
        throw new RuntimeException('Database symlinks require a separate storage review');
    }
    $content = match ($type) {
        'file' => hash_file('sha256', $path),
        'link' => readlink($path),
        default => null,
    };
    if ($content === false) {
        throw new RuntimeException('Cannot read snapshot entry content');
    }
    $snapshot[$name] = [
        'type' => $type,
        'mode' => $stat['mode'] & 07777,
        'uid' => $stat['uid'],
        'gid' => $stat['gid'],
        'mtime' => $stat['mtime'],
        'content' => $content,
    ];
}
echo json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
