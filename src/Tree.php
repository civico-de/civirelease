<?php

declare(strict_types=1);

namespace Crel;

/**
 * Compares two unpacked distributions by content: path, type, bytes and the executable
 * bit. Timestamps and owners are ignored, since they never match between two builds.
 */
final class Tree
{
    /** @return array<string, string> relative path => "file:<sha256>[:x]" | "link:<target>" | "dir" */
    public static function index(string $root): array
    {
        $root = rtrim($root, '/');
        $out = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $path => $info) {
            $rel = substr($path, strlen($root) + 1);
            $out[$rel] = match (true) {
                $info->isLink() => 'link:' . readlink($path),
                $info->isDir() => 'dir',
                default => 'file:' . Fs::sha256($path) . (is_executable($path) ? ':x' : ''),
            };
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * @param array<string, string> $a
     * @param array<string, string> $b
     * @return array{only_a: list<string>, only_b: list<string>, changed: list<string>, mode: list<string>}
     */
    public static function diff(array $a, array $b): array
    {
        $result = ['only_a' => [], 'only_b' => [], 'changed' => [], 'mode' => []];
        foreach ($a as $path => $sig) {
            if (!isset($b[$path])) {
                $result['only_a'][] = $path;
            } elseif ($sig !== $b[$path]) {
                $sameBytes = self::withoutExec($sig) === self::withoutExec($b[$path]);
                $result[$sameBytes ? 'mode' : 'changed'][] = $path;
            }
        }
        foreach ($b as $path => $_) {
            if (!isset($a[$path])) {
                $result['only_b'][] = $path;
            }
        }
        return $result;
    }

    /**
     * Collapses paths below a directory that is itself listed, so a missing extension
     * shows as one line, not as its hundreds of files.
     *
     * @param list<string> $paths sorted
     * @return list<string>
     */
    public static function collapse(array $paths): array
    {
        $listed = [];
        $out = [];
        foreach ($paths as $p) {
            for ($d = dirname($p); $d !== '.' && $d !== '/'; $d = dirname($d)) {
                if (isset($listed[$d])) {
                    continue 2;
                }
            }
            $listed[$p] = true;
            $out[] = $p;
        }
        return $out;
    }

    private static function withoutExec(string $sig): string
    {
        return str_ends_with($sig, ':x') && str_starts_with($sig, 'file:') ? substr($sig, 0, -2) : $sig;
    }
}
