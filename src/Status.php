<?php

declare(strict_types=1);

namespace Crel;

/**
 * Derives the state of one release from what is published: manifest, checksums and
 * signature, git tags, versions.json, release notes and the download service.
 * Reads only. For an unreleased version the failing checks are the steps still to do.
 */
final class Status
{
    private const CORE = 'civicrm-core';

    /** Repositories that Packagist publishes as civicrm/<repo>; composer-based sites install these. */
    public const PACKAGIST = ['civicrm-core', 'civicrm-packages', 'civicrm-drupal-8', 'civicrm-wordpress'];

    /** Where the ESR branches live; read with a lab.civicrm.org token. */
    public const ESR_PROJECT = 'security/core';

    /**
     * @param Fetcher|null $lab authenticated lab.civicrm.org client; without it ESR branches are not read
     */
    public function __construct(
        private readonly Fetcher $http,
        private readonly Remote $git,
        private readonly ?Fetcher $lab = null,
    ) {
    }

    /** @return list<Check> */
    public function run(Version $v): array
    {
        [$listed, $checkVersions] = $this->versionsJson($v);
        if (self::isEsr($listed)) {
            return [
                $checkVersions,
                new Check(Check::INFO, 'channel', 'ESR release: published to ESR subscribers only, so the public channels are not checked'),
                ...$this->esr($v),
            ];
        }

        $checks = [];
        $manifestJson = $this->http->get(Manifest::url($v));
        $manifest = $manifestJson === null ? null : Manifest::fromJson($v, $manifestJson);
        $checks[] = $manifest === null
            ? new Check(Check::FAIL, 'manifest', 'not published: ' . Manifest::url($v))
            : new Check(Check::OK, 'manifest', sprintf('%d repositories, %d artefacts', count($manifest->git), count($manifest->tar)));

        if ($manifest !== null) {
            array_push($checks, ...$this->checksums($manifest));
        }
        array_push($checks, ...$this->tags($v, $manifest));
        $checks[] = $this->branch($v, $manifest);
        array_push($checks, ...$this->packagist($v, $manifest));
        $checks[] = $checkVersions;
        $checks[] = $this->releaseNotes($v);
        if ($manifest !== null) {
            $checks[] = $this->download($manifest);
        }
        return $checks;
    }

    /** @return list<Check> */
    private function checksums(Manifest $m): array
    {
        $base = Sources::stableDir($m->version) . "civicrm-{$m->version}.SHA256SUMS";
        $sums = $this->http->get($base);
        if ($sums === null) {
            return [new Check(Check::FAIL, 'checksums', "missing: $base")];
        }
        $listed = [];
        foreach (preg_split('/\R/', trim($sums)) as $line) {
            if (preg_match('/^[0-9a-f]{64}\s+\*?(\S+)$/', $line, $mm)) {
                $listed[$mm[1]] = true;
            }
        }
        $missing = array_values(array_filter($m->tar, fn($f) => !isset($listed[$f])));
        $checks = [$missing === []
            ? new Check(Check::OK, 'checksums', sprintf('SHA256SUMS lists all %d artefacts', count($m->tar)))
            : new Check(Check::FAIL, 'checksums', 'SHA256SUMS lacks ' . implode(', ', $missing))];
        $checks[] = $this->http->exists("$base.asc")
            ? new Check(Check::OK, 'signature', 'SHA256SUMS.asc published')
            : new Check(Check::FAIL, 'signature', "missing: $base.asc");
        return $checks;
    }

    /** @return list<Check> */
    private function tags(Version $v, ?Manifest $m): array
    {
        $expected = $m?->git ?? [self::CORE => null];
        $checks = [];
        foreach ($expected as $key => $entry) {
            $repo = Manifest::repoName($key);
            $tag = Manifest::tagFor($key, $v);
            $ref = "refs/tags/$tag";
            $have = $this->git->refs(Sources::gitUrl($repo), [$ref])[$ref] ?? null;
            $name = "tag $repo $tag";
            if ($have === null) {
                $checks[] = new Check(Check::FAIL, $name, 'not pushed');
            } elseif ($entry !== null && $have !== $entry['commit']) {
                $checks[] = new Check(Check::FAIL, $name, sprintf('points at %s, the release was built from %s', substr($have, 0, 10), substr($entry['commit'], 0, 10)));
            } else {
                $checks[] = new Check(Check::OK, $name, substr($have, 0, 10) . ($entry !== null ? ' = manifest' : ''));
            }
        }
        return $checks;
    }

    private function branch(Version $v, ?Manifest $m): Check
    {
        $ref = 'refs/heads/' . $v->branch();
        $head = $this->git->refs(Sources::gitUrl(self::CORE), [$ref])[$ref] ?? null;
        $built = $m?->git[self::CORE]['commit'] ?? null;
        return match (true) {
            $head === null => new Check(Check::INFO, 'branch ' . $v->branch(), 'does not exist in civicrm-core'),
            $built === null => new Check(Check::INFO, 'branch ' . $v->branch(), 'head ' . substr($head, 0, 10)),
            $head === $built => new Check(Check::INFO, 'branch ' . $v->branch(), 'head is the release commit; nothing unreleased'),
            default => new Check(Check::INFO, 'branch ' . $v->branch(), 'head ' . substr($head, 0, 10) . " has moved past $v: unreleased commits wait for the next patch release"),
        };
    }

    /** @return list<Check> */
    private function packagist(Version $v, ?Manifest $m): array
    {
        $checks = [];
        foreach (self::PACKAGIST as $repo) {
            if ($m !== null && !isset($m->git[$repo])) {
                continue;
            }
            $name = "packagist civicrm/$repo";
            $json = $this->http->get(Sources::packagist($repo));
            if ($json === null) {
                $checks[] = new Check(Check::FAIL, $name, 'package not found: ' . Sources::packagist($repo));
                continue;
            }
            $entry = Packagist::version($json, "civicrm/$repo", (string) $v);
            $ref = $entry['source']['reference'] ?? null;
            $built = $m?->git[$repo]['commit'] ?? null;
            $checks[] = match (true) {
                $entry === null => new Check(Check::FAIL, $name, "$v not listed: composer cannot install it"),
                $ref === null => new Check(Check::FAIL, $name, "$v listed without a source reference"),
                $built !== null && $ref !== $built => new Check(Check::FAIL, $name, sprintf('%s resolves to %s, the tarballs were built from %s', $v, substr($ref, 0, 10), substr($built, 0, 10))),
                default => new Check(Check::OK, $name, "$v → " . substr($ref, 0, 10) . ($built !== null ? ' = manifest' : '')),
            };
        }
        return $checks;
    }

    /**
     * The release record versions.json holds for $v, if any, and the check on it.
     *
     * @return array{0: array<string, mixed>|null, 1: Check}
     */
    private function versionsJson(Version $v): array
    {
        $json = $this->http->get(Sources::versionsJson());
        if ($json === null) {
            return [null, new Check(Check::FAIL, 'versions.json', 'not reachable: ' . Sources::versionsJson())];
        }
        $d = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $branch = $d[$v->branch()] ?? null;
        if ($branch === null) {
            return [null, new Check(Check::FAIL, 'versions.json', "branch {$v->branch()} not listed")];
        }
        foreach ($branch['releases'] ?? [] as $r) {
            if (($r['version'] ?? null) === (string) $v) {
                $flags = !empty($r['security']) && $r['security'] !== 'false' ? ', security' : '';
                return [$r, new Check(Check::OK, 'versions.json', "listed, released {$r['date']}$flags (branch status: {$branch['status']})")];
            }
        }
        return [null, new Check(Check::FAIL, 'versions.json', "$v not listed: the in-app upgrade check and the download page do not offer it")];
    }

    /**
     * versions.json marks an ESR release only by a link to civicrm.org/esr in its message.
     *
     * @param array<string, mixed>|null $release
     */
    public static function isEsr(?array $release): bool
    {
        return $release !== null && preg_match('~civicrm\.org/esr\b~i', (string) ($release['message'] ?? '')) === 1;
    }

    /**
     * Version and backlog of the ESR branches. Information only: which branch an ESR
     * release is cut from is not recorded anywhere crel can read.
     *
     * @return list<Check>
     */
    private function esr(Version $v): array
    {
        if ($this->lab === null) {
            return [new Check(Check::INFO, 'esr branches', 'not read: set CREL_LAB_TOKEN to a lab.civicrm.org token with read_api and access to ' . self::ESR_PROJECT)];
        }
        $checks = [];
        foreach (['esr-current', 'esr-security'] as $branch) {
            $xml = $this->lab->get(Sources::labApi(self::ESR_PROJECT, 'repository/files/xml%2Fversion.xml/raw?ref=' . $branch));
            $checks[] = $xml === null
                ? new Check(Check::INFO, "esr $branch", 'branch or xml/version.xml not found in ' . self::ESR_PROJECT)
                : new Check(Check::INFO, "esr $branch", 'carries version ' . (preg_match('~<version_no>([^<]+)~', $xml, $m) ? $m[1] : '?'));
        }
        $cmp = $this->lab->get(Sources::labApi(self::ESR_PROJECT, 'repository/compare?from=esr-current&to=esr-security&straight=true'));
        if ($cmp !== null) {
            $n = count(json_decode($cmp, true, flags: JSON_THROW_ON_ERROR)['commits'] ?? []);
            $checks[] = new Check(Check::INFO, 'esr backlog', "esr-security is $n commits ahead of esr-current");
        }
        return $checks;
    }

    private function releaseNotes(Version $v): Check
    {
        $url = Sources::rawFile(self::CORE, (string) $v, "release-notes/$v.md");
        return $this->http->exists($url)
            ? new Check(Check::OK, 'release notes', "release-notes/$v.md is in the tag")
            : new Check(Check::FAIL, 'release notes', "release-notes/$v.md is not in tag $v");
    }

    private function download(Manifest $m): Check
    {
        $file = $m->tar['Standalone'] ?? reset($m->tar);
        $url = Sources::download($file);
        return $this->http->exists($url)
            ? new Check(Check::OK, 'download', "$url answers")
            : new Check(Check::FAIL, 'download', "$url does not answer");
    }
}
