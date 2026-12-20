# Movie Importer

Import movies from [TMDB](https://www.themoviedb.org/) into Craft CMS entries. Search TMDB
from the control panel, pick a result, and Movie Importer creates or updates an entry whose
fields you map on the settings screen.

## Features

- Search TMDB in the Craft control panel and import a movie as an entry.
- Paste and review up to 50 movies at once before adding the ready matches to Craft’s queue.
- Map every field on your entry type — text values, images, genres and cast/crew credits — in
  a single settings table, stored per section/entry type.
- Craft’s queue handles entry creation and downloads. Search and preview still contact TMDB during a request.
- Re-import updates the reviewed entry in place. Conflicting edits require a new review.
- The poster, backdrop and logo download into Craft Assets and relate to the entry.
- A movie’s genres import as related entries in a section you choose — found-or-created and
  deduped, so the same genre is reused across movies and your hand-added genres are kept on re-import.
- A movie’s cast and crew import as related People entries — map Entries fields on the movie
  entry type to the roles you want (cast, a specific job, or a whole department), with a shared
  headshot field and a configurable limit applied per role.
- The TMDB API key is stored as an environment variable reference, never as a literal.

## Requirements

Composer targets Craft 5.x, PHP 8.2 through 8.x and Guzzle 7.19.1 through 7.x. Use a
patched installation with a working [Craft queue](https://craftcms.com/docs/5.x/system/queue.html).
The Guzzle minimum excludes versions affected by a [security advisory](https://github.com/guzzle/guzzle/security/advisories/GHSA-jxpx-53gf-mvvw).
Check the full host dependency tree before deployment. Keep Composer advisory blocking enabled.

This unreleased update was exercised on isolated Craft 5.10.13.2 hosts with PHP 8.4 and 8.5.
The TMDB client tests also passed on PHP 8.2. The full minimum-version combination and a
clean current Craft install still need verification.

Use your own TMDB v3 API key. Confirm your intended use and image rights before importing.
See [Attribution and data handling](#attribution-and-data-handling).

## Installation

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

## Upgrading from 1.4.0 or earlier

1. Pause new submissions. Drain old import jobs and stop old workers. Back up the database,
   asset volumes and Project Config together. Jobs without an identifiable editor and
   approval cannot run on the new version. Review them again in Search.
2. Install the updated package and run `php craft up` through your deployment process.
   Schema 1.1.1 adds tables for import attempts and pending file writes. Keep existing TMDB
   links. If you run queue listeners, use isolated jobs and restart workers on deploy.
3. On the source environment for [Project Config](https://craftcms.com/docs/5.x/extend/project-config.html),
   verify the movie, genre and people destinations against your current content. Save settings
   to record their UIDs. Review the YAML diff before deploying it. An old numeric ID can point
   to a different section elsewhere. Reconcile ambiguous IDs before saving. Existing ID and
   handle settings remain readable. See `config.php` for file overrides.
4. Deploy the same code and config to workers. Restart them after settings or code changes,
   reload open import pages and verify a disabled test movie on staging. Workers on different
   machines must share Craft’s mutex backend. To roll back, stop all workers and restore the
   matching code, database, files and config together. Do not uninstall to roll back.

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

## Checking an import

On Search or Bulk import, expand **Your recent imports** to see the most recent result per
movie from your last 50 submissions in the past seven days. Reload to update the list.
The list is private to the submitting editor and primary site. A reload does not requeue jobs.
Finish submitting any pasted list first. Unsubmitted choices stay in this tab only.

**Re-import** keeps the existing publishing state. Updates to an enabled movie can appear
on the site immediately. TMDB replaces the title and any mapped values it supplies.
Missing values are skipped. Keep editorial copy in separate fields. Existing genre and
credit relations are kept, including disabled entries. Mapped artwork and headshots can
replace manual selections with previously linked files. A second create request cannot
silently refresh the first.
If your permissions, destination, link or mapped content change, check the entry and search
again. Previously saved movies remain available when TMDB is offline.

- **Completion unconfirmed** means polling timed out or the result could not be verified.
  Check again on the same row. This does not enqueue another job. An administrator can
  inspect Craft’s queue and logs. A link alone cannot confirm the latest refresh.
- **Nothing imported** means TMDB did not return that movie. An earlier entry stays intact.
- **Saved with warnings** means the movie saved but some optional work needs review.
  Check its fields, related entries and files. Administrators can match the attempt ID in logs.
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
rows longer. The plugin records IDs, timestamps, a review hash and an outcome, and keeps
API response bodies out of the attempt table. Browser choices disappear on reload.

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

Once you choose a section and entry type, the settings screen lists every field on it in a
mapping table, grouped the same way as the entry's own edit screen. The entry's title is
always the first row — it isn't something you map, since Movie Importer always writes the
movie's title there — so the destination entry type should have a title field (or a title
format); the table's title row warns you if it doesn't. Fields whose type Movie Importer can't
map into (Matrix, Categories, and so on) are listed too, with the reason, rather than being
left off.

Text (scalar) values map to your text fields. The mappable TMDB values are title, original
title, tagline, overview, status, release date, runtime, original language, budget, revenue,
homepage, TMDB rating, TMDB vote count, IMDb ID and TMDB ID.

Two things worth knowing about those values:

- **TMDB rating and vote count are a snapshot**, written at import time and not kept in sync
  afterwards. They drift as people keep voting. Re-importing a movie refreshes them.
- **Budget and revenue are skipped when TMDB has no figure.** TMDB reports an unknown budget
  or revenue as `0`, which would read as “$0” rather than “unknown”, so those are treated as
  absent — leaving whatever you entered by hand untouched.

Poster, backdrop and logo images map to **Assets** fields. Imports reuse a linked asset for
the same site, movie and image type, even if the TMDB path or chosen size has changed.
A missing or inaccessible asset may require review before it can be downloaded again.
Other relational field types (Categories, Matrix, …) aren’t part of the mapping,
aside from the Entries fields covered next.

One more thing worth knowing about the logo:

- **The logo is picked for you, and some films have none.** TMDB doesn’t designate a single
  primary logo — only a list of candidates in different languages — so Movie Importer chooses
  one in your primary site’s language if available, otherwise an English one, otherwise the
  first logo TMDB lists, which is TMDB’s own ranking. There’s no setting to choose a language
  or pick a specific logo. Films with no logo on TMDB at all are common for obscure or
  low-popularity titles; when that happens the field is left empty and nothing is reported.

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

A person's headshot can map to an **Assets** field on the person entry type, at a configurable
size, downloading once and re-fetching automatically like the other images. Movie Importer owns
that field: it's replaced on every import that credits the person, including a headshot you set
by hand. A person with no headshot on TMDB is skipped, with no warning.

## License

Movie Importer is commercial software. A license costs **$39** (one-time) with an optional
**$15/year** renewal for continued updates and support after the first year; the plugin keeps
working without renewing. You can trial it for free on any non-public (local/staging) domain —
a license is only required once the site goes live. See [LICENSE.md](LICENSE.md).

## Support

- Issues: <https://github.com/rogertinch/craft-movie-importer/issues>
- Email: ret@tinch.co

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
