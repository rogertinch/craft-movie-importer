# Movie Importer

Import movies from [TMDB](https://www.themoviedb.org/) into Craft CMS entries.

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
6. Open **Movie Importer** in the control panel’s main navigation to search TMDB and import a movie

Imported entries are created disabled so an editor can review before publishing. Only
users with permission to save entries in the destination section can search or import.

The destination entry type should have a title field (or a title format) — a movie's TMDB
title is written to the entry title, and the settings screen warns you if the chosen entry
type can't store one. Only scalar fields can be mapped; relational fields (Assets, Entries,
Categories, Matrix, …) aren't offered in the mapping list.

## Attribution

This product uses the TMDB API but is not endorsed or certified by TMDB.
