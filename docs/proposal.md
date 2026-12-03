# Proposal: checked, reproducible CiviCRM releases

## The situation

A CiviCRM release today is a sequence of manual steps, spread over several machines
and services:

1. Jenkins (`CiviCRM-Publish`) runs distmaker and leaves a build with a manifest
   `civicrm-X.Y.Z-<timestamp>.json` in `gs://civicrm-build/X.Y/`.
2. A release manager lists the bucket, picks the build and runs buildkit's `releaser`
   with it: `get`, `sign` (GPG), `tag` (push tags to every repository), `publish`
   (Google Cloud, SourceForge, the SourceForge default download), and for ESR
   `esr-tag` and `esr-publish` (GitLab uploads, private bucket, composer feeds).
   Credentials are pasted in.
3. Release notes are compiled by hand from the merged pull requests and committed as
   `release-notes/X.Y.Z.md`.
4. `versions.json` on latest.civicrm.org is updated over SSH (`pb release:add`).
5. Advisories, the blog, a CiviMail announcement and the ESR mirrors follow.
6. Checks happen by looking: the git table, Jenkins jobs, test sites, unpacking a
   tarball.

Every step works. What is missing is a single place that says which steps a release
has completed, and evidence that the published files are what the tagged commits
produce.

## What the proof of concept shows

[civirelease](../README.md) is a small PHP command-line tool with no dependencies,
run in one pinned container. Against releases that are already out it does four
things:

| Command | What it does |
|---|---|
| `crel status X.Y.Z` | Reads every public channel and reports what a release has and lacks: manifest, checksums, signature, tags in all seven repositories on the manifest's commits, Packagist, `versions.json`, release notes, the download service. For a release still in progress the failing rows are the remaining steps. ESR releases are recognised, and the ESR branches are reported. |
| `crel rebuild X.Y.Z --compare` | Rebuilds a distribution from the commits the manifest records, with core's own distmaker, and compares it file by file with the published tarball. |
| `crel composer X.Y.Z` | Installs the release from Packagist as a composer-based site does and checks it against the manifest. |
| `crel notes A B` | Drafts the release notes from git: one entry per pull request, issue links, a synopsis pre-filled from the changed paths, credits from `contributor-key.yml`. |

Run on 3 December 2026 against 6.20.4, 6.21.x and the 6.16 ESR line it found:

- **6.20.4 is reproducible but for one file.** Rebuilt from its manifest, the
  Standalone tarball matches the published one in 18,535 of 18,536 files. The one difference is the
  order of the paths in composer's `include_paths.php`, which depends on the
  order composer installed the packages in.
- **Composer sites cannot install 6.20.4 with composer's default settings.**
  Core patches `phpoffice/phpspreadsheet` and marks four advisories as patched in
  its own `config.audit.ignore`. Composer reads `config` only from the root
  project, so it refuses the package on every site that has not copied those
  entries (measured with composer 2.10.3).
- **A build in the wrong directory goes wrong without an error.** Below any path
  that contains `/.`, `CRM_Utils_File::findFiles` skips every subdirectory, and
  `civicrm_drop.mysql` is written without a single table, and the build log shows no
  error.
- **The l10n tarball has no recorded source.** The manifest names no commit of the
  translations repository, so that artefact cannot be rebuilt or traced.
- **`versions.json` is edited by hand.** Two ESR security releases carry the
  misspelled key `serverity`, which `pb release:add` cannot produce.

None of these needed access beyond what any contributor has. The README lists each
finding with the command that shows it.

## Proposal

Keep the existing tools: distmaker builds, `releaser` signs and uploads,
`pb release:add` updates `versions.json`. Add a thin layer that checks before and
after each of them and records the result.

**Step 1: checks only, no change to the process.**
Run `crel status` after each release and attach its output to the release issue.
Run `crel rebuild --compare` and `crel composer` on the published release. Both need
nothing beyond a machine with Docker. Before `publish`, `crel rebuild --manifest`
already builds the candidate from the Jenkins manifest, and `crel compare` diffs it
against the Jenkins artefact; making that one command needs read access to the
`civicrm-build` bucket.

**Step 2: drafts from data.**
`crel notes` produces the release-notes draft. The same data can draft the
`versions.json` entry (as the exact `pb release:add` command), the advisory list
and the announcement text. The release manager edits; nobody copies.

**Step 3: a gated release command.**
One command walks a release through its states (build picked, verified, signed,
tagged, published, announced) and keeps that state in a file next to the build.
Each step calls the existing tool, then confirms the result with the matching
`status` check before it allows the next one. A failed or interrupted release
resumes where it stopped. Credentials come from the environment and are never
pasted in.

**Step 4: tests on the artefact itself.**
Install each built tarball in disposable containers, fresh and as an upgrade from
the previous release, before it is published. The rebuild already produces the
artefact; installing it is the next check.

## What it costs

The proof of concept is about 1,700 lines of PHP, with unit tests on fixtures taken
from real releases. It has no runtime dependencies beyond PHP, git, composer and cv, in one
Dockerfile: the base image is pinned by digest, composer, cv and phpunit by checksum,
and the Debian packages come from the base image's release. It reads public endpoints only, and for
ESR a lab.civicrm.org token with `read_api`.

Steps 1 and 2 change no existing tool. Step 3 wraps `releaser` and needs the
release managers' agreement on the states and their order.
