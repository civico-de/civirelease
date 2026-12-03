<?php

declare(strict_types=1);

namespace Crel;

/** Runs commands as argument lists, never through a shell string. */
final class Proc
{
    /**
     * Runs a command with its output passed through; throws on a non-zero exit.
     *
     * @param list<string> $cmd
     * @param array<string, string> $env added to the inherited environment
     */
    public static function run(array $cmd, ?string $cwd = null, array $env = []): void
    {
        $p = proc_open($cmd, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $cwd, $env === [] ? null : $env + getenv());
        $rc = proc_close($p);
        if ($rc !== 0) {
            throw new Failure(sprintf('`%s` exited %d', implode(' ', $cmd), $rc));
        }
    }

    /**
     * Runs a command and returns its stdout; throws on an exit code outside $okCodes.
     *
     * @param list<string> $cmd
     * @param list<int> $okCodes
     */
    public static function capture(array $cmd, ?string $cwd = null, array $okCodes = [0]): string
    {
        [$rc, $out, $err] = self::exec($cmd, $cwd);
        if (!in_array($rc, $okCodes, true)) {
            throw new Failure(sprintf("`%s` exited %d: %s", implode(' ', $cmd), $rc, trim($err)));
        }
        return $out;
    }

    /**
     * Runs a command and returns exit code, stdout and stderr. stderr goes through a file,
     * so a child filling it cannot block while stdout is read.
     *
     * @param list<string> $cmd
     * @return array{int, string, string}
     */
    public static function exec(array $cmd, ?string $cwd = null): array
    {
        $errFile = tempnam(sys_get_temp_dir(), 'crel-err');
        if ($errFile === false) {
            throw new Failure('Cannot create a temporary file in ' . sys_get_temp_dir());
        }
        try {
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, $cwd);
            $out = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $rc = proc_close($p);
            return [$rc, $out, (string) file_get_contents($errFile)];
        } finally {
            unlink($errFile);
        }
    }
}
