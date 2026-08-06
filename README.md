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

Imported entries are created disabled so an editor can review before publishing.

## Attribution

This product uses the TMDB API but is not endorsed or certified by TMDB.
