# civirelease

Tooling for CiviCRM core releases: check what a release has published, rebuild a
release from its recorded commits and compare it with the published artefacts, and
draft release notes from git. Everything runs in one pinned container. The host needs
bash and Docker, nothing else.

This is a proof of concept for automating the manual steps of the release process
described in [dev/release](https://lab.civicrm.org/dev/release/-/tree/master/doc).
[docs/proposal.md](docs/proposal.md) explains the problem, what the proof of concept
shows, and how it could grow.

## Commands

```bash
./crel status 6.20.4                 # what is published, what is missing
./crel rebuild 6.20.4 --compare      # rebuild Standalone from the manifest, compare with the published tarball
./crel composer 6.20.4               # install the release as composer-based sites do
./crel compare a.tar.gz b.tar.gz     # compare two distributions by content
./crel notes 6.20.3 6.20.4           # draft release notes for that range
./crel help
```

### `status <X.Y.Z>`

Reads, and changes nothing. Checks:

| Check | Passes when |
|---|---|
| manifest | `civicrm-X.Y.Z.json` is published in the `civicrm-stable` bucket |
| checksums | `SHA256SUMS` lists every artefact the manifest names |
| signature | `SHA256SUMS.asc` is published |
| tag *repo* *tag* | every repository in the manifest carries the release tag, on the commit the release was built from (`7.x-X.Y.Z` in civicrm-drupal, `1.x-X.Y.Z` in civicrm-backdrop) |
| branch X.Y | information only: whether the branch has moved past the release |
| packagist civicrm/*repo* | Packagist lists the version for civicrm-core, civicrm-packages, civicrm-drupal-8 and civicrm-wordpress, on the same commit the tarballs were built from |
| versions.json | `latest.civicrm.org/versions.json` lists the release, which the in-app upgrade check and the download page read |
| release notes | `release-notes/X.Y.Z.md` is in the core tag |
| download | `download.civicrm.org` serves the Standalone tarball |

Run against a release that is not out yet, the failing checks are the steps still
to do. `--json` prints the checks as JSON. The exit code is 1 when any check fails.

**ESR releases** are published to ESR subscribers only. `versions.json` marks them
only by a link to `civicrm.org/esr` in the release message. For such a version
`status` skips the public channels and reports the ESR branches `esr-current` and
`esr-security` in `security/core` as information: the version each carries and how
far `esr-security` is ahead. Reading them needs a lab.civicrm.org token with
`read_api`:

```bash
CREL_LAB_TOKEN="$(glab config get token --host lab.civicrm.org)" ./crel status 6.16.11
```

Without the token the ESR rows say that they were not read. The ESR tags
(`X.Y.Z+esr`), tarballs and composer feed live in the private `esr/*` projects and
are not checked.

### `rebuild <X.Y.Z>`

1. Reads the release manifest, which records the commit of every source repository.
2. Fetches exactly those commits, shallowly, into the directory layout distmaker
   expects, each on a local branch named like the release build's (composer derives
   the root version `6.20.x-dev` from it).
3. Runs core's own `distmaker/distmaker.sh` once per distribution, at the path the
   release builds use (`/home/jenkins/buildkit/build/cividist`). distmaker writes the
   absolute source path into `CCL.php`, and core's file scan skips everything below a
   path containing `/.`, which leaves `civicrm_drop.mysql` without tables.
4. Writes the artefacts, a `SHA256SUMS` and `crel-build.json`, which records the
   inputs and the toolchain, into `--out`. The default, `$CREL_WORK/out/X.Y.Z`, is
   replaced on every run. A directory given with `--out` must be empty or missing.

One rebuild runs at a time, because all of them use the same build path.

`--dist` takes a comma-separated list: `standalone` (the default), `drupal`,
`backdrop`, `wordpress`, `joomla`, `joomla5bc`, `l10n`. `--manifest FILE` builds from a local manifest,
for example one that names unreleased commits.

With `--compare`, crel downloads the published artefact of each distribution,
verifies it against the published `SHA256SUMS`, and compares it with the rebuilt one
by content. `--diff N` shows a unified diff for the first N changed files (default 3).

### `composer <X.Y.Z>`

Installs `civicrm/civicrm-core` and `civicrm/civicrm-packages` from Packagist with
the patch, compile and download plugins enabled, as a composer-based site does. It
reports:

- whether the version resolves with composer's default settings,
- whether it installs once core's own `config.audit.ignore` entries are repeated in
  the project, which composer requires because it reads `config` only from the root
  project,
- whether the installed commits are the ones the tarballs were built from,
- whether the download plugin fetched `bower_components`.

`--keep` leaves the project in `$CREL_WORK/composer-check/X.Y.Z`.

### `compare <a> <b>`

Unpacks two `.tar.gz` or `.zip` files and compares path, type, content and the
executable bit. Timestamps and owners are ignored, because they never match between
two builds. A directory that exists on one side only is listed once. Exits 1 when
the contents differ.

### `notes <from> <to>`

Drafts `release-notes/X.Y.Z.md` for a range of civicrm-core:

- One entry per pull request that git names, either as a GitHub merge commit or as
  `(#N)` at the end of a squashed subject. The title comes from the pull request,
  with `dev/…#N` and `security/…#N` references linked to lab.civicrm.org.
- Commits whose subject names no pull request are listed separately. Among them,
  version bumps and release-notes commits are left out.
- The synopsis is pre-filled from the changed paths. Any matching path turns
  "no" into **check**, and the matching paths are left in a comment. A security
  reference in the range does the same for the security row.
- Credits come from pull-request authors and mergers, resolved through
  `contributor-key.yml`. Names missing from that file are listed in a comment.

The first run makes a blobless clone of civicrm-core under `$CREL_WORK/git`; later
runs fetch.

## Findings

What crel found when run against published releases on 2026-12-03. Each finding
names how to reproduce it.

| # | Finding | Evidence |
|---|---|---|
| 1 | A composer install of 6.20.4 fails with composer's default settings. Composer (measured with 2.10.3) refuses `phpoffice/phpspreadsheet` 5.x for security advisories. Core patches the package and lists four advisories as patched in its `config.audit.ignore`, but composer reads `config` only from the root project and the global configuration, so every composer-based site has to repeat those entries there. With them the install works. The 6.20 release notes do not mention it. | `./crel composer 6.20.4` |
| 2 | `civicrm_drop.mysql` comes out without a single `DROP TABLE` when the source tree sits below a path that contains `/.` (for example `~/.cache`). `CRM_Utils_File::findFiles` matches its exclude pattern `/\.` against the whole absolute path, not only the directory names below the search root, so the schema generator GenCode uses finds no `*.entityType.php` (all sit in subdirectories of `schema/`). `civicrm.mysql` comes out just as empty but is not shipped. The build log shows no error. The published 6.20.4 is not affected. | 6.20.4 `CRM/Utils/File.php`, `findFiles()`; rebuild under `~/.cache` |
| 3 | `vendor/composer/include_paths.php` is not reproducible. Composer writes it in the order the packages were installed in that run (`AutoloadGenerator::getIncludePathsFile` uses the unsorted package map), and three identical builds produced three different orders of the PEAR paths. The content is the same set of paths. `installed.json` is written sorted, so a `composer dump-autoload` after the install would give a stable order. | `./crel rebuild 6.20.4 --compare` |
| 4 | The l10n tarball cannot be rebuilt from a release: the manifest records no commit of the translations repository (`civicrm/l10n`), so nobody can tell which translation state a release contains. | `./crel rebuild 6.20.4 --dist l10n` |
| 5 | `versions.json` is edited by hand: 6.16.9 and 6.16.11 carry `serverity` instead of `severity`, which `pb release:add` cannot produce. No effect today, because the pingback service reports every security release as critical. ESR releases are marked only by a link in the release message. | `latest.civicrm.org/versions.json` |
| 6 | The ESR branches in `security/core` do not follow the ESR releases: `esr-current` and `esr-security` both carry 6.16.8, while 6.16.11 is released. The ESR tags (`X.Y.Z+esr`) live in the private `esr/*` projects, which crel cannot read. | `CREL_LAB_TOKEN=… ./crel status 6.16.11` |

Rebuilding 6.20.4 Standalone from its manifest gives the published content except
for finding 3: 1 of 18,536 files differs. The rebuild uses the same build path and
branch names as the release build. The output is compared as built.

## Work directory

`$CREL_WORK`, by default `~/.cache/crel`, holds the git history for `notes`, the
composer cache, downloaded published artefacts and the build output. `rebuild`
empties its build directory when it ends, also after a failure, unless `--keep` is
given.

## Development

```bash
./crel --exec phpunit                                          # unit tests
./crel --exec php -d pcov.enabled=1 /usr/local/bin/phpunit --coverage-text
shellcheck crel
```

`crel --exec <cmd>` runs any command in the toolchain image. The tests use fixtures
taken from the 6.20.4 release and send no network requests. `rebuild` is not covered
by unit tests, since it needs the network and a full distmaker run.

Code layout: `crel` is the host entry point, `bin/crel.php` the command line, and
`src/` holds one class per concern. The code uses the PHP standard library only.
`src/Sources.php` holds every URL crel reads.

## Contact

Questions: johannes@civico.de. Report security issues to security@civico.de,
see [SECURITY.md](SECURITY.md).

## License

AGPL-3.0, see [LICENSE](LICENSE).
