<?php

declare(strict_types=1);

namespace Crel;

final class Archive
{
    /** Unpacks a .tar.gz or .zip into an empty directory. */
    public static function extract(string $file, string $dest): void
    {
        if (!is_file($file)) {
            throw new Failure("No such archive: $file");
        }
        Fs::resetDir($dest);
        match (true) {
            str_ends_with($file, '.tar.gz'), str_ends_with($file, '.tgz') => Proc::capture(['tar', '-xzf', $file, '-C', $dest]),
            str_ends_with($file, '.zip') => Proc::capture(['unzip', '-q', $file, '-d', $dest]),
            default => throw new UsageError("Unknown archive type: $file (expected .tar.gz or .zip)"),
        };
    }
}
