<?php

declare(strict_types=1);

namespace Crel;

/** Where CiviCRM publishes releases. Every URL crel reads is built here. */
final class Sources
{
    public static function stableDir(Version $v): string
    {
        return "https://storage.googleapis.com/civicrm/civicrm-stable/$v/";
    }

    public static function versionsJson(): string
    {
        return 'https://latest.civicrm.org/versions.json';
    }

    public static function download(string $file): string
    {
        return "https://download.civicrm.org/$file";
    }

    public static function gitUrl(string $repo): string
    {
        return "https://github.com/civicrm/$repo.git";
    }

    public static function rawFile(string $repo, string $ref, string $path): string
    {
        return "https://raw.githubusercontent.com/civicrm/$repo/$ref/$path";
    }

    /** Composer 2 metadata of a civicrm/* package on Packagist. */
    public static function packagist(string $repo): string
    {
        return "https://repo.packagist.org/p2/civicrm/$repo.json";
    }

    /** GitLab API path of a lab.civicrm.org project, e.g. "security/core". */
    public static function labApi(string $project, string $path): string
    {
        return 'https://lab.civicrm.org/api/v4/projects/' . rawurlencode($project) . "/$path";
    }

    public static function pullRequest(string $repo, int $n): string
    {
        return "https://github.com/civicrm/$repo/pull/$n";
    }

    public static function labIssue(string $group, string $project, int $n): string
    {
        return "https://lab.civicrm.org/$group/$project/-/issues/$n";
    }
}
