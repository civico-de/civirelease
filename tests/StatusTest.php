<?php

declare(strict_types=1);

namespace Crel\Tests;

use Crel\Check;
use Crel\Manifest;
use Crel\Sources;
use Crel\Status;
use Crel\Version;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fakes.php';

final class StatusTest extends TestCase
{
    private const F = __DIR__ . '/fixtures';

    /** Everything 6.20.4 published, as it stood on its release day. */
    private function published(): array
    {
        $v = Version::parse('6.20.4');
        $dir = Sources::stableDir($v);
        $http = [
            Manifest::url($v) => file_get_contents(self::F . '/civicrm-6.20.4.json'),
            "{$dir}civicrm-6.20.4.SHA256SUMS" => file_get_contents(self::F . '/civicrm-6.20.4.SHA256SUMS'),
            "{$dir}civicrm-6.20.4.SHA256SUMS.asc" => 'sig',
            Sources::versionsJson() => file_get_contents(self::F . '/versions.json'),
            Sources::rawFile('civicrm-core', '6.20.4', 'release-notes/6.20.4.md') => '# notes',
            Sources::download('civicrm-6.20.4-standalone.tar.gz') => 'tar',
        ];
        foreach (Status::PACKAGIST as $repo) {
            $http[Sources::packagist($repo)] = file_get_contents(self::F . "/packagist-$repo.json");
        }
        $m = Manifest::fromJson($v, $http[Manifest::url($v)]);
        $git = [];
        foreach ($m->git as $key => $e) {
            $git[Sources::gitUrl(Manifest::repoName($key))]['refs/tags/' . Manifest::tagFor($key, $v)] = $e['commit'];
        }
        $git[Sources::gitUrl('civicrm-core')]['refs/heads/6.20'] = $m->git['civicrm-core']['commit'];
        return [$http, $git];
    }

    /** @return array<string, Check> */
    private function check(array $http, array $git, string $v = '6.20.4', ?array $lab = null): array
    {
        $checks = (new Status(new FakeFetcher($http), new FakeRemote($git), $lab === null ? null : new FakeFetcher($lab)))->run(Version::parse($v));
        $byName = [];
        foreach ($checks as $c) {
            $byName[$c->name] = $c;
        }
        return $byName;
    }

    public function testAPublishedReleaseRaisesNoFailure(): void
    {
        [$http, $git] = $this->published();
        $checks = $this->check($http, $git);
        $failing = array_filter($checks, fn(Check $c) => $c->level === Check::FAIL);
        self::assertSame([], array_keys($failing));
        self::assertCount(18, $checks);
        self::assertSame('6.20.4 → e9096da8e8 = manifest', $checks['packagist civicrm/civicrm-core']->detail);
        self::assertSame('7 repositories, 7 artefacts', $checks['manifest']->detail);
        self::assertStringContainsString('nothing unreleased', $checks['branch 6.20']->detail);
        self::assertSame(Check::OK, $checks['tag civicrm-drupal 7.x-6.20.4']->level);
    }

    public function testAnUnreleasedVersionListsWhatIsMissing(): void
    {
        [$http, $git] = $this->published();
        $checks = $this->check($http, $git, '6.20.5');
        self::assertSame(
            [
                'manifest', 'tag civicrm-core 6.20.5',
                'packagist civicrm/civicrm-core', 'packagist civicrm/civicrm-packages',
                'packagist civicrm/civicrm-drupal-8', 'packagist civicrm/civicrm-wordpress',
                'versions.json', 'release notes',
            ],
            array_keys(array_filter($checks, fn(Check $c) => $c->level === Check::FAIL)),
        );
        self::assertStringContainsString('not pushed', $checks['tag civicrm-core 6.20.5']->detail);
    }

    public function testATagOnAnotherCommitThanTheBuildFails(): void
    {
        [$http, $git] = $this->published();
        $git[Sources::gitUrl('civicrm-wordpress')]['refs/tags/6.20.4'] = str_repeat('a', 40);
        $c = $this->check($http, $git)['tag civicrm-wordpress 6.20.4'];
        self::assertSame(Check::FAIL, $c->level);
        self::assertSame('points at aaaaaaaaaa, the release was built from 5d5af373cc', $c->detail);
    }

    public function testMissingSignatureAndChecksumLineFail(): void
    {
        [$http, $git] = $this->published();
        $dir = Sources::stableDir(Version::parse('6.20.4'));
        unset($http["{$dir}civicrm-6.20.4.SHA256SUMS.asc"]);
        $http["{$dir}civicrm-6.20.4.SHA256SUMS"] = preg_replace('/^.*wordpress\.zip\n/m', '', $http["{$dir}civicrm-6.20.4.SHA256SUMS"]);
        $checks = $this->check($http, $git);
        self::assertSame(Check::FAIL, $checks['signature']->level);
        self::assertSame('SHA256SUMS lacks civicrm-6.20.4-wordpress.zip', $checks['checksums']->detail);
    }

    public function testABranchAheadOfTheReleaseIsInformation(): void
    {
        [$http, $git] = $this->published();
        $git[Sources::gitUrl('civicrm-core')]['refs/heads/6.20'] = str_repeat('b', 40);
        $c = $this->check($http, $git)['branch 6.20'];
        self::assertSame(Check::INFO, $c->level);
        self::assertStringContainsString('has moved past 6.20.4', $c->detail);
    }

    public function testAVersionMissingFromVersionsJsonFails(): void
    {
        [$http, $git] = $this->published();
        $d = json_decode($http[Sources::versionsJson()], true);
        $d['6.20']['releases'] = array_values(array_filter($d['6.20']['releases'], fn($r) => $r['version'] !== '6.20.4'));
        $http[Sources::versionsJson()] = json_encode($d);
        $c = $this->check($http, $git)['versions.json'];
        self::assertSame(Check::FAIL, $c->level);
        self::assertStringContainsString('in-app upgrade check', $c->detail);
    }

    public function testPackagistOnAnotherCommitThanTheTarballsFails(): void
    {
        [$http, $git] = $this->published();
        $url = Sources::packagist('civicrm-packages');
        $http[$url] = str_replace('bf78d41375c7b9d68bf597880ae0dc0df6aaa554', str_repeat('c', 40), $http[$url]);
        $c = $this->check($http, $git)['packagist civicrm/civicrm-packages'];
        self::assertSame(Check::FAIL, $c->level);
        self::assertSame('6.20.4 resolves to cccccccccc, the tarballs were built from bf78d41375', $c->detail);
    }

    /** An ESR release is not public; checking the public channels would be a false alarm. */
    public function testAnEsrReleaseRaisesNoFailure(): void
    {
        [$http, $git] = $this->published();
        $d = json_decode($http[Sources::versionsJson()], true);
        $d['6.20']['releases'][] = ['version' => '6.20.9', 'date' => '2026-12-02', 'security' => 'true',
            'message' => "Fix security issues (<a href='https://civicrm.org/esr'>ESR</a>)"];
        $http[Sources::versionsJson()] = json_encode($d);

        $checks = $this->check($http, $git, '6.20.9');
        self::assertSame(['versions.json', 'channel', 'esr branches'], array_keys($checks));
        self::assertSame([], array_filter($checks, fn(Check $c) => $c->level === Check::FAIL));

        $api = fn(string $path) => Sources::labApi(Status::ESR_PROJECT, $path);
        $lab = [
            $api('repository/files/xml%2Fversion.xml/raw?ref=esr-current') => '<version_no>6.20.8</version_no>',
            $api('repository/files/xml%2Fversion.xml/raw?ref=esr-security') => '<version_no>6.20.9</version_no>',
            $api('repository/compare?from=esr-current&to=esr-security&straight=true') => '{"commits":[{},{},{}]}',
        ];
        $checks = $this->check($http, $git, '6.20.9', $lab);
        self::assertSame('carries version 6.20.8', $checks['esr esr-current']->detail);
        self::assertSame('esr-security is 3 commits ahead of esr-current', $checks['esr backlog']->detail);
        self::assertSame([], array_filter($checks, fn(Check $c) => $c->level === Check::FAIL));
    }
}
