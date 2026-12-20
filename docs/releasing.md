# Release Process

## Preconditions

The plugin is licensed GPL-2.0-or-later. The repository root must contain the
unmodified GPL-2.0 text as [LICENSE](../LICENSE). Check the
[contribution guidance](../README.md#contributing) and confirm ownership
before adding a project copyright notice. Preserve existing license notices.

Enable private vulnerability reporting under the GitHub repository's security
settings. Verify that **Report a vulnerability** is available and that a
maintainer receives notifications for [security reports](../SECURITY.md).

Before a production release, verify the signing key interpretation against an
authoritative webhook test vector. Use a disposable test key, the exact body
bytes and the sender's signature header. A locally computed signature alone
cannot establish compatibility with the sender.

Confirm website verification against a sandbox with a public HTTPS domain,
including owner approval, proof renewal and both return readiness flags.

## Export the source for a new repository

Run `node scripts/export-source.js` from the original Git checkout. It writes
a new directory under `build/` and prints its path. It copies current working
files, including non-ignored additions, skips tracked deletions and checks
each copy against the source. Unexpected paths and symbolic links stop the
export. Review new file types before extending the list of accepted paths.

Use the contents of that directory, including `.gitignore`, for the first
commit. Copying the entire checkout can include local files excluded only by
Git settings. Review the staged files, commit name and email in the new
repository before publishing. The source export includes contributor tools
and tests. Use the plugin ZIP below for WordPress installation.

## Verification

Run commands from the repository root. Tool requirements and locked dependency
installation commands are documented in [Testing](testing.md). Packaging also
requires a Git checkout, Node.js 20 or newer, Bash, GNU-compatible file
utilities, `cmp`, `rg`, `zip`, `unzip`, and
`sha256sum`. There is no JavaScript compilation step: the checked-in assets are
the distributable browser code.

Install locked development tools and run:

```sh
composer check:php
composer audit --locked
npm run check:js
npm run test:js
docker run --rm -v "$PWD":/app -w /app php:8.2-cli php tests/php/run.php
tests/integration/run-wordpress.sh
BOTSUBSCRIPTION_WP_IMAGE=wordpress:7.0-php8.4-apache \
  BOTSUBSCRIPTION_WP_CLI_IMAGE=wordpress:cli-php8.4 \
  BOTSUBSCRIPTION_TEST_PORT=18081 \
  tests/integration/run-wordpress.sh
```

Validate the API health endpoint separately:

```sh
curl --fail-with-body --silent --show-error https://api.botsubscription.com/v2/ping
```

## Build

Review the staged paths and diff before packaging. Include new runtime files
in the index. Check both the author and committer fields and verify the
remote repository and branch before publishing. Keep the ZIP, checksum,
support reports and local configuration outside the source commit.

```sh
scripts/build-release.sh
```

The script selects runtime files and public operator documentation from
the Git index. Each file must be a regular file whose bytes match the index.
Ignored local files are excluded. The build normalizes permissions and
timestamps, verifies the archive contents and writes
`build/botsubscription-checkout-<version>.zip` plus its SHA-256 digest. Tests,
contract notes, development dependencies, build configuration, and local
temporary files are excluded.

Run the build twice and compare the digest when changing the packaging script.
Install the resulting ZIP on a clean site and repeat activation, connection,
page rendering, webhook, checkout, recovery, deactivation, and uninstall
checks before release.

The integration runner can test the packaged plugin instead of the source
directory. For the current development version:

```sh
(cd build && sha256sum -c botsubscription-checkout-0.7.1.zip.sha256)
BOTSUBSCRIPTION_RELEASE_ZIP="$PWD/build/botsubscription-checkout-0.7.1.zip" \
  tests/integration/run-wordpress.sh
```

Update the filename for the version being tested. This creates a disposable
WordPress installation; it does not upgrade an existing site. Synthetic
integration checks do not replace real sandbox login and payment verification.
