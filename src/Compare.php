<?php

declare(strict_types=1);

namespace Crel;

final class Compare
{
    public function __construct(private readonly string $workDir)
    {
    }

    /**
     * Unpacks both archives, compares their content and shows a unified diff for the first
     * $diffs changed text files.
     *
     * @return array{identical: bool, report: string, result: array<string, mixed>}
     */
    public function archives(string $a, string $b, int $diffs = 3, int $listMax = 40): array
    {
        $dir = $this->workDir . '/compare-' . getmypid();
        try {
            Archive::extract($a, "$dir/a");
            Archive::extract($b, "$dir/b");
            $ia = Tree::index("$dir/a");
            $ib = Tree::index("$dir/b");
            $d = Tree::diff($ia, $ib);
            $files = count(array_filter($ia, fn($s) => str_starts_with($s, 'file:')));
            $identical = $d['only_a'] === [] && $d['only_b'] === [] && $d['changed'] === [] && $d['mode'] === [];
            $sameBytes = Fs::sha256($a) === Fs::sha256($b);

            $r = [];
            $r[] = "a: $a";
            $r[] = "b: $b";
            $r[] = 'archive bytes: ' . ($sameBytes ? 'identical' : 'differ (timestamps and order are expected to)');
            $r[] = $identical
                ? "content: identical, $files files"
                : sprintf('content: %d changed, %d only in a, %d only in b, %d mode only (of %d files in a)',
                    count($d['changed']), self::files($d['only_a'], $ia), self::files($d['only_b'], $ib), count($d['mode']), $files);
            foreach (['changed' => 'changed', 'only_a' => 'only in a', 'only_b' => 'only in b', 'mode' => 'executable bit differs'] as $key => $label) {
                $paths = Tree::collapse($d[$key]);
                if ($paths === []) {
                    continue;
                }
                $r[] = '';
                $r[] = "$label:";
                foreach (array_slice($paths, 0, $listMax) as $p) {
                    $r[] = "  $p" . (is_dir("$dir/" . ($key === 'only_b' ? 'b' : 'a') . "/$p") ? '/' : '');
                }
                if (count($paths) > $listMax) {
                    $r[] = sprintf('  … %d more', count($paths) - $listMax);
                }
            }
            foreach (array_slice($d['changed'], 0, $diffs) as $p) {
                $r[] = '';
                $r[] = $this->textDiff("$dir/a/$p", "$dir/b/$p", $p);
            }
            return [
                'identical' => $identical,
                'report' => implode("\n", $r),
                'result' => ['a' => $a, 'b' => $b, 'archive_identical' => $sameBytes, 'files' => $files] + $d,
            ];
        } finally {
            Fs::remove($dir);
        }
    }

    private function textDiff(string $fa, string $fb, string $label, int $maxLines = 30): string
    {
        if (!is_file($fa) || !is_file($fb) || self::isBinary($fa) || self::isBinary($fb)) {
            return "diff $label: binary or not a file";
        }
        $out = Proc::capture(['diff', '-u', '--label', "a/$label", '--label', "b/$label", $fa, $fb], okCodes: [0, 1]);
        $lines = explode("\n", rtrim($out));
        if (count($lines) > $maxLines) {
            $lines = [...array_slice($lines, 0, $maxLines), sprintf('… %d more lines', count($lines) - $maxLines)];
        }
        return implode("\n", $lines);
    }

    /**
     * @param list<string> $paths
     * @param array<string, string> $index
     */
    private static function files(array $paths, array $index): int
    {
        return count(array_filter($paths, fn($p) => $index[$p] !== 'dir'));
    }

    private static function isBinary(string $file): bool
    {
        $head = (string) file_get_contents($file, false, null, 0, 8000);
        return str_contains($head, "\0");
    }
}
