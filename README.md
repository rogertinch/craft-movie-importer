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
- A movie’s cast and crew import as related People entries — map Entries fields on the movie
  entry type to the roles you want (cast, a specific job, or a whole department), with a shared
  headshot field and a configurable limit applied per role.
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
8. Optionally map cast and crew: pick a People section and entry type, then map one or more
   Entries fields on your movie entry type to the roles you want, and optionally an Assets field
   on the person entry type for headshots
9. Open **Movie Importer** in the control panel’s main navigation to search TMDB and import a movie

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

Cast and crew map separately to **Entries** fields on the movie entry type, one field per role.
A role is `Cast`, a specific crew job (Director, Screenplay, Writer, Story, Novel, Producer,
Executive Producer, Director of Photography, Editor, Original Music Composer, Production
Designer, Costume Designer or Casting), or a whole crew department (Directing, Writing,
Production, Camera, Editing, Sound, Art, Costume & Make-Up, Visual Effects, Lighting or Crew).
Both job and department are offered because neither alone is reliable: on a sample of six films,
mapping the job `Writer` matched nobody on Fight Club, The Godfather or Parasite — their writing
credits used job titles like Novel, Screenplay and Story instead — while mapping the whole
`Directing` department on Fight Club pulled in five people, including two assistant directors and
a script supervisor, alongside the director. Use whichever axis actually matches the credit
you're after.

Credited people are found-or-created in a People section and entry type you choose, and related
through the field mapped to their role. **A person is identified by their TMDB person id, never
by name**, so an existing entry with the same title is never reused — TMDB has more than one
person named “Chris Evans”, for example. If an entry with that name already exists and isn't
linked to that TMDB person, Movie Importer creates a second entry rather than guessing, and logs
a warning naming the collision so you can find and merge it by hand. New person entries are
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

## Attribution

This product uses the TMDB API but is not endorsed or certified by TMDB.
