<?php

declare(strict_types=1);

namespace Crel;

/** Reads Composer 2 package metadata as Packagist serves it. */
final class Packagist
{
    /**
     * The fully expanded entry of one version, or null when it is not listed.
     * In the "composer/2.0" minified form each entry repeats only the fields that differ
     * from the entry before it, and "__unset" removes an inherited field.
     *
     * @return array<string, mixed>|null
     */
    public static function version(string $json, string $package, string $version): ?array
    {
        $d = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $entries = $d['packages'][$package] ?? [];
        $minified = ($d['minified'] ?? null) === 'composer/2.0';
        $current = [];
        foreach ($entries as $entry) {
            if ($minified) {
                foreach ($entry as $k => $val) {
                    if ($val === '__unset') {
                        unset($current[$k]);
                    } else {
                        $current[$k] = $val;
                    }
                }
            } else {
                $current = $entry;
            }
            if (($current['version'] ?? null) === $version) {
                return $current;
            }
        }
        return null;
    }
}
