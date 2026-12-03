<?php

declare(strict_types=1);

namespace Crel\Tests;

use Crel\ComposerCheck;
use PHPUnit\Framework\TestCase;

final class ComposerCheckTest extends TestCase
{
    public function testReadsThePackagesComposerRefusedForAdvisories(): void
    {
        $out = file_get_contents(__DIR__ . '/fixtures/composer-blocked-6.20.4.txt');
        self::assertSame(['phpoffice/phpspreadsheet'], ComposerCheck::blockedPackages($out));
    }

    public function testAResolvingUpdateBlocksNothing(): void
    {
        self::assertSame([], ComposerCheck::blockedPackages("Lock file operations: 120 installs\n  - Locking civicrm/civicrm-core (6.20.4)\n"));
    }
}
