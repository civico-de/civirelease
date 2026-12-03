<?php

declare(strict_types=1);

namespace Crel\Tests;

use Crel\Args;
use Crel\Failure;
use Crel\GitRemote;
use Crel\Manifest;
use Crel\Rebuild;
use Crel\UsageError;
use Crel\Version;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fakes.php';

final class SmallPartsTest extends TestCase
{
    public function testVersion(): void
    {
        $v = Version::parse('6.20.4');
        self::assertSame('6.20', $v->branch());
        self::assertSame('6.20.3', (string) $v->previousPatch());
        self::assertNull(Version::parse('6.21.0')->previousPatch());
        $this->expectException(UsageError::class);
        Version::parse('6.20');
    }

    public function testManifestTagsAndRepos(): void
    {
        $m = Manifest::fromJson(Version::parse('6.20.4'), file_get_contents(__DIR__ . '/fixtures/civicrm-6.20.4.json'));
        self::assertSame('civicrm-6.20.4-standalone.tar.gz', $m->tar['Standalone']);
        self::assertSame('7.x-6.20.4', Manifest::tagFor('civicrm-drupal@7.x', $m->version));
        self::assertSame('6.20.4', Manifest::tagFor('civicrm-core', $m->version));
        self::assertSame('civicrm-backdrop', Manifest::repoName('civicrm-backdrop@1.x'));
    }

    public function testManifestWithoutCommitsIsRefused(): void
    {
        $this->expectException(Failure::class);
        Manifest::fromJson(Version::parse('1.2.3'), '{"git":{"civicrm-core":{"branch":"x"}},"tar":{}}');
    }

    public function testLsRemotePrefersThePeeledCommit(): void
    {
        $out = "aaa\trefs/tags/1.0\nbbb\trefs/tags/1.0^{}\nccc\trefs/heads/1.0\n";
        self::assertSame(['refs/tags/1.0' => 'bbb', 'refs/heads/1.0' => 'ccc'], GitRemote::parse($out));
    }

    public function testArgs(): void
    {
        $a = new Args(['6.20.4', '--dist', 'a,b', '--compare', '--diff=2'], ['compare'], ['dist', 'diff']);
        self::assertSame(['6.20.4'], $a->positional);
        self::assertSame('a,b', $a->value('dist'));
        self::assertTrue($a->flag('compare'));
        self::assertSame(2, $a->int('diff', 3));
        $this->expectException(UsageError::class);
        new Args(['--nope'], [], []);
    }

    public function testRebuildRefusesAnUnknownDistributionBeforeTouchingAnything(): void
    {
        $m = Manifest::fromJson(Version::parse('6.20.4'), file_get_contents(__DIR__ . '/fixtures/civicrm-6.20.4.json'));
        $work = sys_get_temp_dir() . '/crel-untouched-' . bin2hex(random_bytes(4));
        try {
            (new Rebuild(new FakeFetcher([]), $work))->build($m, ['standalone', 'plone'], "$work/out", false);
            self::fail('expected a UsageError');
        } catch (UsageError $e) {
            self::assertStringContainsString('Unknown distribution: plone', $e->getMessage());
        }
        self::assertDirectoryDoesNotExist($work);
    }

    public function testL10nStopsBecauseTheManifestRecordsNoCommitForIt(): void
    {
        $m = Manifest::fromJson(Version::parse('6.20.4'), file_get_contents(__DIR__ . '/fixtures/civicrm-6.20.4.json'));
        $work = sys_get_temp_dir() . '/crel-untouched-' . bin2hex(random_bytes(4));
        try {
            (new Rebuild(new FakeFetcher([]), $work, $work))->build($m, ['l10n'], "$work/out", false);
            self::fail('expected a Failure');
        } catch (Failure $e) {
            self::assertSame('The manifest of 6.20.4 names no commit for l10n, so that source cannot be rebuilt', $e->getMessage());
        }
        self::assertDirectoryDoesNotExist($work);
    }
}
