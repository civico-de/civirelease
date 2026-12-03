<?php

declare(strict_types=1);

namespace Crel\Tests;

use Crel\Check;
use Crel\ComposerCheck;
use Crel\Failure;
use Crel\Fs;
use Crel\Http;
use Crel\Manifest;
use Crel\Notes;
use Crel\Rebuild;
use Crel\Status;
use Crel\UsageError;
use Crel\Version;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fakes.php';

final class ReviewFixesTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/crel-fix-' . bin2hex(random_bytes(4));
        mkdir("$this->tmp/build", 0775, true);
    }

    protected function tearDown(): void
    {
        Fs::remove($this->tmp);
    }

    /** A rate limit or server error says nothing about whether a file is published. */
    public function testOnlyNotFoundMeansMissing(): void
    {
        self::assertTrue(Http::found(200, 'x'));
        self::assertFalse(Http::found(404, 'x'));
        self::assertFalse(Http::found(410, 'x'));
        $this->expectException(Failure::class);
        $this->expectExceptionMessage('HEAD u answered HTTP 429');
        Http::found(429, 'HEAD u');
    }

    public function testComposerPolicyVerdicts(): void
    {
        self::assertSame(Check::OK, ComposerCheck::policyCheck(0, '', 4)->level);

        $blocked = ComposerCheck::policyCheck(2, file_get_contents(__DIR__ . '/fixtures/composer-blocked-6.20.4.txt'), 4);
        self::assertSame(Check::FAIL, $blocked->level);
        self::assertStringStartsWith('composer refuses phpoffice/phpspreadsheet for security advisories; core marks 4', $blocked->detail);

        $other = ComposerCheck::policyCheck(2, "Problem 1\n  - civicrm/civicrm-core 9.9.9 requires php ^9 -> your php version does not satisfy that requirement.\n", 0);
        self::assertSame(Check::FAIL, $other->level);
        self::assertStringStartsWith('does not resolve (exit 2): Problem 1', $other->detail);
    }

    public function testAPullRequestAboutReleaseNotesIsNotMechanics(): void
    {
        $e = Notes::parseLog("a1\x1fAnn\x1fFix broken release notes link (#123)\x1f\x1e");
        self::assertSame(['pr', 123], [$e[0]['kind'], $e[0]['pr']]);
    }

    public function testOnlyCommitsAboutTheNotesFileAreMechanics(): void
    {
        $log = '';
        foreach (['Fix broken release notes link', 'Release Notes update', 'Add in class scanner bug fix into RNs', 'Add release-notes/6.20.4.md', 'tidy RNs'] as $i => $s) {
            $log .= "s$i\x1fA\x1f$s\x1f\x1e";
        }
        self::assertSame(['direct', 'mechanics', 'mechanics', 'mechanics', 'mechanics'], array_column(Notes::parseLog($log), 'kind'));
    }

    public function testEsrIsRecognisedByItsLinkOnly(): void
    {
        self::assertTrue(Status::isEsr(['message' => "Fixes (<a href='https://CiviCRM.org/esr'>x</a>)"]));
        // A public release may mention ESR without being one.
        self::assertFalse(Status::isEsr(['message' => 'Also fixes an ESR upgrade regression']));
        self::assertFalse(Status::isEsr(['message' => 'Fix regressions in CiviContribute']));
        self::assertFalse(Status::isEsr(null));
    }

    private function rebuild(string $out): void
    {
        $m = Manifest::fromJson(Version::parse('6.20.4'), file_get_contents(__DIR__ . '/fixtures/civicrm-6.20.4.json'));
        (new Rebuild(new FakeFetcher([]), $this->tmp, "$this->tmp/build"))->build($m, ['standalone'], $out, false);
    }

    public function testANonEmptyOutputDirectoryIsRefusedAndKept(): void
    {
        mkdir("$this->tmp/out");
        file_put_contents("$this->tmp/out/mine.txt", 'keep');
        try {
            $this->rebuild("$this->tmp/out");
            self::fail('expected a UsageError');
        } catch (UsageError $e) {
            self::assertStringContainsString('is not empty', $e->getMessage());
        }
        self::assertFileExists("$this->tmp/out/mine.txt");
    }

    public function testARelativeOutputDirectoryIsRefused(): void
    {
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage('must be absolute');
        $this->rebuild('releases');
    }

    public function testAnOutputDirectoryInsideTheBuildTreeIsRefused(): void
    {
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage('inside the build');
        $this->rebuild("$this->tmp/build/results");
    }

    public function testASecondRebuildIsRefusedWhileOneRuns(): void
    {
        file_put_contents("$this->tmp/build/running.txt", 'in use');
        $held = fopen("$this->tmp/build.lock", 'c');
        flock($held, LOCK_EX);
        try {
            mkdir("$this->tmp/out");
            file_put_contents("$this->tmp/out/civicrm-6.20.4-standalone.tar.gz", 'being written');
            $m = Manifest::fromJson(Version::parse('6.20.4'), file_get_contents(__DIR__ . '/fixtures/civicrm-6.20.4.json'));
            (new Rebuild(new FakeFetcher([]), $this->tmp, "$this->tmp/build"))->build($m, ['standalone'], "$this->tmp/out", false, replaceOut: true);
            self::fail('expected a Failure');
        } catch (Failure $e) {
            self::assertStringStartsWith('Another rebuild is running', $e->getMessage());
        } finally {
            flock($held, LOCK_UN);
        }
        // Neither the running build nor its output is touched.
        self::assertFileExists("$this->tmp/build/running.txt");
        self::assertFileExists("$this->tmp/out/civicrm-6.20.4-standalone.tar.gz");
    }
}
