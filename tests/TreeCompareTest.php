<?php

declare(strict_types=1);

namespace Crel\Tests;

use Crel\Compare;
use Crel\Fs;
use Crel\Proc;
use Crel\Tree;
use PHPUnit\Framework\TestCase;

final class TreeCompareTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/crel-test-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        Fs::remove($this->tmp);
    }

    /** @param array<string, string> $files */
    private function tree(string $name, array $files): string
    {
        $root = "$this->tmp/$name/civicrm";
        foreach ($files as $path => $content) {
            @mkdir(dirname("$root/$path"), 0775, true);
            file_put_contents("$root/$path", $content);
        }
        return "$this->tmp/$name";
    }

    private function tarball(string $dir, int $mtime): string
    {
        Proc::capture(['find', $dir, '-exec', 'touch', '-d', '@' . $mtime, '{}', '+']);
        $file = "$dir.tar.gz";
        Proc::capture(['tar', '-czf', $file, '-C', $dir, 'civicrm']);
        return $file;
    }

    public function testSameContentWithOtherTimestampsIsIdentical(): void
    {
        $files = ['a.php' => "<?php\n", 'ext/x/info.xml' => '<x/>'];
        $a = $this->tarball($this->tree('a', $files), 1000);
        $b = $this->tarball($this->tree('b', $files), 2000);
        $r = (new Compare($this->tmp))->archives($a, $b);
        self::assertTrue($r['identical']);
        self::assertFalse($r['result']['archive_identical']);
        self::assertStringContainsString('content: identical, 2 files', $r['report']);
    }

    public function testChangedMissingAndExtraFilesAreReportedWithADiff(): void
    {
        $a = $this->tarball($this->tree('a', ['v.php' => "one\n", 'ext/kept/k.php' => 'k', 'ext/gone/a.php' => '1', 'ext/gone/b.php' => '2']), 1);
        $b = $this->tarball($this->tree('b', ['v.php' => "two\n", 'ext/kept/k.php' => 'k', 'new.txt' => 'n']), 1);
        $r = (new Compare($this->tmp))->archives($a, $b);
        self::assertFalse($r['identical']);
        self::assertSame(['civicrm/v.php'], $r['result']['changed']);
        self::assertSame(['civicrm/new.txt'], $r['result']['only_b']);
        // The missing directory shows once, not once per file.
        self::assertStringContainsString("only in a:\n  civicrm/ext/gone/\n", $r['report']);
        self::assertStringContainsString("-one\n+two", $r['report']);
        self::assertStringContainsString('content: 1 changed, 2 only in a, 1 only in b, 0 mode only (of 4 files in a)', $r['report']);
    }

    public function testExecutableBitAloneIsAModeDifference(): void
    {
        $a = ['f' => 'file:abc', 'x' => 'file:abc:x', 'l' => 'link:target-x'];
        $b = ['f' => 'file:abc:x', 'x' => 'file:abc:x', 'l' => 'link:target-'];
        $d = Tree::diff($a, $b);
        self::assertSame(['f'], $d['mode']);
        self::assertSame(['l'], $d['changed']);
    }

    public function testIndexRecordsLinksAndExecutables(): void
    {
        $root = $this->tree('i', ['bin/run' => '#!/bin/sh']);
        chmod("$root/civicrm/bin/run", 0755);
        symlink('bin/run', "$root/civicrm/run");
        $i = Tree::index($root);
        self::assertSame('dir', $i['civicrm/bin']);
        self::assertSame('link:bin/run', $i['civicrm/run']);
        self::assertStringEndsWith(':x', $i['civicrm/bin/run']);
    }

    public function testCollapseKeepsSiblingsWithACommonPrefix(): void
    {
        self::assertSame(['a', 'a-b', 'c/d'], Tree::collapse(['a', 'a-b', 'a/x', 'a/x/y', 'c/d']));
    }
}
