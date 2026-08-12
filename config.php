<?php

/**
 * Copy to your project's config/movie-importer.php to override plugin settings.
 *
 * Anything set here wins over what is saved on the settings screen — Craft
 * merges this file over the stored settings. Note the screen does not grey the
 * overridden field out, so a value set here silently beats what an editor types
 * there; prefer setting only what you really want pinned per environment.
 *
 * Every property on tinch\movieimporter\models\Settings can be overridden this
 * way — apiKey, defaultSectionId, defaultEntryTypeHandle, movieMap, imageMap,
 * posterSize, backdropSize, and the genreSectionId / genreEntryTypeHandle /
 * genreFieldHandle trio — but the API key is the one usually worth pinning.
 */
return [
    'apiKey' => '$TMDB_API_KEY',
];
