<?php

declare(strict_types=1);

namespace Crel;

final class Fs
{
    public static function resetDir(string $dir): void
    {
        self::remove($dir);
        if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new Failure("Cannot create $dir");
        }
    }

    /** Removes the content of a directory but keeps the directory, which may be a mount point. */
    public static function clear(string $dir): void
    {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            self::remove("$dir/$entry");
        }
    }

    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            Proc::capture(['rm', '-rf', '--', $path]);
        }
    }

    public static function sha256(string $file): string
    {
        return hash_file('sha256', $file);
    }
}
