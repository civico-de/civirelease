<?php

declare(strict_types=1);

namespace Crel;

require __DIR__ . '/../src/autoload.php';

const HELP = <<<'TXT'
crel — CiviCRM release tooling

  crel status <X.Y.Z> [--json]
      What is published for a release and what is missing: manifest, checksums and
      signature, tags in every repository against the manifest, versions.json, release
      notes, Packagist, download service. ESR releases: the ESR branches instead
      (needs CREL_LAB_TOKEN). Reads only. Exits 1 when a check fails.

  crel rebuild <X.Y.Z> [--dist standalone,drupal,...] [--out DIR] [--manifest FILE]
                       [--compare] [--diff N] [--keep]
      Rebuilds the release from the commits its manifest names, with core's own
      distmaker in a pinned toolchain. --compare downloads the published artefacts,
      checks them against the published SHA256SUMS and compares content.
      Distributions: standalone (default), drupal, backdrop, wordpress, joomla,
      joomla5bc, l10n.

  crel composer <X.Y.Z> [--keep]
      Installs the release from Packagist as composer-based sites do (patches, compile
      and download plugins) and checks the installed commits against the manifest.

  crel compare <a.tar.gz|zip> <b.tar.gz|zip> [--diff N] [--json]
      Compares two distributions by content. Exits 1 when they differ.

  crel notes <from-tag> <to-ref> [--released TEXT] [--out FILE]
      Drafts release notes for civicrm-core from git: one entry per pull request,
      a synopsis pre-filled from the changed paths, credits from contributor-key.yml.

Work files live in $CREL_WORK (default ~/.cache/crel).
TXT;

function work(): string
{
    $w = getenv('CREL_WORK') ?: (getenv('HOME') . '/.cache/crel');
    @mkdir($w, 0775, true);
    return $w;
}

/**
 * Prints checks as aligned rows or JSON; the exit code is 1 when any check failed.
 *
 * @param list<Check> $checks
 */
function report(string $title, array $checks, bool $json): int
{
    if ($json) {
        echo json_encode(array_map(fn(Check $c) => (array) $c, $checks), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    } else {
        $w = max(array_map(fn(Check $c) => strlen($c->name), $checks));
        echo "$title\n";
        foreach ($checks as $c) {
            printf("  %-4s  %-{$w}s  %s\n", $c->level, $c->name, $c->detail);
        }
    }
    return in_array(Check::FAIL, array_map(fn(Check $c) => $c->level, $checks), true) ? 1 : 0;
}

/** @param list<string> $argv */
function main(array $argv): int
{
    $cmd = array_shift($argv) ?? 'help';
    $http = new Http();
    switch ($cmd) {
        case 'status':
            $a = new Args($argv, ['json'], []);
            [$ver] = $a->need(1, 'crel status <X.Y.Z> [--json]');
            $token = getenv('CREL_LAB_TOKEN');
            $lab = $token ? new Http(['PRIVATE-TOKEN: ' . $token]) : null;
            $checks = (new Status($http, new GitRemote(), $lab))->run(Version::parse($ver));
            return report("CiviCRM $ver", $checks, $a->flag('json'));

        case 'composer':
            $a = new Args($argv, ['keep', 'json'], []);
            [$ver] = $a->need(1, 'crel composer <X.Y.Z> [--keep] [--json]');
            $v = Version::parse($ver);
            $json = $http->get(Manifest::url($v));
            $checks = (new ComposerCheck($http, work()))->run($v, $json === null ? null : Manifest::fromJson($v, $json), $a->flag('keep'));
            return report("CiviCRM $ver via composer", $checks, $a->flag('json'));

        case 'rebuild':
            $a = new Args($argv, ['compare', 'keep'], ['dist', 'out', 'manifest', 'diff']);
            [$ver] = $a->need(1, 'crel rebuild <X.Y.Z> [--dist LIST] [--out DIR] [--manifest FILE] [--compare] [--diff N] [--keep]');
            $v = Version::parse($ver);
            $file = $a->value('manifest');
            $json = $file !== null
                ? (string) file_get_contents($file)
                : ($http->get(Manifest::url($v)) ?? throw new Failure("No manifest published for $v at " . Manifest::url($v)));
            $m = Manifest::fromJson($v, $json);
            $dists = array_values(array_filter(explode(',', $a->value('dist', 'standalone'))));
            $out = $a->value('out');
            $replace = $out === null;
            $out ??= work() . "/out/$v";
            if (!str_starts_with($out, '/')) {
                $out = getcwd() . "/$out";
            }
            $rb = new Rebuild($http, work());
            foreach ($rb->build($m, $dists, $out, $a->flag('keep'), $replace) as $f) {
                echo "built $f\n";
            }
            if (!$a->flag('compare')) {
                return 0;
            }
            $same = true;
            foreach ($rb->compareWithPublished($m, $dists, $out, $a->int('diff', 3)) as $d => $r) {
                echo "\n== $d: rebuilt vs published\n", $r['report'], "\n";
                $same = $same && $r['identical'];
            }
            echo "\n", $same ? "REPRODUCED: content identical to the published release\n" : "DIFFERS: see above\n";
            return $same ? 0 : 1;

        case 'compare':
            $a = new Args($argv, ['json'], ['diff']);
            [$x, $y] = $a->need(2, 'crel compare <a> <b> [--diff N] [--json]');
            $r = (new Compare(work()))->archives($x, $y, $a->int('diff', 3));
            echo $a->flag('json') ? json_encode($r['result'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : $r['report'], "\n";
            return $r['identical'] ? 0 : 1;

        case 'notes':
            $a = new Args($argv, [], ['released', 'out']);
            [$from, $to] = $a->need(2, 'crel notes <from-tag> <to-ref> [--released TEXT] [--out FILE]');
            $md = (new Notes(work()))->draft($from, $to, $a->value('released', 'TBD'));
            $out = $a->value('out');
            if ($out === null) {
                echo $md;
            } else {
                if (@file_put_contents($out, $md) === false) { // reported below as a Failure
                    throw new Failure("Cannot write $out");
                }
                fwrite(STDERR, "crel: wrote $out\n");
            }
            return 0;

        case 'help':
        case '--help':
        case '-h':
            echo HELP, "\n";
            return 0;

        default:
            throw new UsageError("Unknown command '$cmd'. Run: crel help");
    }
}

try {
    exit(main(array_slice($argv, 1)));
} catch (UsageError $e) {
    fwrite(STDERR, 'crel: ' . $e->getMessage() . "\n");
    exit(2);
} catch (Failure $e) {
    fwrite(STDERR, 'crel: ' . $e->getMessage() . "\n");
    exit(1);
}
