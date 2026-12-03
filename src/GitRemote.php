<?php

declare(strict_types=1);

namespace Crel;

final class GitRemote implements Remote
{
    public function refs(string $url, array $refs): array
    {
        if ($refs === []) {
            return [];
        }
        $out = Proc::capture(['git', 'ls-remote', $url, ...$refs, ...array_map(fn($r) => "$r^{}", $refs)]);
        return self::parse($out);
    }

    /** @return array<string, string> */
    public static function parse(string $lsRemote): array
    {
        $result = [];
        foreach (preg_split('/\R/', trim($lsRemote)) as $line) {
            if ($line === '') {
                continue;
            }
            [$sha, $ref] = explode("\t", $line, 2);
            if (str_ends_with($ref, '^{}')) {
                $result[substr($ref, 0, -3)] = $sha;
            } elseif (!isset($result[$ref])) {
                $result[$ref] = $sha;
            }
        }
        return $result;
    }
}
