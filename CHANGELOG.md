# Release Notes for Movie Importer

## 1.0.0 - 2026-08-12

Initial release.

### Added
- Search TMDB from the Craft control panel and import a movie as a Craft entry.
- Map TMDB fields to your section’s entry-type fields on the plugin settings screen (scalar values).
- Queued imports: importing runs as a job, creating a disabled entry and updating it in place on re-import.
- Poster and backdrop images download into Craft Assets and relate to the entry, each mapped to its own Assets field, with configurable sizes sourced from TMDB’s configuration.
- Import a movie’s genres as related entries: found-or-created in a configurable section and related through an Entries field, deduped by TMDB genre ID via the links table. Chosen over categories/tags, which Craft 6 removes.
- Import identity is tracked in a plugin-owned links table, so re-imports dedupe and deleted entries/assets re-import cleanly.

### Security
- The TMDB API key is stored as an environment variable reference (`$TMDB_API_KEY`), never the literal value, and is redacted from error messages.
