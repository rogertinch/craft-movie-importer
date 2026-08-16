# Movie Importer

Import movies from [TMDB](https://www.themoviedb.org/) into Craft CMS entries. Search TMDB
from the control panel, pick a result, and Movie Importer creates or updates an entry whose
fields you map on the settings screen.

## Features

- Search TMDB in the Craft control panel and import a movie as an entry.
- Map TMDB fields to your entry type’s fields, with the mapping stored per section/entry type.
- Imports run through the queue, so large imports never block a web request.
- Re-importing the same movie updates the existing entry in place (no duplicates).
- The poster, backdrop and logo download into Craft Assets and relate to the entry.
- A movie’s genres import as related entries in a section you choose — found-or-created and
  deduped, so the same genre is reused across movies and your hand-added genres are kept on re-import.
- The TMDB API key is stored as an environment variable reference, never as a literal.

## Requirements

Craft CMS 5.0.0+, PHP 8.2+, and a TMDB API key.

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
5. Map TMDB fields to your custom fields
6. Optionally map the poster, backdrop and logo to Assets fields, and pick their image sizes
7. Optionally map genres: pick a Genres section and entry type, and the Entries field on your
   movie entry type that holds the relation
8. Open **Movie Importer** in the control panel’s main navigation to search TMDB and import a movie

Imported entries are created disabled so an editor can review before publishing. Only
users with permission to save entries in the destination section can search or import.

The destination entry type should have a title field (or a title format) — a movie's TMDB
title is written to the entry title, and the settings screen warns you if the chosen entry
type can't store one.

Text (scalar) values map to your text fields. The mappable TMDB values are title, original
title, tagline, overview, status, release date, runtime, original language, budget, revenue,
homepage, TMDB rating, TMDB vote count, IMDb ID and TMDB ID.

Two things worth knowing about those values:

- **TMDB rating and vote count are a snapshot**, written at import time and not kept in sync
  afterwards. They drift as people keep voting. Re-importing a movie refreshes them.
- **Budget and revenue are skipped when TMDB has no figure.** TMDB reports an unknown budget
  or revenue as `0`, which would read as “$0” rather than “unknown”, so those are treated as
  absent — leaving whatever you entered by hand untouched.

The poster, backdrop and logo images map separately to **Assets** fields; each image downloads
once into that field’s own upload location and is re-fetched automatically if the asset is
later deleted. Other relational field types (Entries, Categories, Matrix, …) aren’t part of the
mapping yet.

One more thing worth knowing about the logo:

- **The logo is picked for you, and some films have none.** TMDB doesn’t designate a single
  primary logo — only a list of candidates in different languages — so Movie Importer chooses
  one in your primary site’s language if available, otherwise an English one, otherwise the
  first logo TMDB lists, which is TMDB’s own ranking. There’s no setting to choose a language
  or pick a specific logo. Films with no logo on TMDB at all are common for obscure or
  low-popularity titles; when that happens the field is left empty and nothing is reported.

## License

Movie Importer is commercial software. A license costs **$39** (one-time) with an optional
**$15/year** renewal for continued updates and support after the first year; the plugin keeps
working without renewing. You can trial it for free on any non-public (local/staging) domain —
a license is only required once the site goes live. See [LICENSE.md](LICENSE.md).

## Support

- Issues: <https://github.com/rogertinch/craft-movie-importer/issues>
- Email: ret@tinch.co

## Attribution

This product uses the TMDB API but is not endorsed or certified by TMDB.
