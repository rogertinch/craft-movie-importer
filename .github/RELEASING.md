# Releasing Movie Importer

Use one checklist per release and record the candidate commit, previous release, host versions,
results and any unresolved items. Keep credentials, contracts and customer evidence private.
Stop if the candidate changes or a required check fails. Recheck the affected steps on the
exact revision you intend to ship.

## Before a tag

- [ ] Confirm distribution rights with the owner. Review the applicable agreement against
  the [TMDB API terms](https://www.themoviedb.org/api-terms-of-use) and
  [attribution guidance](https://developer.themoviedb.org/docs/faq). Check vendor and
  customer scope, keys, notices, logos, storage, transformations, exports, backups and
  takedowns. Record the decision privately. A working key cannot establish permission.
- [ ] Check [Craft’s developer terms](https://craftcms.com/terms-of-service),
  [approval criteria](https://craftcms.com/knowledge-base/plugin-store-approval-process)
  and [publishing guide](https://craftcms.com/docs/5.x/extend/plugin-store.html).
  Confirm a public repository, stable dependencies, unique icons, handle, categories,
  commercial license, one edition, price, renewal, support contacts and refund route.
  Check documentation, source, issue tracker, developer and changelog URLs while signed out.
- [ ] Compare the last tag and proposed changes. Use a patch for compatible fixes, a minor
  for compatible additions and a major for breaking public contracts. Review PHP call sites,
  configuration and migration compatibility, queued payloads and minimum dependencies.
  Document any transition before narrowing support. Keep the plugin version out of
  `composer.json`. Change `extra.schemaVersion` only for database changes.
- [ ] Replace the development notice in the README with verified compatibility and upgrade
  steps. Make the first version heading in `CHANGELOG.md` read `## X.Y.Z - YYYY-MM-DD`
  using the actual version and release date. Call out incompatible jobs, permissions,
  overwrite behavior, Guzzle requirements and database migrations. Check the upgrade
  section from the previous release’s perspective.
- [ ] Run the [test matrix](../tests/README.md) and dependency audit on the candidate.
  Record actual versions and CI links, including the scheduled or manually run lanes.
  Do not disable Composer advisory blocking. Check the minimum and a fresh maintained
  Craft install, then run `tests/ci/check-package.sh HEAD X.Y.Z` on a clean checkout.
  Replace `X.Y.Z` in every command with the approved stable version.

## Rehearse the actual package

- [ ] Build outside the checkout with `git archive --format=zip -o /path/to/candidate.zip HEAD`.
  Record the Git commit and ZIP digest. Extract the archive into a new directory. Configure
  a disposable Craft host to resolve that directory as a Composer path repository with
  copying enabled (`symlink: false`) and a local version for the candidate. Require the
  exact version. Keep this repository override out of the product and live projects.
- [ ] On an empty site install the plugin, set up the destination, map a synopsis and
  test one disabled import. Check the installed class path and generated Craft plugin
  manifest against the archive. Verify the assets, translations and credits load without
  access to the source checkout or Node. Follow the README with an editor account.
- [ ] On another site install the previous published dist. Save one movie and record its
  entry ID, UID, link UID, import timestamp, mapped text, publication status and settings.
  Check pending uploads, drain jobs and stop workers. Back up the lock, code, database,
  Project Config and volumes together. Upgrade to the candidate and run `php craft up`.
  Compare the original values and schema before trying a re-import. Verify the same entry
  and link receive the update and no second entry appears.
- [ ] Check the Entries panel, Bulk review, existing movies, People, Genres, logos,
  headshots and upload recovery with the supported local and remote filesystems. Test
  permissions, the queue, settings on a read-only environment and keyboard and screen
  reader behavior. Review generated YAML and restart workers with the same code and keys.
- [ ] Restore the previous snapshot on an isolated site. Confirm the old plugin boots and
  the original entry and link still match. To roll back a deployed release, pause writes
  and workers, reconcile newer edits and takedowns, then restore the matching snapshot.
  Uninstalling removes identity and recovery records.

## Approval and publication

- [ ] Obtain approval for the exact release, tag, public copy and screenshots. In the Store
  preview, verify the current Entries label, one mapping set, bulk limits, primary site,
  enabled related entries and immediate re-import effects. Demonstrate only features in
  the release. Use cleared imagery and remove real keys, customer data and debug UI.
  Leave the current description in place until the new version is available.
- [ ] Confirm the approved commit is on the release branch. Follow Craft’s publishing guide
  to publish its matching tag. Verify the tag resolves to that commit, the Store received
  the dated notes and the release is visible under the intended Craft major.
- [ ] Check the exact version in [Packagist metadata](https://repo.packagist.org/p2/tinch/craft-movie-importer.json).
  Both `source.reference` and `dist.reference` must match the full commit. Compare the
  extracted dist files with the candidate, ignoring the wrapper folder and ZIP timestamps.
  If references or contents differ, stop the rollout and investigate. Keep released tags immutable.
- [ ] On a fresh eligible host without repository overrides, require the exact published
  version with `--prefer-dist` and run `php craft plugin/install movie-importer`.
  Separately update from the prior release via the Craft control panel. Verify the installed
  version, schema, migrations, queue and a repeat import. Confirm the [Store](https://plugins.craftcms.com/movie-importer),
  [Packagist](https://packagist.org/packages/tinch/craft-movie-importer), public README,
  changelog and installed CP agree on capabilities, licensing, support and limitations.
  Record package propagation, listing publication and customer-site deployment separately.
