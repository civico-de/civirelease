<?php

declare(strict_types=1);

namespace Crel;

/**
 * The civicrm-X.Y.Z.json a release publishes: the commit of every source repository and
 * the artefact file per distribution.
 */
final readonly class Manifest
{
    /**
     * @param array<string, array{branch: string, commit: string}> $git keyed like "civicrm-drupal@7.x"
     * @param array<string, string> $tar distribution => file name
     */
    private function __construct(
        public Version $version,
        public array $git,
        public array $tar,
        public ?int $timestamp,
    ) {
    }

    public static function url(Version $v): string
    {
        return Sources::stableDir($v) . "civicrm-$v.json";
    }

    public static function fromJson(Version $v, string $json): self
    {
        $d = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($d['git'] ?? null) || !is_array($d['tar'] ?? null)) {
            throw new Failure("Manifest for $v has no git or tar section");
        }
        foreach ($d['git'] as $key => $entry) {
            if (!preg_match('/^[0-9a-f]{40}$/', (string) ($entry['commit'] ?? ''))) {
                throw new Failure("Manifest for $v: $key has no commit");
            }
        }
        return new self($v, $d['git'], $d['tar'], isset($d['timestamp']['epoch']) ? (int) $d['timestamp']['epoch'] : null);
    }

    /** "civicrm-drupal@7.x" => "civicrm-drupal" */
    public static function repoName(string $key): string
    {
        return explode('@', $key, 2)[0];
    }

    /** The tag a release carries in a repository: "7.x-6.20.4" for "civicrm-drupal@7.x", else "6.20.4". */
    public static function tagFor(string $key, Version $v): string
    {
        $parts = explode('@', $key, 2);
        return isset($parts[1]) ? "{$parts[1]}-$v" : (string) $v;
    }
}
