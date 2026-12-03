<?php

declare(strict_types=1);

namespace Crel\Tests;

use Crel\Packagist;
use PHPUnit\Framework\TestCase;

final class PackagistTest extends TestCase
{
    public function testMinifiedEntriesInheritFromTheEntryBefore(): void
    {
        $json = file_get_contents(__DIR__ . '/fixtures/packagist-civicrm-wordpress.json');
        $e = Packagist::version($json, 'civicrm/civicrm-wordpress', '6.20.4');
        self::assertSame('5d5af373cc1c8a5bb761faf873ae5296561509b2', $e['source']['reference']);
        self::assertNull(Packagist::version($json, 'civicrm/civicrm-wordpress', '6.20.99'));
    }

    public function testUnsetRemovesAnInheritedField(): void
    {
        $json = json_encode(['minified' => 'composer/2.0', 'packages' => ['a/b' => [
            ['version' => '2.0.0', 'source' => ['reference' => 'x'], 'extra' => ['k' => 1]],
            ['version' => '1.0.0', 'extra' => '__unset'],
        ]]]);
        $e = Packagist::version($json, 'a/b', '1.0.0');
        self::assertSame('x', $e['source']['reference']);
        self::assertArrayNotHasKey('extra', $e);
    }
}
