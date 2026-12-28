<?php

/**
 * Copy to your project's config/movie-importer.php to override plugin settings.
 *
 * Anything set here wins over what is saved on the settings screen — Craft's
 * Plugins::createPlugin() merges this file over the stored settings, PER
 * TOP-LEVEL KEY. Settings lists the names of file overrides. Only pin what
 * you need and use an environment reference for apiKey. A literal value is
 * never shown in the form. Review the Project Config diff after saving.
 *
 * Every property on tinch\movieimporter\models\Settings can be overridden this
 * way. Prefer defaultSectionUid and defaultEntryTypeUid for the movie
 * destination. Use genreSectionUid, genreEntryTypeUid, peopleSectionUid and
 * peopleEntryTypeUid for related entries. Use UIDs from the same Project
 * Config across environments. Existing SectionId and EntryTypeHandle file
 * overrides still win over saved settings. If both formats are supplied in
 * this file, the UID wins. Field mappings still use field handles.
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
    // 'selectiveRefresh' => true, // Opt in to reviewing individual text and number fields on Search.
    // 'artworkPolicy' => 'preserve', // reuse (default), preserve nonempty fields, or refresh changes
    'apiKey' => '$TMDB_API_KEY',
];
