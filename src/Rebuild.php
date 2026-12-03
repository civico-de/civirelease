<?php

declare(strict_types=1);

namespace Crel;

/**
 * Rebuilds a published release from the commits its manifest names, with core's own
 * distmaker in this toolchain, and optionally compares the result with the published
 * artefacts.
 */
final class Rebuild
{
    /** crel name => distmaker target, manifest "tar" key, repositories beyond the common ones */
    public const DISTS = [
        'standalone' => ['target' => 'standalone', 'tar' => 'Standalone', 'repos' => []],
        'drupal' => ['target' => 'd7', 'tar' => 'Drupal', 'repos' => ['civicrm-drupal@7.x']],
        'backdrop' => ['target' => 'bd', 'tar' => 'Backdrop', 'repos' => ['civicrm-backdrop@1.x']],
        'wordpress' => ['target' => 'wp', 'tar' => 'WordPress', 'repos' => ['civicrm-wordpress']],
        'joomla' => ['target' => 'j4', 'tar' => 'Joomla', 'repos' => ['civicrm-joomla']],
        'joomla5bc' => ['target' => 'j5bc', 'tar' => 'Joomla5BC', 'repos' => ['civicrm-joomla']],
        // Release manifests record no commit of civicrm/l10n, so this one stops with that message.
        'l10n' => ['target' => 'l10n', 'tar' => 'L10n', 'repos' => ['l10n']],
    ];

    /** Where distmaker expects each repository, relative to the core checkout (gitify layout). */
    private const LAYOUT = [
        'civicrm-core' => '',
        'civicrm-packages' => 'packages',
        'civicrm-drupal@7.x' => 'drupal',
        'civicrm-backdrop@1.x' => 'backdrop',
        'civicrm-wordpress' => 'WordPress',
        'civicrm-joomla' => 'joomla',
        'l10n' => 'l10n',
    ];

    /** Always checked out: distmaker runs GenCode for Drupal whenever drupal/ exists, as the published builds do. */
    private const COMMON = ['civicrm-core', 'civicrm-packages', 'civicrm-drupal@7.x'];

    /**
     * distmaker writes the absolute source path into generated files (CCL.php), and core's
     * file scan skips every path containing "/.", so builds run at the release builds' path.
     */
    public const BUILD_DIR = '/home/jenkins/buildkit/build/cividist';

    public function __construct(
        private readonly Fetcher $http,
        private readonly string $workDir,
        private readonly string $buildDir = self::BUILD_DIR,
    ) {
    }

    /**
     * @param list<string> $dists keys of DISTS
     * @param bool $replaceOut empty $outDir first (crel's own default directory); otherwise it must be empty
     * @return list<string> paths of the built artefacts
     */
    public function build(Manifest $m, array $dists, string $outDir, bool $keep, bool $replaceOut = false): array
    {
        $unknown = array_diff($dists, array_keys(self::DISTS));
        if ($unknown !== []) {
            throw new UsageError('Unknown distribution: ' . implode(', ', $unknown) . ' (known: ' . implode(', ', array_keys(self::DISTS)) . ')');
        }
        $v = $m->version;
        $repos = self::COMMON;
        foreach ($dists as $d) {
            array_push($repos, ...self::DISTS[$d]['repos']);
        }
        $repos = array_values(array_unique($repos));
        $missing = array_values(array_diff($repos, array_keys($m->git)));
        if ($missing !== []) {
            throw new Failure("The manifest of $v names no commit for " . implode(', ', $missing) . ', so that source cannot be rebuilt');
        }
        $base = $this->buildDir;
        if (!is_dir($base) || !is_writable($base)) {
            throw new Failure("Build directory $base is not mounted writable; run rebuild through ./crel");
        }
        if (!str_starts_with($outDir, '/')) {
            throw new UsageError("Output directory must be absolute: $outDir");
        }
        foreach ([$base, "{$this->workDir}/build"] as $tree) {
            if (str_starts_with(rtrim($outDir, '/') . '/', rtrim($tree, '/') . '/')) {
                throw new UsageError("Output directory $outDir is inside the build tree, which is emptied after the build");
            }
        }
        if (!$replaceOut && is_dir($outDir) && array_diff(scandir($outDir) ?: [], ['.', '..']) !== []) {
            throw new UsageError("Output directory $outDir is not empty");
        }
        // One build at a time: they share the fixed build path.
        $lock = fopen("{$this->workDir}/build.lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new Failure('Another rebuild is running in ' . $this->workDir);
        }
        try {
            if ($replaceOut) {
                Fs::remove($outDir);
            }
            return $this->buildLocked($m, $repos, $dists, $base, $outDir);
        } finally {
            if (!$keep) {
                Fs::clear($base);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param list<string> $repos manifest keys to check out
     * @param list<string> $dists
     * @return list<string>
     */
    private function buildLocked(Manifest $m, array $repos, array $dists, string $base, string $outDir): array
    {
        $v = $m->version;
        $src = "$base/src";
        Fs::clear($base);
        foreach (['gen', 'tmp'] as $d) {
            mkdir("$base/$d", 0775, true);
        }
        @mkdir($outDir, 0775, true);
        @mkdir((string) getenv('HOME'), 0775, true);

        foreach ($repos as $key) {
            $dir = rtrim($src . '/' . self::LAYOUT[$key], '/');
            self::say("checkout $key @ " . substr($m->git[$key]['commit'], 0, 10));
            self::checkout(Manifest::repoName($key), $m->git[$key], $dir);
        }

        file_put_contents("$src/distmaker/distmaker.conf", implode("\n", [
            '# Written by crel rebuild.',
            'DM_SOURCEDIR=' . escapeshellarg($src),
            'DM_GENFILESDIR=' . escapeshellarg("$base/gen"),
            'DM_TMPDIR=' . escapeshellarg("$base/tmp"),
            'DM_TARGETDIR=' . escapeshellarg($outDir),
            'DM_VERSION=' . escapeshellarg((string) $v),
            // crel checks out the manifest's commits itself; distmaker must not move them.
            'DM_KEEP_GIT=1',
            '',
        ]));

        $first = true;
        foreach ($dists as $d) {
            self::say("distmaker {$d}");
            Proc::run(['bash', "$src/distmaker/distmaker.sh", self::DISTS[$d]['target']], "$src/distmaker", $first ? [] : ['DM_KEEP_DEPS' => '1']);
            $first = false;
        }

        $artefacts = array_values(array_filter(glob("$outDir/civicrm-*") ?: [], 'is_file'));
        if ($artefacts === []) {
            throw new Failure("distmaker produced nothing in $outDir");
        }
        $this->writeRecords($m, $outDir, $artefacts);
        return $artefacts;
    }

    /**
     * Downloads the published artefact of each built distribution, verifies it against the
     * published SHA256SUMS and compares it with the rebuilt one.
     *
     * @param list<string> $dists
     * @return array<string, array{identical: bool, report: string, result: array<string, mixed>}>
     */
    public function compareWithPublished(Manifest $m, array $dists, string $outDir, int $diffs): array
    {
        $v = $m->version;
        $sumsUrl = Sources::stableDir($v) . "civicrm-$v.SHA256SUMS";
        $sums = $this->http->get($sumsUrl) ?? throw new Failure("No published checksums at $sumsUrl");
        $published = [];
        foreach (preg_split('/\R/', trim($sums)) as $line) {
            if (preg_match('/^([0-9a-f]{64})\s+\*?(\S+)$/', $line, $mm)) {
                $published[$mm[2]] = $mm[1];
            }
        }
        $dir = "{$this->workDir}/published/$v";
        @mkdir($dir, 0775, true);
        $compare = new Compare($this->workDir);
        $results = [];
        foreach ($dists as $d) {
            $file = $m->tar[self::DISTS[$d]['tar']] ?? throw new Failure("The manifest of $v lists no {$d} artefact");
            $expected = $published[$file] ?? throw new Failure("$file is not in $sumsUrl");
            $local = "$dir/$file";
            if (!is_file($local) || Fs::sha256($local) !== $expected) {
                self::say("download $file");
                $this->http->download(Sources::stableDir($v) . $file, $local);
            }
            if (Fs::sha256($local) !== $expected) {
                throw new Failure("Downloaded $file does not match the published SHA256SUMS");
            }
            $results[$d] = $compare->archives($local, "$outDir/$file", $diffs);
        }
        return $results;
    }

    /**
     * Checks the commit out on a local branch named like the release build's, because composer
     * derives the root package version ("6.20.x-dev") from the branch name.
     *
     * @param array{branch: string, commit: string} $entry
     */
    private static function checkout(string $repo, array $entry, string $dir): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $branch = preg_replace('~^origin/~', '', $entry['branch']);
        Proc::capture(['git', 'init', '-q', $dir]);
        Proc::run(['git', '-C', $dir, 'fetch', '-q', '--depth', '1', Sources::gitUrl($repo), $entry['commit']]);
        Proc::capture(['git', '-C', $dir, 'checkout', '-q', '-B', $branch, 'FETCH_HEAD']);
    }

    /** @param list<string> $artefacts */
    private function writeRecords(Manifest $m, string $outDir, array $artefacts): void
    {
        $sums = [];
        $hashes = [];
        foreach ($artefacts as $file) {
            $hashes[basename($file)] = Fs::sha256($file);
            $sums[] = $hashes[basename($file)] . '  ' . basename($file);
        }
        file_put_contents("$outDir/SHA256SUMS", implode("\n", $sums) . "\n");
        $record = [
            'version' => (string) $m->version,
            'built_at' => gmdate('c'),
            'inputs' => array_map(fn($e) => $e['commit'], $m->git),
            'toolchain' => [
                'image' => getenv('CREL_IMAGE') ?: null,
                'php' => PHP_VERSION,
                'composer' => trim(Proc::capture(['composer', '--version', '--no-ansi'])),
                'cv' => trim(Proc::capture(['cv', '--version'])),
            ],
            'artefacts' => $hashes,
        ];
        file_put_contents("$outDir/crel-build.json", json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    private static function say(string $msg): void
    {
        fwrite(STDERR, "crel: $msg\n");
    }
}
