<?php

/**
 * Copy to your project's config/movie-importer.php to override plugin settings.
 *
 * Anything set here wins over what is saved on the settings screen — Craft's
 * Plugins::createPlugin() merges this file over the stored settings, PER
 * TOP-LEVEL KEY. Note the screen does not grey the overridden field out, so a
 * value set here silently beats what an editor types there; prefer setting
 * only what you really want pinned per environment.
 *
 * Every property on tinch\movieimporter\models\Settings can be overridden this
 * way — apiKey, defaultSectionId, defaultEntryTypeHandle, movieMap, imageMap,
 * posterSize, backdropSize, genreSectionId, genreEntryTypeHandle,
 * peopleSectionId, peopleEntryTypeHandle, and more — but the API key is the
 * one usually worth pinning.
 *
 * relationMap maps a Craft field handle on the movie entry type to what it
 * receives, and covers BOTH genre and credit relations in one vocabulary:
 *
 *     'relationMap' => [
 *         'movieGenres' => 'genre',           // Settings::ROLE_GENRE
 *         'movieCast' => 'cast',               // Credit::ROLE_CAST
 *         'movieDirector' => 'job:Director',   // Credit::JOB_PREFIX . '<TMDB job>'
 *         'movieWriters' => 'dept:Writing',    // Credit::DEPT_PREFIX . '<TMDB department>'
 *     ],
 *
 * genreFieldHandle (a single handle) and peopleMap (handle => credit role) are
 * the PRE-unification settings this key replaced. They are still declared on
 * Settings and still read, but ONLY as a read-only fallback:
 * Settings::resolveRelationMap() folds them into relationMap's shape at read
 * time, and ONLY while relationMap itself is empty — the moment relationMap
 * is non-empty (which happens on the FIRST save made through the current
 * settings screen, whether or not you touch this file), resolveRelationMap()
 * short-circuits and genreFieldHandle/peopleMap stop being consulted at all.
 * Pinning either of them here past that point is silently inert. Prefer
 * relationMap for any new or ongoing per-environment override.
 */
return [
    'apiKey' => '$TMDB_API_KEY',
];
