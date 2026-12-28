# Movie Importer

Search [TMDB](https://www.themoviedb.org/) from Craft’s control panel or paste a list
of films. Review the matches and import them into your existing movie section.

> [!IMPORTANT]
> **Unreleased 1.6.0 candidate.** [Selective refresh](#selective-refresh) is off by
> default. The public 1.5.0 package does not include it. Follow the
> [1.5.0 upgrade steps](#upgrading-from-150) or the
> [earlier upgrade steps](#upgrading-from-140-or-earlier) for your installed version.

## Features

- Search from **Movie Importer** or use **New Movie Import entry** on the destination
  section’s Entries index when available. Check the title, year and poster before importing.
- Paste up to 50 movies in **Bulk import**. Choose matches for titles and review existing
  movies before submitting. See [Bulk import](#bulk-import) for accepted formats and limits.
- With [selective refresh](#selective-refresh) enabled, update just the runtime and
  score on a linked movie without replacing a local synopsis or poster.
- Configure **one active movie section, entry type and set of mappings**. Changing
  destinations does not save a separate profile. Leave editorial fields unmapped.
- Map movie details to compatible Plain Text, Number and Date fields. Relate posters,
  backdrops and logos through Assets fields. Add genres and cast or crew as related entries,
  with an optional headshot and a configurable limit per role.
- Search and review contact TMDB while you work. Craft’s queue handles submitted imports
  and downloads. Check **Your recent imports** for results, including saved movies with warnings.

**New movies start disabled on the primary site.** New people and genres start enabled.
Re-import can replace the title, mapped values and artwork on a published movie immediately.
Review the [update behavior](#checking-an-import) and [artwork options](#artwork) first.

## Requirements

This candidate requires Craft 5.12.7 or later in the 5.x series, PHP 8.2 through 8.x and
Guzzle 7.19.1 through 7.x. Use a patched installation with a working [Craft queue](https://craftcms.com/docs/5.x/system/queue.html).
The Guzzle minimum excludes versions affected by a [security advisory](https://github.com/guzzle/guzzle/security/advisories/GHSA-jxpx-53gf-mvvw).
Check the full host dependency tree before deployment. Keep Composer advisory blocking enabled.

The 1.5.0 release was tested on [Craft 5.12.7](https://github.com/craftcms/cms/releases/tag/5.12.7) with PHP 8.2,
8.4 and 8.5 across MySQL 8, MariaDB 11.4 and PostgreSQL 17.
See the [test matrix](https://github.com/rogertinch/craft-movie-importer/blob/1.5.0/tests/README.md)
for the specific combinations and disposable host setup.

Use your own TMDB v3 API key. Confirm your intended use and image rights before importing.
See [Attribution and data handling](#attribution-and-data-handling).

## Installation

These commands install the published version. For a candidate rehearsal, use a copy
of the candidate package on a separate staging site.

```bash
composer require tinch/craft-movie-importer
php craft plugin/install movie-importer
```

## Setup

1. Add `TMDB_API_KEY` to your `.env`
2. Go to Settings → Plugins → Movie Importer
3. Set the API key to `$TMDB_API_KEY`
4. Choose the destination section and entry type
5. In the mapping table that appears, choose what each field receives — a TMDB value, an
   image, your movie’s genres, or a cast/crew credit — or leave it on “—”. Fields the plugin
   can’t map into show the reason instead of a choice.
6. If you mapped an Assets field to an image, pick its size (poster, backdrop, logo)
7. If you mapped any field to genres or a credit role, set the Genres and/or People section and
   entry type — where those entries get created — plus, for credits, how many people each field
   receives and, optionally, a headshot field and size
8. Open **Movie Importer** in the control panel’s main navigation. Its **Search** and **Bulk import**
   tabs let you import one movie or review a pasted list.

**Check the connection.** Save the settings and search for a movie. The image size lists
can be cached for a day, so seeing sizes does not confirm the current key works. If the
variable is missing or empty, the settings screen shows default sizes and the plugin
skips the request. A variable reference may be saved before it exists on that host.
After rotating a key, restart workers so they receive the new process environment.

Settings lists the names of overrides from `config/movie-importer.php`. Those settings take
precedence in this environment. Use an environment reference for the key in the file
and check the Project Config diff after saving.

**Imports target the primary site.** Choose sections available on that site. New movies start
disabled. New genre and person entries start enabled. Check section propagation and field
translation before importing, as Craft may share values with other sites. On first
propagation, even a localized relation may receive the initial selection. Test subsequent
site-specific edits on staging. See [Craft’s propagation rules](https://craftcms.com/docs/5.x/system/sites.html).
Movie Importer targets canonical entries. It does not merge drafts, restore revisions or transfer a TMDB
link when you duplicate an entry.

Give editors control panel access, access to Movie Importer, permission to edit the primary
site on multisite installations, and save access in the movie section. New entries also need
create permission. Updating an entry requires permission to view and save it, including peer
permissions when applicable. Grant access to the related sections and asset volumes for
the mappings you enable. The worker checks the submitting editor’s permissions. If it must
skip a related record or image, the movie may still save with a warning.

### First import on staging

Create a **Movies** Channel on the primary site with a **Movie** entry type, a Title field
and a Plain Text field called **Synopsis**. Map Synopsis to **Overview** and leave your
editorial review unmapped. Make sure every required field can be filled or has a default.
Save, search for a known title and check the year. Import one movie. Confirm it is disabled,
has the expected synopsis and opens from **Your recent imports**. Search for it again and
check that the same movie offers **Re-import**. You can stop here for a text-only setup.

For credits, add a **People** section and a **Person** type with a Title field. Add a
**Cast** Entries field to Movie, restrict its source to People and map it to **Cast**.
For genres, repeat with a **Genres** section, **Genre** type and a separate Entries field
mapped to **Genres**. Set the related destinations and save. Reopen settings to select an
optional Person headshot field and save again. Check permissions and the related entries
before enabling imports for other editors.

### Deployment and queue checks

- Configure in the source environment. Set the actual key in the web and worker
  environments. Store only `$TMDB_API_KEY` in settings. To pin the reference, copy the
  plugin’s [config example](config.php) to `config/movie-importer.php`. A file override
  wins per top-level key, so overriding a map replaces that entire map. Prefer destination
  UIDs from the same project. A stale legacy file override can mask a saved change.
- Review [Project Config](https://craftcms.com/docs/5.x/system/project-config.html) and
  deploy its YAML with the matching host Composer lock. Install the locked packages and
  run `php craft up`. With `allowAdminChanges` disabled, correct settings at the source,
  deploy again and verify the environment variable on each host without logging its value.
- On a quiet staging queue, submit once with automatic processing off. Confirm the job
  waits in Utilities → Queue Manager. Run `php craft queue/run` from the project root as
  the worker user. This processes **all waiting jobs**. Reload recent imports and open the
  entry. For ongoing service, schedule that command or supervise `php craft queue/listen`.
  See [Craft’s queue guide](https://craftcms.com/docs/5.x/system/queue.html) and the
  [worker limits](#queue-limits-and-retries).
- If a job stays pending, check the queue backend, worker process, logs, environment
  and deployed code before submitting again. After a deploy or key change, let active
  jobs finish and restart listeners through your process manager. Confirm the new worker
  drains a test job. A completed queue job may still carry import warnings.

## Upgrading from 1.5.0

This addition keeps schema 1.3.0 and the existing Craft, PHP and Guzzle requirements.
Your mappings, movie links and full import settings carry over. There is no backfill.

1. Pause submissions, finish waiting jobs and stop listeners. Back up the database,
   volumes, Project Config and deployed code together.
2. Install the same build on the web and workers, run `php craft up` and restart
   listeners. With the feature off, check Search, Bulk and a linked movie on staging.
3. To opt in, follow [Selective refresh](#selective-refresh). Before enabling it on
   a live site, try a published test entry and check that the chosen fields alone change.

To turn it off, remove the option from the configuration on both web and workers,
restart listeners and reload Search. Workers with the option off reject pending selections.
Disabling the option won't undo a completed update. Before reverting the package to 1.5.0,
pause submissions, drain the candidate queue with candidate workers and remove the new
configuration key. Reconcile newer edits before restoring backups. Do not uninstall.

## Upgrading from 1.4.0 or earlier

If you run an older Craft version, rehearse the Craft update on staging first. Keep
Movie Importer at its installed version while checking other plugins and running
Craft migrations. Verify an existing movie before updating Movie Importer. If a
dependency blocks the upgrade, resolve it before proceeding. Keep Composer’s
advisory checks enabled.

1. Pause new submissions. Drain old import jobs and stop old workers. Back up the database,
   asset volumes and Project Config together. Jobs without an identifiable editor and
   approval cannot run on the new version. Review them again in Search.
2. Install the updated package and run `php craft up` through your deployment process.
   Schema 1.3.0 includes import attempts, pending file writes, an artwork fingerprint
   and nullable warning details. Existing links keep their IDs. Older attempts keep
   their generic warning. Migrations do not fetch images or replay jobs.
   If you run queue listeners, use isolated jobs and restart workers on deploy.
3. On the source environment for [Project Config](https://craftcms.com/docs/5.x/extend/project-config.html),
   verify the movie, genre and people destinations against your current content. Save settings
   to record their UIDs. Review the YAML diff before deploying it. An old numeric ID can point
   to a different section elsewhere. Reconcile ambiguous IDs before saving. Existing ID and
   handle settings remain readable. See `config.php` for file overrides.
4. Deploy the same code and config to workers. Restart them after settings or code changes,
   reload open import pages and verify a disabled test movie on staging. Workers on different
   machines must share Craft’s mutex backend. To roll back, stop all workers and restore the
   matching code, database, files and config together. Do not uninstall to roll back.

### Check the schema and recover links

Pause imports if Craft reports a schema mismatch or the log mentions missing tables or
columns. Compare the installed package, Craft’s installed plugin version information,
Project Config and [migration history](https://craftcms.com/docs/5.x/extend/migrations.html).
A stale Composer-generated plugin manifest can still report an older schema even when
the columns exist. Confirm the intended package was installed with Craft’s plugin installer
enabled. Correct the package and YAML together in the source environment. Keep generated
vendor files and migration records out of manual edits.

On a database copy, inspect these tables with the site’s table prefix. At schema 1.3.0
expect all three. An existing table can still be incomplete.

| Table | What to check |
| --- | --- |
| `movieimporter_links` | Unique `(tmdbId, type, siteId)`, `elementId` and nullable `artworkSource` |
| `movieimporter_attempts` | Attempt UID, actor and site, target, fingerprint, state, reason and nullable `warningDetails` |
| `movieimporter_uploads` | Unique `(tmdbId, type, siteId)`, volume UID, path and digest |

**Uninstall drops all three tables and leaves Craft entries and files behind.** Reinstall
starts with empty links. Avoid re-importing a retained movie until you verify its identity.

1. Before removal, drain workers, review failed jobs and [pending uploads](#recovering-an-interrupted-upload).
   Back up the database, Project Config, deployed code and volumes together. Keep a private
   inventory of link keys, element IDs and UIDs, site and section or volume UIDs.
2. Restore the matching snapshot into an isolated copy with workers, publication and
   exports off. Compare the inventory to the restored links and real entries or assets.
   Check for moved, deleted or shared targets, later editorial changes and takedowns.
3. Verify a known movie offers **Re-import** and opens the original element. On the copy,
   test a reviewed refresh and confirm the element ID and link count stay unchanged.
   Use a coordinated restore only after reconciling newer edits and files.
4. With no matching snapshot, keep imports paused. There is no automatic relinking tool.
   Have a developer reconcile each verified source ID, type, site and target UID on a
   copy first. Document ambiguous cases for editorial review. Never infer identity from
   titles, names or filenames, or transplant numeric IDs between different databases.

## Bulk import

Paste up to 50 movies and 10,000 characters, one movie per nonblank line. Search titles
can contain up to 150 characters. A line can be a title, `Title (Year)`, a bare TMDB
movie ID, or a full `themoviedb.org/movie/...` URL. Prefix a numeric movie title with `title:`, as
in `title: 1917`, so Movie Importer searches for the title instead of reading it as a TMDB ID.

Movie Importer resolves the list into a review table first. Title searches always require you to
choose a match, even when TMDB returns only one result. Duplicates and already-imported movies are
excluded from the ready count by default. Select **Re-import** only when you intend to update
the existing entry in place. Every new movie entry is created disabled for an
editor to review.

**Ready** counts only movies that the next submission will include, even when filtered.
After submission the counts follow each movie through the queue. A confirmed missing ID
needs correction. Retry temporary failures, let throttled requests pause, and ask an
administrator to check the key if TMDB rejects it.

The pasted list and review choices live only in this browser tab. Keep the page open while
the ready rows are being submitted. After Movie Importer confirms
that they are queued, you can leave the page and Craft’s queue will continue processing them.

## Selective refresh

Use **Review changes** for a few facts on a linked movie. **Re-import** still runs
the full update and can replace local copy and artwork. Bulk import is unchanged.

A developer can enable review by adding `'selectiveRefresh' => true` to the array
in `config/movie-importer.php`. Omit the key to leave review off. Deploy the same
configuration to the web and queue processes and restart long-running workers.

1. In **Search**, find a linked movie you can edit and choose **Review changes**.
2. Compare **In Craft** with **From TMDB**. Nothing starts selected. **Empty** may
   reflect an intentional edit. **Unavailable** means there is no usable replacement.
   Movie Importer does not know who last edited a field. Select only the values you want.
3. Choose **Update selected fields** within 15 minutes. The worker checks access,
   the entry, mappings and fresh TMDB details again. If anything relevant changed,
   search again and review the new values. Check **Your recent imports** for
   **Selected fields updated**.

This saves the canonical entry. Readers may see published changes immediately.
Normal Craft propagation and save hooks apply. The action leaves drafts, the entry
title, artwork, relationships and last full-import time alone.

Review needs a nonblank entry title, a title field and at least one eligible mapping.
If the primary site or import rules change, reload Search. Any Project Config
change after review requires a fresh comparison.

Movie Importer compares native Plain Text and Number fields using their limits
and precision. If two eligible fields share a label, their handles appear alongside it.
A release date mapped to **Plain Text** can be selected. A **Date** field cannot.
Matching values, conditional tabs and fields, and the TMDB ID are omitted.
No automatic refresh or per-field edit history is added.

## Checking an import

On Search or Bulk import, expand **Your recent imports** to see the most recent result per
movie from your last 50 submissions in the past seven days. Reload to update the list.
The list is private to the submitting editor and primary site. A reload does not requeue jobs.
Finish submitting any pasted list first. Unsubmitted choices stay in this tab only.

**Re-import** keeps the existing publishing state. Updates to an enabled movie can appear
on the site immediately. TMDB replaces the title and any mapped values it supplies.
Missing values are skipped. Keep editorial copy in separate fields. Existing genre and
credit relations are kept, including disabled entries. The default artwork policy can
replace manual selections with previously linked files. Choose **Keep populated artwork
fields** to protect the files editors already selected. A second create request cannot
silently refresh the first.

If import settings change while a page is open, copy any unsubmitted list, reload the page
and review the current rules. The importer checks these rules before queueing both new
movies and re-imports. If your permissions, destination, link or mapped content change
during an import, check the entry before trying again. Previously saved movies remain
available when TMDB is offline.

- **Completion unconfirmed** means polling timed out or the result could not be verified.
  Check again on the same row. This does not enqueue another job. An administrator can
  inspect Craft’s queue and logs. A link alone cannot confirm the latest refresh.
- **Nothing imported** means TMDB did not return that movie. An earlier entry stays intact.
- **Saved with warnings** means the movie saved but some optional work needs review.
  Open the entry from the row or recent history. Fix skipped mappings or upload settings
  before a reviewed re-import. Check same-name people by identity. Re-importing cannot
  merge them. Missing optional artwork alone needs no action.
- **Failed, expired or interrupted** calls for a fresh review. Verify existing content before
  submitting again. A related person, genre or file may already have saved, even if the
  movie failed. Subsequent imports reuse valid links. Avoid deleting shared records.

When investigating a failure, look for the import stage, reason, reference and TMDB ID
in Craft’s logs. The worker uses the attempt ID as its reference. Search and preview
failures have separate references in their JSON responses. Keep request URLs, query
strings, headers and bodies out of support reports. TMDB v3 requests include the key
in the query string, so configure any proxy or HTTP tracing to redact it.

A queue worker has 24 hours to claim each approval. A claimed request with no recorded
outcome after another 24 hours is reported as interrupted. Replaying a claimed job cannot
apply the approval twice. Status is available to the initiating user for up to seven days
from submission. Later submissions prune older records. An idle installation may retain
rows longer. The plugin records IDs, timestamps, a review hash and an outcome, warning codes and up to
three local field names per warning group. It keeps API response bodies out of the attempt table. Browser choices disappear on reload.

### Queue limits and retries

Each queued movie requests 300 seconds of worker time. Use an isolated CLI worker with
`pcntl` for [Yii timeout enforcement](https://www.yiiframework.com/extension/yiisoft/yii2-queue/doc/guide/2.3/en/retryable).
Check that the queue driver supports reservations and that supervisor, container and PHP
limits allow the job to finish. Verify the reservation on staging after changing queue
settings. Allow time for shutdown before replacing a worker. Storage writes, database locks
and other plugins can still run past the deadline.

The worker makes up to three attempts to fetch movie details within the first 35 seconds.
Each request allows five seconds to connect and ten seconds total. Only connection failures,
HTTP 408, 429, 500, 502, 503 and 504 qualify. The worker waits 250 ms before the second
attempt and 500 ms before the third, plus up to 100 ms of jitter. It honors a longer
`Retry-After` value. If TMDB asks for more than two seconds, the worker stops and reports
the wait to the editor. After the wait, search again and review the movie. Check the
`movie-retry` log entries for the attempt number and delay. Direct PHP imports make a single
detail request. Automatic retries never repeat the save or upload steps.

The worker reserves the last minute for saving. It skips new artwork downloads when
configuration and a 15-second download might consume that time. If the movie saves with
warnings, check the artwork and credits before approving another import. Already linked
files remain available. A later import can fill missing artwork and can also change live
fields.

### Recovering an interrupted upload

Craft can write a file before the database commits the asset. If a worker stops in between,
a retry skips that image while the earlier file is still present. The movie can still save.
An administrator should check the import warning and the pending upload number in Craft’s
logs. For a restricted volume, ask someone with storage access to review the object.

1. Pause imports for the affected movie or person. Back up the site. Inspect the matching
   record in the table named `movieimporter_uploads` with your Craft table prefix. It records
   the TMDB ID, image role, site, volume UID, relative path and SHA-256 of the temporary file.
2. Confirm volume and folder history, file contents, asset index, relations, revisions and
   downstream uses. A matching hash alone cannot establish ownership. Stop if the file
   is shared, has changed, or the volume is unavailable. Do not delete the row to force a retry.
3. If the operator verifies an unused orphan, move it to a private recovery location when
   permitted. Restore storage connectivity and submit a reviewed import. The plugin checks
   that the old path is absent before proceeding. Verify the new link, the file and its
   relations. Confirm the pending record cleared. Handle any recovery copy under the site’s
   retention policy.

## Field mapping

The importer requests credits when a mapped role has a configured people destination.
Only a logo mapping requests the image gallery. Posters and backdrops use the main movie
response. Each preview batch or import checks image configuration at most once. If TMDB
cannot supply it, Search still shows text and the next operation can try again. Valid
configuration stays in Craft’s cache for one day.

The mapping table follows the selected movie entry type’s field layout. Check the title
row first. Movie Importer supplies the TMDB title on each import. If Craft generates titles
from a format, test the result on staging. The table explains which fields it cannot fill,
including Matrix and Categories. After changing the destination, save and review the
mappings before you import again.

**Plain Text** accepts the scalar values listed below. **Number** accepts runtime, budget,
revenue, rating, vote count and TMDB ID, with the field’s precision and bounds. A **Date**
field with the date enabled accepts the release date as a calendar day in Craft’s time zone.
Use a separate field for time-of-day information. Incompatible or out-of-range values
leave existing content intact. Unsupported controls and custom subclasses do not receive
scalar data. When saving settings, review the warning about invalid assignments. Saving
drops those mappings, while missing handles stay available for layout recovery.

The mappable TMDB values are title, original
title, tagline, overview, status, release date, runtime, original language, budget, revenue,
homepage, TMDB rating, TMDB vote count, IMDb ID and TMDB ID.

- **TMDB rating and vote count are a snapshot**, written at import time and not kept in sync
  afterwards. They drift as people keep voting. Re-importing a movie refreshes them.
- **Budget and revenue are skipped when TMDB has no figure.** TMDB reports an unknown budget
  or revenue as `0`, which would read as “$0” rather than “unknown”, so those are treated as
  absent — leaving whatever you entered by hand untouched.

### Artwork

Use **Assets** fields that accept images. Choose **Artwork on re-import** in Settings or
override `artworkPolicy` in `config/movie-importer.php`. The selection covers posters,
backdrops, logos and person headshots, including people credited on other movies.

| Policy | What the importer does when TMDB supplies artwork |
| --- | --- |
| Reuse linked files (`reuse`, default) | Reuse the linked file for this site, TMDB ID and image kind, even if the path or size changed. This can replace manual selections. |
| Keep populated artwork fields (`preserve`) | Leave every nonempty field alone. Fill empty fields using linked files or a new download. |
| Refresh changed artwork (`refresh`) | Download a separate file when the source path or requested size changes, or once for a legacy link without a fingerprint. This can replace manual selections. |

Missing remote artwork leaves the current relation untouched. The importer compares a
digest of path and requested size. It cannot detect different bytes at the same path,
an in-place edit or a missing storage object behind a valid asset record. Refresh retains
older files. Check other uses before removing any file. Choose compatible volumes for
fields sharing an image. An incompatible location prevents reuse and produces a warning.

If saving a movie would make Craft move an existing file, the importer stops the save.
This can happen when a restricted folder uses a title that changes on re-import. Check
all restricted Assets fields, including unmapped ones. Use a stable folder for shared
artwork and review any related entries or uploads already saved before trying again.
Use [Craft transforms](https://craftcms.com/docs/5.x/development/image-transforms.html)
for local renditions.

For first-pass imports, use a static upload folder or a title-backed `{title}` or `{slug}`
path. A new entry has no `{id}` until Craft saves it. With an ID-based path the importer
skips that download and warns. Review the saved movie and re-import to fill the field.
For a slug-based folder, the importer checks whether Craft needs to add a suffix to
avoid an existing URL. This check does not reserve the URL. Test custom URL rules,
generated titles, concurrent imports and remote filesystems on staging.

Only HTTPS transfers from `image.tmdb.org/t/p/` are accepted. No redirects. Raster files
must decode as JPEG, PNG, GIF or WebP and fit within 20 MiB, 8,192 pixels per side and
16 million pixels overall. Simple static SVG logos up to 1 MiB are allowed. Scripts,
stylesheets, embedded images and linked resources are excluded. Craft’s validation
still applies. An unsupported image produces a warning and the movie can still save.

One more thing worth knowing about the logo:

- **The logo is picked for you, and some films have none.** TMDB doesn’t designate a single
  primary logo — only a list of candidates in different languages — so Movie Importer chooses
  one in your primary site’s language if available, otherwise an English one, otherwise the
  first logo TMDB lists, which is TMDB’s own ranking. There’s no setting to choose a language
  or pick a specific logo. Films with no logo on TMDB at all are common for obscure or
  low-popularity titles; when that happens the field is left empty and nothing is reported.

### Related entries

Use a Channel or Structure available on the primary site. The importer checks the field’s
sources, target site and native section and entry type conditions before creating related
entries. Existing selections, including disabled entries, count toward the field limit.
If a field is full, extra credits or genres are skipped with a warning.

Genres and cast/crew both map through **Entries** fields on the movie entry type, using the
same row in the mapping table: each Entries field is set to receive one thing — your movie’s
genres, the whole cast, a specific crew job, or a whole crew department — and more than one
field can be set to receive genres, if you want. A crew role is a specific job (Director,
Screenplay, Writer, Story, Novel, Producer, Executive Producer, Director of Photography,
Editor, Original Music Composer, Production Designer, Costume Designer or Casting), or a whole
department (Directing, Writing, Production, Camera, Editing, Sound, Art, Costume & Make-Up,
Visual Effects, Lighting or Crew). Both job and department are offered because neither alone
is reliable: on a sample of six films, mapping the job `Writer` matched nobody on Fight Club,
The Godfather or Parasite — their writing credits used job titles like Novel, Screenplay and
Story instead — while mapping the whole `Directing` department on Fight Club pulled in five
people, including two assistant directors and a script supervisor, alongside the director. Use
whichever axis actually matches the credit you're after.

Credited people are found-or-created in a People section and entry type you choose, and related
through the field mapped to their role. **A person is identified by their TMDB person id, never
by name**, so an existing entry with the same title is never reused — TMDB has more than one
person named “Chris Evans”, for example. If an entry with that name already exists and isn't
linked to that TMDB person, Movie Importer creates a second entry rather than guessing, and logs
the TMDB person ID with a name-collision warning for manual review. New person entries are
created enabled.

A **People per role** setting caps how many people each mapped field relates — a film's full crew
list can run into the hundreds — applied per field, after duplicates are removed, with a default
of 10. Re-importing a film adds the people TMDB credits without removing anyone you related to a
mapped field by hand.

Map a person’s headshot to an **Assets** field on the person entry type. Select a
profile size and review the [artwork policy](#artwork) before importing.

## Integration notes

Movie Importer targets Craft 5. Its API client, configuration lookup and downloader are
lazy plugin components (`tmdb`, `tmdbConfig`, `imageDownloader`). Tests can replace them
through the plugin’s component setters before first use. The public getters still work.

For trusted PHP code, `Plugin::$plugin->getImport()->import($tmdbId)` accepts a positive
movie ID and runs synchronously on the primary site. This can update an existing linked
entry immediately. The caller owns authorization and editorial approval. The service uses
the current identity when available. It has no CP review token, job history or automatic
detail retries. It checks for competing edits while TMDB responds and again before
saving. If it fails, inspect the current entry before retrying. Never pass an untrusted
request directly into this method.

Check `ImportResult::isSuccess()` and `status` (`created`, `updated`, `notFound` or `failed`).
Successful results have an `elementId` and can include `warnings`. Inspect `reason` and
`retryAfter` when available on failures. Keep diagnostic strings private. Use
`getTmdb()->getMovie($tmdbId)` for a remote read with credits and images by default.
Treat job payloads, `executeAttempt()`, CP endpoints, records, mapping helpers and browser
scripts as internal implementation details. CP submissions require the current
`rulesVersion` from the rendered form. Reload open tabs after an upgrade. Use normal
Craft entry queries for saved content.

The Entries shortcut relies on the CP element-index hook, Garnish’s `afterInit` event,
Craft’s source and site selection events, toolbar helpers and `Craft.Slideout`. Search and
Bulk use separate routes. After a Craft upgrade, verify those routes and permissions, then
switch sections and sites, reopen the panel and confirm that focus returns to search.
If the index helpers are missing, use the Movie Importer page.

## License

The [Craft Plugin Store](https://plugins.craftcms.com/movie-importer) lists one Standard
edition at **$39**. After the first year, **$15 per year** renews access to updates.
Renewal is optional. You can keep using your licensed version. Craft offers trials on
eligible development and staging domains. Purchase a license before going live.

See [LICENSE.md](LICENSE.md) for the single-production-environment license and
[Craft’s terms](https://craftcms.com/terms-of-service) for trials, renewals and refunds.
TMDB permissions are separate.

## Support

Report reproducible plugin bugs in [GitHub Issues](https://github.com/rogertinch/craft-movie-importer/issues).
Use [private email](mailto:ret@tinch.co) for security or data-loss concerns. Include the
plugin, Craft, PHP and database versions, the import path you used, expected and actual
behavior, and a minimal example with synthetic data. For a queued import, include the
queue driver and the sanitized failure reason. Omit API keys, license keys, status tokens,
private content, database exports and raw logs.

These channels cover Movie Importer behavior. Check worker configuration with your host
and contact TMDB about account access or data rights. The software license does not
guarantee technical support or a response time.

## Attribution and data handling

This product uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.

The plugin license covers the software. Check the [TMDB API terms](https://www.themoviedb.org/api-terms-of-use)
and [TMDB FAQ](https://developer.themoviedb.org/docs/faq) for your own use.
Section 2 of the public terms requires a separate written agreement for commercial use.
An API key alone does not establish permission. Check your agreement for the site,
distributor, image use and redistribution. The control panel includes credits.
For your site, place an [approved TMDB logo](https://www.themoviedb.org/about/logos-attribution)
and the applicable notice above in an About or Credits area. Keep your own brand more
prominent and avoid suggesting endorsement.

### Retention and removal

The public terms limit caching to six months (§1C) and address purge on termination (§1D).
Confirm how your agreement treats edited entries, images, transforms, exports, fixtures
and backups before use. This plugin does not automatically remove source material.

| Copy | Owner and review |
| --- | --- |
| TMDB image configuration | The developer can clear Craft’s one-day configuration cache. |
| Titles, mapped text, credited people, genres and relations | The editor should inventory each site, translation, draft and revision. Check original writing and imported values separately. |
| Assets, transforms, remote storage and CDN | The asset owner should check all uses, including shared files, local replacements and cropped derivatives. |
| Queue records, logs, feeds, search indexes, exports and backups | Operations should record recipients, access, expiry and restore safeguards. Include staging and test copies. |

For a takedown or termination, pause affected imports and publication. Record the source ID,
affected sites, owner and deadline privately. Inventory the links and mappings before
uninstalling. A link does not identify who wrote every field. Flag uncertain or shared
material for review. Have the responsible owner confirm removal scope and any permitted
retention. Remove or replace the approved material in every affected copy, clear derived
caches, check public URLs and verify that restoring a backup will not republish it. Keep a
record of verification and unresolved exceptions.

Check for references on all affected sites after removal. Craft may leave stale relation
rows until [garbage collection](https://craftcms.com/docs/5.x/reference/cli.html#gc) runs.
Review the scope of normal site maintenance with the operator. Restore backups in isolation
and reapply removals before enabling publication, queue workers or exports.

**Uninstalling drops the link, attempt and pending upload tables. Craft entries and files
remain.** Reconcile any pending files first. Reinstalling without links can create duplicates.
