<?php

declare(strict_types=1);

namespace Crel\Tests;

use Crel\Notes;
use PHPUnit\Framework\TestCase;

final class NotesTest extends TestCase
{
    private const F = __DIR__ . '/fixtures';

    public function testParseLogClassifiesThe6204Range(): void
    {
        $entries = Notes::parseLog(file_get_contents(self::F . '/log-6.20.3..6.20.4.txt'));
        $kinds = array_count_values(array_column($entries, 'kind'));
        self::assertSame(['mechanics' => 4, 'direct' => 27, 'pr' => 1], $kinds);
        $pr = array_values(array_filter($entries, fn($e) => $e['kind'] === 'pr'))[0];
        self::assertSame(38399, $pr['pr']);
        self::assertSame('ClassScanner - CLI flush leaves web requests with a stale class index (6.20)', $pr['title']);
    }

    public function testParseLogReadsSquashMergesAndKeepsReferencedNotesWork(): void
    {
        $log = "a1\x1fAnn\x1fSearchKit - Fix sort (#123)\x1f\x1e"
            . "a2\x1fBob\x1fdev/core#9 Fix release notes link\x1f\x1e";
        $e = Notes::parseLog($log);
        self::assertSame(['pr', 123, 'SearchKit - Fix sort'], [$e[0]['kind'], $e[0]['pr'], $e[0]['title']]);
        self::assertSame('direct', $e[1]['kind']);
    }

    /** @dataProvider titles */
    public function testFormatTitle(string $in, ?int $pr, string $out): void
    {
        self::assertSame($out, Notes::formatTitle($in, $pr));
    }

    public static function titles(): array
    {
        return [
            'area' => ['SearchKit - Fix sort', 5, '_SearchKit_: Fix sort ([#5](https://github.com/civicrm/civicrm-core/pull/5))'],
            'leading refs' => [
                'security/core#292 security/core#290 Ensure edit permission',
                null,
                'Ensure edit permission ([security/core#292](https://lab.civicrm.org/security/core/-/issues/292): [security/core#290](https://lab.civicrm.org/security/core/-/issues/290))',
            ],
            'ref then area' => [
                'dev/core#1 - Afform - Load ids',
                null,
                '_Afform_: Load ids ([dev/core#1](https://lab.civicrm.org/dev/core/-/issues/1))',
            ],
            'long left side is no area' => ['Make the contact summary much faster - part two', null, 'Make the contact summary much faster - part two'],
            'only a ref keeps the text' => ['dev/core#7', null, 'dev/core#7 ([dev/core#7](https://lab.civicrm.org/dev/core/-/issues/7))'],
        ];
    }

    public function testContributorKeyResolvesHandlesAndNames(): void
    {
        $key = Notes::parseContributorKey(file_get_contents(self::F . '/contributor-key.yml'));
        self::assertSame(['name' => 'Alan Dixon', 'organization' => 'Blackfly Solutions'], $key['adixon']);
        self::assertSame(['name' => 'Adrian', 'organization' => 'Future Processing'], $key['adriano66']);
        self::assertSame(['name' => 'Alexander Ferreras', 'organization' => null], $key['name:alexander ferreras']);
    }

    public function testSynopsisNamesTheEvidence(): void
    {
        $s = Notes::synopsis(['CRM/Upgrade/Incremental/sql/6.21.alpha1.mysql.tpl', 'Civi/Api4/Contact.php', 'README.md']);
        self::assertSame(['CRM/Upgrade/Incremental/sql/6.21.alpha1.mysql.tpl'], $s['Change the database schema?']);
        self::assertSame(['Civi/Api4/Contact.php'], $s['Alter the API?']);
        self::assertSame(['CRM/Upgrade/Incremental/sql/6.21.alpha1.mysql.tpl'], $s['Fix problems installing or upgrading to a previous version?']);
        self::assertSame([], $s['Require attention to configuration options?']);
    }

    public function testRenderCreditsAuthorsAndMergersAndFlagsUnknownOnes(): void
    {
        $entries = [
            ['kind' => 'pr', 'sha' => 's1', 'author' => 'Alan Dixon', 'title' => 'Fix a', 'pr' => 1, 'handle' => 'adriano66'],
            ['kind' => 'direct', 'sha' => 's2', 'author' => 'someone-new', 'title' => 'security/core#3 Fix b', 'pr' => null, 'handle' => null],
            ['kind' => 'mechanics', 'sha' => 's3', 'author' => 'Release Bot', 'title' => 'Set version to 9.9.9', 'pr' => null, 'handle' => null],
        ];
        $key = Notes::parseContributorKey(file_get_contents(self::F . '/contributor-key.yml'));
        $md = Notes::render('9.9.9', 'TBD', '9.9.8..9.9.9', $entries, ['schema/Contact/Contact.entityType.php'], $key);
        self::assertStringContainsString('Adrian (Future Processing); Alan Dixon (Blackfly Solutions); someone-new;', $md);
        self::assertStringContainsString('Not in contributor-key.yml (add them there): someone-new', $md);
        self::assertStringNotContainsString('Release Bot', $md);
        self::assertMatchesRegularExpression('/Change the database schema\?\s+\| \*\*check\*\* \|/', $md);
        self::assertMatchesRegularExpression('/Fix security vulnerabilities\?\s+\| \*\*check\*\* \| <!-- 1 commits/', $md);
        self::assertStringContainsString("* **Fix a ([#1](https://github.com/civicrm/civicrm-core/pull/1))**", $md);
        self::assertStringContainsString('Pull requests: 1, commits without one: 1, release-mechanics commits left out: 1.', $md);
    }
}
