<?php

declare(strict_types=1);

namespace Crel;

/**
 * Installs a release the way composer-based sites get it (Packagist, with the patch,
 * compile and download plugins) and checks it against the tarballs' manifest.
 */
final class ComposerCheck
{
    /** What a composer-based site requires; the CMS integration packages add nothing to core. */
    private const PACKAGES = ['civicrm/civicrm-core', 'civicrm/civicrm-packages'];

    public function __construct(
        private readonly Fetcher $http,
        private readonly string $workDir,
    ) {
    }

    /** @return list<Check> */
    public function run(Version $v, ?Manifest $m, bool $keep): array
    {
        $dir = "{$this->workDir}/composer-check/$v";
        Fs::resetDir($dir);
        $checks = [];
        try {
            // Composer reads config only from the root project, so core's own advisory
            // ignores do not reach a site; a site has to repeat them.
            $coreJson = $this->http->get(Sources::rawFile('civicrm-core', (string) $v, 'composer.json'))
                ?? throw new Failure("composer.json not found in civicrm-core tag $v");
            $ignored = json_decode($coreJson, true, flags: JSON_THROW_ON_ERROR)['config']['audit']['ignore'] ?? [];

            self::writeProject($dir, $v, []);
            [$rc, $out, $err] = Proc::exec(['composer', 'update', '--dry-run', '--no-dev', '--no-interaction', '--no-ansi'], $dir);
            $checks[] = self::policyCheck($rc, $out . $err, count($ignored));

            self::writeProject($dir, $v, $ignored);
            $started = microtime(true);
            Proc::run(['composer', 'install', '--no-interaction', '--no-progress', '--no-dev'], $dir);
            $checks[] = new Check(Check::OK, 'composer install', sprintf('installed in %ds with core\'s %d advisory ignores', (int) (microtime(true) - $started), count($ignored)));

            $installed = json_decode((string) file_get_contents("$dir/vendor/composer/installed.json"), true, flags: JSON_THROW_ON_ERROR);
            $refs = [];
            foreach ($installed['packages'] ?? $installed as $p) {
                $refs[$p['name']] = $p['source']['reference'] ?? $p['dist']['reference'] ?? null;
            }
            foreach (self::PACKAGES as $name) {
                $repo = explode('/', $name)[1];
                $ref = $refs[$name] ?? null;
                $built = $m?->git[$repo]['commit'] ?? null;
                $checks[] = match (true) {
                    $ref === null => new Check(Check::FAIL, $name, 'not installed'),
                    $built !== null && $ref !== $built => new Check(Check::FAIL, $name, sprintf('installed %s, the tarballs were built from %s', substr($ref, 0, 10), substr($built, 0, 10))),
                    default => new Check(Check::OK, $name, 'installed ' . substr($ref, 0, 10) . ($built !== null ? ' = manifest' : ' (no manifest to compare)')),
                };
            }
            $checks[] = is_file("$dir/vendor/civicrm/civicrm-core/bower_components/jquery/dist/jquery.min.js")
                ? new Check(Check::OK, 'downloads plugin', 'bower_components fetched')
                : new Check(Check::FAIL, 'downloads plugin', 'bower_components/jquery missing: the downloads plugin did not run');
        } catch (Failure $e) {
            $checks[] = new Check(Check::FAIL, 'composer install', $e->getMessage());
        } finally {
            if (!$keep) {
                Fs::remove($dir);
            }
        }
        return $checks;
    }

    /** The verdict on a dry-run resolution with composer's default settings. */
    public static function policyCheck(int $rc, string $output, int $coreIgnores): Check
    {
        if ($rc === 0) {
            return new Check(Check::OK, 'default policy', 'resolves with composer defaults');
        }
        $blocked = self::blockedPackages($output);
        if ($blocked === []) {
            $tail = implode(' / ', array_slice(array_filter(array_map('trim', explode("\n", $output))), -3));
            return new Check(Check::FAIL, 'default policy', "does not resolve (exit $rc): $tail");
        }
        return new Check(Check::FAIL, 'default policy', sprintf(
            'composer refuses %s for security advisories; core marks %d as patched in its own config.audit.ignore, which composer applies only to the root project, so a site has to repeat them',
            implode(', ', $blocked),
            $coreIgnores,
        ));
    }

    /**
     * Packages composer refused for security advisories, read from its resolver output.
     *
     * @return list<string>
     */
    public static function blockedPackages(string $out): array
    {
        preg_match_all('~(\S+/\S+)\[[^\]]*\] but these were not loaded, because they are affected by security advisories~', $out, $mm);
        return array_values(array_unique($mm[1]));
    }

    /** @param array<string, string> $ignore advisory id => reason */
    private static function writeProject(string $dir, Version $v, array $ignore): void
    {
        $config = ['allow-plugins' => [
            'civicrm/composer-compile-plugin' => true,
            'civicrm/composer-downloads-plugin' => true,
            'cweagans/composer-patches' => true,
        ]];
        if ($ignore !== []) {
            $config['audit'] = ['ignore' => $ignore];
        }
        file_put_contents("$dir/composer.json", json_encode([
            'name' => 'crel/composer-check',
            'require' => array_fill_keys(self::PACKAGES, (string) $v),
            'config' => $config,
            'extra' => ['enable-patching' => true, 'compile-mode' => 'all'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }
}
