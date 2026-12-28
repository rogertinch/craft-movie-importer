# Testing Movie Importer

Run these commands from a development checkout. The published package excludes the test harness.
Use Composer 2, a PHP version supported by the selected Craft 5 release and its dependencies,
a current Node LTS that meets `package.json`, and a local database for integration tests.
See [Craft requirements](https://craftcms.com/docs/5.x/requirements.html).

## Fast checks

```sh
composer update --with 'craftcms/cms:^5.12.7'
composer show craftcms/cms
composer show guzzlehttp/guzzle
composer test
npm ci
npm run lint
npm run test:js
```

CI installs PHPStan 2.4.0 and PHP_CodeSniffer 3.13.6 as separate tools. Run
`phpstan analyse --no-progress --memory-limit=1G` and `phpcs --standard=phpcs.xml.dist`
from the project root. The level 5 rules cover TMDB, translations, models and the services
listed in [phpstan.neon.dist](../phpstan.neon.dist). The style check covers PHP in the full
source and test trees plus `config.php`. Run `shellcheck tests/ci/*.sh` and `actionlint` for CI changes.

Pest prints warning and deprecation details. Check the originating file, as one flagged
test can include dependency diagnostics. The PHPUnit extension in `ProjectDiagnostics.php`
makes a deprecation originating in `src/` or `tests/` fail the command even when Pest 3 would
exit successfully. Keep Composer security blocking enabled. A blocked install leaves the
corresponding combination unverified.

## Product pilots

For a facilitated test in a new local Craft site, follow the
[editorial validation guide](pilot/EDITORIAL_VALIDATION.md).

Open the [editor exercises and inventory guide](pilot/README.md) for selective refresh,
release-market comparisons and the fixture-only link scan. These synthetic examples stay outside the
plugin package. The separate [Craft feature](../README.md#selective-refresh)
defaults to off. Run `vendor/bin/pest -c phpunit.integration.xml tests/Integration/SelectiveRefreshTest.php`
on the disposable host for the field comparison, approval and worker cases.

## Distribution archive

Run `tests/ci/check-package.sh HEAD` against a committed tree. It checks the exported
files and metadata without installing dependencies or starting Craft. To check a finished
stable version, pass its Git ref and expected version, for example
`tests/ci/check-package.sh 1.4.0 1.4.0`. This also checks the first changelog heading
and rejects unreleased README copy. See the [release checklist](../.github/RELEASING.md).

## Disposable Craft host

Use a **new, empty local database and a new site directory for each run**. The lifecycle
test drops plugin tables. Worker and browser checks commit data, run jobs and create files.
Never reuse a project installation, shared database, queue or asset volume for these commands.

Create an empty database named `mitest_ci`, give a local fixture user ownership of that
database and export `MITEST_DB_USER` and `MITEST_DB_PASSWORD` in your shell. Use a clean
shell without project DB overrides. For PostgreSQL change the driver to `pgsql` and
port to `5432`. MariaDB uses `mysql`. This example assumes a Unix shell with PHP CLI,
the corresponding PDO extension and child processes enabled.

```sh
set -e
export MITEST_DB_DRIVER=mysql MITEST_DB_SERVER=127.0.0.1 MITEST_DB_PORT=3306
export MITEST_DB_DATABASE=mitest_ci MITEST_DISPOSABLE_DATABASE=mitest_ci
export MITEST_DB_TABLE_PREFIX=mi_
export MITEST_CRAFT_BASE_PATH="$(mktemp -d)/host"
tests/ci/setup-craft.sh
tests/ci/lifecycle.sh
composer test:integration
php tests/ci/concurrent-import.php
php tests/ci/interrupted-import.php
npx --no-install playwright install chromium
npm run test:cp
```

Setup checks the empty database, writes a target marker and generates credentials outside
the checkout. Do not publish the temporary directory or its logs. The generated host uses
the checkout's Composer packages and disables automatic queue processing. Run the lifecycle
check first. It removes unique indexes and site foreign keys on the three plugin tables,
verifies repair and repeated installation, reconstructs a 1.1.1 schema and old settings,
runs Craft migrations and checks retained entries through uninstall and reinstall.
This rehearsal skips the migration backup on that disposable host only.

Pest then seeds its fixtures. The worker probes require the marker and verify Craft’s
database connection before writing. They race three imports, try a competing edit from
a second connection during the final save and interrupt a synthetic image write before
a reviewed retry. Use a fresh fixture to rerun the full sequence.

The browser check starts a loopback PHP server and uses synthetic TMDB responses. It tests
a viewer, an editor and an administrator, including a queued import, status announcements,
the Entries panel and settings. It then enables selective refresh in the disposable
site’s config, updates two fields by keyboard and checks the result after reloading.
It verifies that the draft and poster survive, that an outdated comparison queues
nothing and that a fresh selection can succeed after a competing edit.
It also checks narrow Arabic layout and resizing with
reduced motion. Set `MITEST_BROWSER_CHANNEL=chrome` to use an installed Chrome instead of
Playwright Chromium. Check actual speech and keyboard navigation separately with a screen
reader, including focus on reopen, one announcement per change and recovery after a warning.

## CI coverage

[Tests](../.github/workflows/tests.yml) runs on pull requests, main pushes, manual dispatch
and a weekly schedule. [Craft host](../.github/workflows/test-host.yml) resolves a single
dependency tree per job and prints actual versions. Every integration job uses prefixed tables.

| When | Craft constraint | PHP and database |
| --- | --- | --- |
| Every run | `^5.12.7` | 8.2 on MySQL 8, 8.5 on PostgreSQL 17 |
| Every run, including PHPStan and the CP browser | `^5.12.7` | 8.4 on MySQL 8 |
| Weekly and manual additions | `^5.12.7` | 8.4 on MariaDB 11.4, 8.2 on PostgreSQL 17 |
| Weekly and manual minimum, including PHPStan and the CP browser | `5.12.7` | 8.2 on MySQL 8 |

To check the exact floor in a separate checkout, substitute `--with 'craftcms/cms:5.12.7'`
in the Composer command. A newer release cannot verify that floor. Record actual installed
versions when reporting results. The matrix lists test targets. Only completed runs count as compatibility evidence.
