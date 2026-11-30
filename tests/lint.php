<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$failed = false;
foreach (['src', 'tests', 'examples'] as $directory) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory));
    foreach ($files as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $path = $file->getPathname();
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path), $output, $status);
        if ($status !== 0) {
            echo implode("\n", $output), "\n";
            $failed = true;
        }
        $text = file_get_contents($path);
        foreach (explode("\n", $text) as $i => $line) {
            if (mb_strlen($line, 'UTF-8') > 120 || preg_match('/[ \t]+$/', $line)) {
                echo substr($path, strlen($root) + 1), ':', $i + 1, ": line length or trailing whitespace\n";
                $failed = true;
            }
        }
        if (!mb_check_encoding($text, 'UTF-8') || str_contains($text, "\r") || !str_ends_with($text, "\n")) {
            echo $path, ": UTF-8/LF or final newline error\n";
            $failed = true;
        }
    }
}
exit($failed ? 1 : 0);
