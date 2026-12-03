<?php

declare(strict_types=1);

namespace Crel;

/**
 * Drafts release notes for a range of civicrm-core from git alone: one entry per merged
 * pull request, a synopsis pre-filled from the changed paths, and credits resolved through
 * core's contributor-key.yml. The draft is for the editors, not for publishing as is.
 */
final class Notes
{
    private const REPO = 'civicrm-core';

    /** Synopsis rows of the release-notes template and the paths that suggest a "yes". */
    public const SYNOPSIS = [
        'Change the database schema?' => '#^(schema/|xml/schema/|ext/[^/]+/schema/|CRM/Upgrade/Incremental/sql/)#',
        'Alter the API?' => '#^(Civi/Api4/|api/v3/|ext/[^/]+/Civi/Api4/)#',
        'Require attention to configuration options?' => '#^(settings/|ext/[^/]+/settings/|xml/templates/message_templates/|CRM/Core/Permission\.php$)#',
        'Fix problems installing or upgrading to a previous version?' => '#^(setup/|install/|CRM/Upgrade/)#',
    ];

    /** Version bumps, branch merges and commits about the release-notes file itself. */
    private const MECHANICS = '~^(Set version to |Merge branch \'|Merge remote-tracking branch )|release-notes/|^(release notes|RNs?)\b|\b(release notes|RNs?)$~i';

    /** An issue reference such as dev/core#123 or security/core#45, the form lab.civicrm.org uses. */
    private const ISSUE_REF = '~\b([a-z][a-z0-9-]*)/([a-z][a-z0-9-]*)#(\d+)\b~i';

    public function __construct(private readonly string $workDir)
    {
    }

    public function draft(string $from, string $to, string $released): string
    {
        $git = $this->mirror();
        $log = Proc::capture(['git', '-C', $git, 'log', '--first-parent', '--format=%H%x1f%an%x1f%s%x1f%b%x1e', "$from..$to"]);
        $paths = array_values(array_filter(explode("\n", Proc::capture(['git', '-C', $git, 'diff', '--name-only', $from, $to]))));
        $keyYaml = Proc::capture(['git', '-C', $git, 'show', "$to:contributor-key.yml"]);
        return self::render($to, $released, "$from..$to", self::parseLog($log), $paths, self::parseContributorKey($keyYaml));
    }

    /**
     * @return list<array{kind: string, sha: string, author: string, title: string, pr: ?int, handle: ?string}>
     *   kind is "pr", "direct" or "mechanics"
     */
    public static function parseLog(string $log): array
    {
        $out = [];
        foreach (explode("\x1e", $log) as $rec) {
            $rec = ltrim($rec, "\n");
            if ($rec === '') {
                continue;
            }
            [$sha, $author, $subject, $body] = array_pad(explode("\x1f", $rec), 4, '');
            $e = ['kind' => 'direct', 'sha' => $sha, 'author' => $author, 'title' => trim($subject), 'pr' => null, 'handle' => null];
            if (preg_match('/^Merge pull request #(\d+) from ([^\/\s]+)\//', $subject, $m)) {
                $e['kind'] = 'pr';
                $e['pr'] = (int) $m[1];
                $e['handle'] = $m[2];
                $e['title'] = trim(strtok(trim($body), "\n") ?: $subject);
            } elseif (preg_match('/^(.*\S)\s+\(#(\d+)\)$/', $subject, $m)) {
                $e['kind'] = 'pr';
                $e['pr'] = (int) $m[2];
                $e['title'] = $m[1];
            }
            if ($e['kind'] === 'direct' && preg_match(self::MECHANICS, $e['title']) && !preg_match(self::ISSUE_REF, $e['title'])) {
                $e['kind'] = 'mechanics';
            }
            $out[] = $e;
        }
        return $out;
    }

    /** @return array<string, array{name: string, organization: ?string}> keyed by lower-case GitHub handle and by name */
    public static function parseContributorKey(string $yaml): array
    {
        $out = [];
        foreach (preg_split('/\n(?=- )/', $yaml) as $block) {
            $fields = [];
            foreach (explode("\n", $block) as $line) {
                if (preg_match('/^-?\s*(github|name|organization)\s*:\s*(.*?)\s*$/', $line, $m)) {
                    $fields[$m[1]] = $m[2];
                }
            }
            if (!isset($fields['name'])) {
                continue;
            }
            $entry = ['name' => $fields['name'], 'organization' => ($fields['organization'] ?? '') ?: null];
            if (isset($fields['github'])) {
                $out[strtolower($fields['github'])] = $entry;
            }
            $out['name:' . strtolower($fields['name'])] ??= $entry;
        }
        return $out;
    }

    /** "SearchKit - Fix x" => "_SearchKit_: Fix x"; links issue references such as dev/core#123. */
    public static function formatTitle(string $title, ?int $pr): string
    {
        $refs = [];
        if (preg_match_all(self::ISSUE_REF, $title, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $refs[] = sprintf('[%s/%s#%s](%s)', $m[1], $m[2], $m[3], Sources::labIssue($m[1], $m[2], (int) $m[3]));
            }
            // Leading references move into the link list; the rest of the title stays as written.
            $title = trim(preg_replace('~^(\s*[\[(]?[a-z][a-z0-9-]*/[a-z][a-z0-9-]*#\d+[\])]?\s*[-:,]?)+\s*~i', '', $title)) ?: $title;
        }
        if (preg_match('/^([^-:#\/]{2,30}?)\s+-\s+(.+)$/', $title, $m) && str_word_count($m[1]) <= 3) {
            $title = "_{$m[1]}_: {$m[2]}";
        }
        if ($pr !== null) {
            $refs[] = sprintf('[#%d](%s)', $pr, Sources::pullRequest(self::REPO, $pr));
        }
        return $refs === [] ? $title : sprintf('%s (%s)', $title, implode(': ', $refs));
    }

    /**
     * @param list<string> $paths
     * @return array<string, list<string>> row => matching paths
     */
    public static function synopsis(array $paths): array
    {
        $out = [];
        foreach (self::SYNOPSIS as $row => $re) {
            $out[$row] = array_values(array_filter($paths, fn($p) => preg_match($re, $p) === 1));
        }
        return $out;
    }

    /**
     * @param list<array{kind: string, sha: string, author: string, title: string, pr: ?int, handle: ?string}> $entries
     * @param list<string> $paths
     * @param array<string, array{name: string, organization: ?string}> $key
     */
    public static function render(string $version, string $released, string $range, array $entries, array $paths, array $key): string
    {
        $prs = array_filter($entries, fn($e) => $e['kind'] === 'pr');
        $direct = array_filter($entries, fn($e) => $e['kind'] === 'direct');
        $skipped = count($entries) - count($prs) - count($direct);

        $md = [];
        $md[] = "# CiviCRM $version";
        $md[] = '';
        $md[] = "Released $released";
        $md[] = '';
        $md[] = '- **[Synopsis](#synopsis)**';
        $md[] = '- **[Changes](#changes)**';
        $md[] = '- **[Credits](#credits)**';
        $md[] = '- **[Feedback](#feedback)**';
        $md[] = '';
        $md[] = sprintf('<!-- Draft by `crel notes` from %s. Pull requests: %d, commits without one: %d, release-mechanics commits left out: %d. -->', $range, count($prs), count($direct), $skipped);
        $md[] = '';
        $md[] = '## <a name="synopsis"></a>Synopsis';
        $md[] = '';
        $md[] = '| *Does this version...?*                                         |          |';
        $md[] = '| --------------------------------------------------------------- | -------- |';
        foreach (self::synopsis($paths) as $row => $hits) {
            $cell = $hits === [] ? 'no' : '**check**';
            $evidence = $hits === [] ? '' : ' <!-- ' . implode(', ', array_slice($hits, 0, 5)) . (count($hits) > 5 ? sprintf(', … %d more', count($hits) - 5) : '') . ' -->';
            $md[] = sprintf('| %-63s | %-8s |%s', $row, $cell, $evidence);
        }
        $md[] = sprintf('| %-63s | %-8s |', 'Introduce features?', '?');
        $md[] = sprintf('| %-63s | %-8s |', 'Fix bugs?', '?');
        $security = array_values(array_filter($entries, fn($e) => $e['kind'] !== 'mechanics' && preg_match('~\bsecurity/[a-z0-9-]+#\d+~i', $e['title'])));
        $md[] = sprintf('| %-63s | %-8s |%s', 'Fix security vulnerabilities?', $security === [] ? '?' : '**check**', $security === [] ? '' : sprintf(' <!-- %d commits reference security/ issues -->', count($security)));
        $md[] = '';
        $md[] = '## <a name="changes"></a>Changes';
        $md[] = '';
        $md[] = '<!-- Sort into features, bugs and miscellany; merge entries that belong together. -->';
        $md[] = '';
        foreach ($prs as $e) {
            $md[] = '* **' . self::formatTitle($e['title'], $e['pr']) . '**';
        }
        if ($direct !== []) {
            $md[] = '';
            $md[] = '### Commits without a pull request';
            $md[] = '';
            foreach ($direct as $e) {
                $md[] = sprintf('* %s (`%s`)', self::formatTitle($e['title'], null), substr($e['sha'], 0, 10));
            }
        }

        [$credits, $unknown] = self::credits($entries, $key);
        $md[] = '';
        $md[] = '## <a name="credits"></a>Credits';
        $md[] = '';
        $md[] = 'This release was developed by the following authors and reviewers:';
        $md[] = '';
        $md[] = wordwrap(implode('; ', $credits) . ';', 88);
        if ($unknown !== []) {
            $md[] = '';
            $md[] = '<!-- Not in contributor-key.yml (add them there): ' . implode(', ', $unknown) . ' -->';
        }
        $md[] = '';
        $md[] = '<!-- Reviewers are not in git; add them from the pull requests. -->';
        $md[] = '';
        $md[] = '## <a name="feedback"></a>Feedback';
        $md[] = '';
        $md[] = 'These release-notes are edited by ___.  If you\'d like to provide';
        $md[] = 'feedback on them, please report an issue at https://lab.civicrm.org/dev/release/.';
        return implode("\n", $md) . "\n";
    }

    /**
     * @param list<array{kind: string, sha: string, author: string, title: string, pr: ?int, handle: ?string}> $entries
     * @param array<string, array{name: string, organization: ?string}> $key
     * @return array{list<string>, list<string>}
     */
    private static function credits(array $entries, array $key): array
    {
        $people = [];
        $unknown = [];
        foreach ($entries as $e) {
            if ($e['kind'] === 'mechanics') {
                continue;
            }
            // A merge commit names the PR author by handle; its git author is the merger, a reviewer.
            $who = $e['handle'] !== null ? [['@' . $e['handle'], $key[strtolower($e['handle'])] ?? null]] : [];
            $who[] = [$e['author'], $key['name:' . strtolower($e['author'])] ?? $key[strtolower($e['author'])] ?? null];
            foreach ($who as [$label, $hit]) {
                if ($hit === null) {
                    $unknown[$label] = $label;
                    $people[$label] = $label;
                    continue;
                }
                $people[$hit['name']] = $hit['name'] . ($hit['organization'] !== null ? " ({$hit['organization']})" : '');
            }
        }
        ksort($people, SORT_STRING | SORT_FLAG_CASE);
        return [array_values($people), array_values($unknown)];
    }

    /** A blobless bare clone of civicrm-core: the history without file contents, a few hundred MB. */
    private function mirror(): string
    {
        $dir = "{$this->workDir}/git/" . self::REPO . '.git';
        if (!is_dir($dir)) {
            @mkdir(dirname($dir), 0775, true);
            fwrite(STDERR, "crel: cloning the history of " . self::REPO . " (first run only)\n");
            Proc::run(['git', 'clone', '-q', '--bare', '--filter=blob:none', Sources::gitUrl(self::REPO), $dir]);
        } else {
            Proc::run(['git', '-C', $dir, 'fetch', '-q', '--tags', 'origin', '+refs/heads/*:refs/heads/*']);
        }
        return $dir;
    }
}
