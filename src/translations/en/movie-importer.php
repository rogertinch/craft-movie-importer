<?php

return [
    'New Movie Import entry' => 'New Movie Import entry',
    'TMDB API key' => 'TMDB API key',
    'Set this to an environment variable such as $TMDB_API_KEY.' => 'Set this to an environment variable such as $TMDB_API_KEY.',
    'Destination section' => 'Destination section',
    'Entry type' => 'Entry type',
    'Save to load this entry type’s fields. The mapping below still describes the saved entry type, so it has been turned off until you save.'
        => 'Save to load this entry type’s fields. The mapping below still describes the saved entry type, so it has been turned off until you save.',
    'Import mapping' => 'Import mapping',
    'Each row below is one of your fields — choose which TMDB value it receives. A field mapped to a value or an image is refreshed from TMDB on every import, overwriting what is there. A field mapped to genres or credits instead adds relations without removing ones you added by hand. A field left on “—” is never touched.'
        => 'Each row below is one of your fields — choose which TMDB value it receives. A field mapped to a value or an image is refreshed from TMDB on every import, overwriting what is there. A field mapped to genres or credits instead adds relations without removing ones you added by hand. A field left on “—” is never touched.',
    'Select a section to configure import mapping.' => 'Select a section to configure import mapping.',
    'Select an entry type to configure import mapping.' => 'Select an entry type to configure import mapping.',
    'The saved entry type no longer exists in this section. Choose an entry type above to configure import mapping.'
        => 'The saved entry type no longer exists in this section. Choose an entry type above to configure import mapping.',
    'Use an environment variable reference such as {example}.' => 'Use an environment variable reference such as {example}.',

    // ---------------------------------------------------------------------
    // The unified mapping table (Task 4) — one row per field on the movie
    // entry type, covering scalar, image and relation rows together.
    // ---------------------------------------------------------------------
    'Field' => 'Field',
    'Receives' => 'Receives',
    'Warning' => 'Warning',
    'Movie title (always)' => 'Movie title (always)',
    '{type} fields can’t receive TMDB values.' => '{type} fields can’t receive TMDB values.',

    // Image options offered on every image row (MappingOptionsBuilder::imageOptions()).
    // These were missing before this branch too — settings.twig's poster/backdrop/logo
    // SIZE selects below carry the same pre-existing gap, closed here because both
    // now live in a file this branch's completeness test scans.
    'Poster' => 'Poster',
    'Backdrop' => 'Backdrop',
    'Logo' => 'Logo',

    // ---------------------------------------------------------------------
    // Row-level warnings (Task 5) — attached to the row they concern by
    // MappingOptionsBuilder, rendered by _map-row.twig.
    // ---------------------------------------------------------------------
    'The “{name}” entry type has no title field or title format, so imported movies will have no title. Add a Title field to this entry type (or set a title format) so the movie title can be saved.'
        => 'The “{name}” entry type has no title field or title format, so imported movies will have no title. Add a Title field to this entry type (or set a title format) so the movie title can be saved.',
    'The “{field}” field was mapped to both genres and the “{role}” credit role. A field can now hold only one, so it kept genres and the credit role was dropped. Map that role to a different field if you still want it.'
        => 'The “{field}” field was mapped to both genres and the “{role}” credit role. A field can now hold only one, so it kept genres and the credit role was dropped. Map that role to a different field if you still want it.',
    'The “{field}” field can’t relate entries from the “{section}” section, so what it receives won’t be saved on import. Add that section to the field’s sources, or choose a different field or section.'
        => 'The “{field}” field can’t relate entries from the “{section}” section, so what it receives won’t be saved on import. Add that section to the field’s sources, or choose a different field or section.',

    // Genre option offered on every relation row (MappingOptionsBuilder's
    // optgroup label and the option itself share the string).
    'Genres' => 'Genres',

    // Labels for MovieDetail::mappablePaths(), translated in
    // MappingOptionsBuilder::scalarOptions() because MovieDetail is Craft-free and
    // can't call Craft::t() itself. (They were translated in settings.twig until
    // the unified-mapping-table phase moved option building into the builder.)
    // MovieDetailTest asserts every advertised label has an entry here.
    'Title' => 'Title',
    'Original title' => 'Original title',
    'Tagline' => 'Tagline',
    'Overview' => 'Overview',
    'Status' => 'Status',
    'Release date' => 'Release date',
    'Runtime (minutes)' => 'Runtime (minutes)',
    'Original language' => 'Original language',
    'Budget' => 'Budget',
    'Revenue' => 'Revenue',
    'Homepage' => 'Homepage',
    'TMDB rating' => 'TMDB rating',
    'TMDB vote count' => 'TMDB vote count',
    'IMDb ID' => 'IMDb ID',
    'TMDB ID' => 'TMDB ID',

    // Image size selects (settings.twig) and the genre destination selects —
    // the rest of the "pre-existing gap" this branch's completeness test
    // closed by virtue of settings.twig now being one of its scanned files.
    'Poster size' => 'Poster size',
    'Backdrop size' => 'Backdrop size',
    'Logo size' => 'Logo size',
    'Genre section' => 'Genre section',
    'Genre entry type' => 'Genre entry type',

    // ---------------------------------------------------------------------
    // Related entry destinations — where genre and person entries land.
    // ---------------------------------------------------------------------
    'Related entry destinations' => 'Related entry destinations',
    'Where genre and person entries are created when a field above is mapped to a relation. These are ignored until at least one field receives genres or credits.'
        => 'Where genre and person entries are created when a field above is mapped to a relation. These are ignored until at least one field receives genres or credits.',
    'A person is matched by their TMDB person id, never by name. An entry this plugin has not imported is never adopted, so if someone with the same name already exists a second entry is created rather than reusing it — two different people really can share a name, and a wrong match would quietly follow that person onto every film imported afterwards.'
        => 'A person is matched by their TMDB person id, never by name. An entry this plugin has not imported is never adopted, so if someone with the same name already exists a second entry is created rather than reusing it — two different people really can share a name, and a wrong match would quietly follow that person onto every film imported afterwards.',
    'People section' => 'People section',
    'Person entry type' => 'Person entry type',
    'People per role' => 'People per role',
    'How many people each field receives. Applied per role, after duplicates are removed — a film’s crew runs to hundreds of credits, so this is what keeps an import to the names worth showing.'
        => 'How many people each field receives. Applied per role, after duplicates are removed — a film’s crew runs to hundreds of credits, so this is what keeps an import to the names worth showing.',
    'Headshot field' => 'Headshot field',
    'The Assets field on the person entry type that receives their TMDB headshot. Leave on “—” to import people without photos.'
        => 'The Assets field on the person entry type that receives their TMDB headshot. Leave on “—” to import people without photos.',
    'This entry type has no Assets fields. Add one to import headshots.'
        => 'This entry type has no Assets fields. Add one to import headshots.',
    'Headshot size' => 'Headshot size',

    // Role optgroup labels, and the labels for PeopleMap::roles(). Translated in
    // MappingOptionsBuilder::creditRoleOptions() rather than the template,
    // because PeopleMap and Credit are Craft-free and can't call Craft::t()
    // themselves — the same arrangement as the mappablePaths labels above.
    // Only the LABELS are
    // translated; the option values stay TMDB's own job and department strings,
    // which Credit::matchesRole() compares verbatim.
    'Cast' => 'Cast',
    'By job' => 'By job',
    'By department' => 'By department',

    // PeopleMap::JOBS
    'Director' => 'Director',
    'Screenplay' => 'Screenplay',
    'Writer' => 'Writer',
    'Story' => 'Story',
    'Novel' => 'Novel',
    'Producer' => 'Producer',
    'Executive Producer' => 'Executive Producer',
    'Director of Photography' => 'Director of Photography',
    'Editor' => 'Editor',
    'Original Music Composer' => 'Original Music Composer',
    'Production Designer' => 'Production Designer',
    'Costume Designer' => 'Costume Designer',
    'Casting' => 'Casting',

    // PeopleMap::DEPARTMENTS
    'Directing' => 'Directing',
    'Writing' => 'Writing',
    'Production' => 'Production',
    'Camera' => 'Camera',
    'Editing' => 'Editing',
    'Sound' => 'Sound',
    'Art' => 'Art',
    'Costume & Make-Up' => 'Costume & Make-Up',
    'Visual Effects' => 'Visual Effects',
    'Lighting' => 'Lighting',
    'Crew' => 'Crew',

    // Added by the hardening pass, 2026-08-18. These render on the two
    // EDITOR-facing surfaces (the CP nav page and the search panel) plus the
    // native mapping table's accessible name, and had no entries at all —
    // Craft::t() falls back to the source string, so English looked perfect
    // while every other locale silently lost them. PRODUCT.md puts the editor
    // first, so these are the last strings that should have been missing.
    'Entry' => 'Entry',
    'Movie Importer' => 'Movie Importer',
    'The section Movie Importer was set to import into no longer exists.' => 'The section Movie Importer was set to import into no longer exists.',
    'Movie Importer isn’t set up yet.' => 'Movie Importer isn’t set up yet.',
    'Choose a destination section and entry type, then map the TMDB fields you want.' => 'Choose a destination section and entry type, then map the TMDB fields you want.',
    'An administrator needs to choose a destination section and map the TMDB fields before movies can be imported.' => 'An administrator needs to choose a destination section and map the TMDB fields before movies can be imported.',
    'Go to settings' => 'Go to settings',
    'Find a movie' => 'Find a movie',
    'Type at least two characters to search.' => 'Type at least two characters to search.',
    'Imports are queued and land as disabled entries for you to review.' => 'Imports are queued and land as disabled entries for you to review.',
    'Open Entries' => 'Open Entries',
    'Search' => 'Search',
    'Bulk import' => 'Bulk import',
    'Paste movies' => 'Paste movies',
    'One movie per line. Use a title, Title (Year), TMDB ID, or TMDB movie URL. Maximum 50.'
        => 'One movie per line. Use a title, Title (Year), TMDB ID, or TMDB movie URL. Maximum 50.',
    'Your pasted list and review choices stay in this browser tab until you queue them.'
        => 'Your pasted list and review choices stay in this browser tab until you queue them.',
    'Review movies' => 'Review movies',
    'No movies need your attention.' => 'No movies need your attention.',
    'Edit pasted list' => 'Edit pasted list',
    'Import ready movies' => 'Import ready movies',
    'Action' => 'Action',
    'All {count, plural, =1{# movie was queued. You can leave this page while Craft processes it.} other{# movies were queued. You can leave this page while Craft processes them.}}'
        => 'All {count, plural, =1{# movie was queued. You can leave this page while Craft processes it.} other{# movies were queued. You can leave this page while Craft processes them.}}',
    'Already imported' => 'Already imported',
    'Check status' => 'Check status',
    'Check status for {title}' => 'Check status for {title}',
    'Checking…' => 'Checking…',
    'Choose match' => 'Choose match',
    'Duplicate' => 'Duplicate',
    'Duplicate of pasted line {line}.' => 'Duplicate of pasted line {line}.',
    'Edit entry' => 'Edit entry',
    'Edit entry for {title}' => 'Edit entry for {title}',
    'Import {count, plural, =1{# ready movie} other{# ready movies}}'
        => 'Import {count, plural, =1{# ready movie} other{# ready movies}}',
    'Import failed' => 'Import failed',
    'Imported' => 'Imported',
    'Invalid' => 'Invalid',
    'Movie Importer could not queue this movie. Please try again.'
        => 'Movie Importer could not queue this movie. Please try again.',
    'Movie Importer received an invalid response. Please try again.'
        => 'Movie Importer received an invalid response. Please try again.',
    'No matches were found.' => 'No matches were found.',
    'No TMDB movie was found for this ID.' => 'No TMDB movie was found for this ID.',
    'Nothing imported' => 'Nothing imported',
    'Paste no more than 50 movies at a time.' => 'Paste no more than 50 movies at a time.',
    'Pasted line' => 'Pasted line',
    'Queued/importing' => 'Queued/importing',
    'Queueing' => 'Queueing',
    'Queueing {count, plural, =1{# movie} other{# movies}}—keep this page open.'
        => 'Queueing {count, plural, =1{# movie} other{# movies}}—keep this page open.',
    'Ready' => 'Ready',
    'Re-import' => 'Re-import',
    'Re-import and overwrite mapped fields' => 'Re-import and overwrite mapped fields',
    'Re-import {title}: mapped fields will be overwritten.' => 'Re-import {title}: mapped fields will be overwritten.',
    'Resolving' => 'Resolving',
    'Retry' => 'Retry',
    'Retry import' => 'Retry import',
    'Retry importing {title}' => 'Retry importing {title}',
    'Retry resolving {title}' => 'Retry resolving {title}',
    'Retrying movie review now.' => 'Retrying movie review now.',
    'Return to the pasted list? Your match choices and review progress will be cleared.'
        => 'Return to the pasted list? Your match choices and review progress will be cleared.',
    'Show all movies' => 'Show all movies',
    'Show movies needing attention' => 'Show movies needing attention',
    'Show {count, plural, =1{# more match} other{# more matches}}'
        => 'Show {count, plural, =1{# more match} other{# more matches}}',
    'Status' => 'Status',
    'Still processing' => 'Still processing',
    'TMDB asked Movie Importer to slow down. Retrying in {seconds} seconds.'
        => 'TMDB asked Movie Importer to slow down. Retrying in {seconds} seconds.',
    'TMDB asked Movie Importer to slow down. Movie review is paused briefly.'
        => 'TMDB asked Movie Importer to slow down. Movie review is paused briefly.',
    'TMDB match' => 'TMDB match',
    'Unable to resolve this movie. Please try again.' => 'Unable to resolve this movie. Please try again.',
    'Untitled' => 'Untitled',
    '{queued} queued, {failed} could not be queued.' => '{queued} queued, {failed} could not be queued.',
    '{ready, plural, =1{# ready} other{# ready}}, {needsMatch, plural, =1{# needs a match} other{# need a match}}, {invalid, plural, =1{# invalid} other{# invalid}}.'
        => '{ready, plural, =1{# ready} other{# ready}}, {needsMatch, plural, =1{# needs a match} other{# need a match}}, {invalid, plural, =1{# invalid} other{# invalid}}.',
    '{title}: {state}' => '{title}: {state}',
    '{count} of {limit} movies' => '{count} of {limit} movies',
    '{count, plural, =1{# re-import will overwrite mapped fields in the existing entry.} other{# re-imports will overwrite mapped fields in existing entries.}}'
        => '{count, plural, =1{# re-import will overwrite mapped fields in the existing entry.} other{# re-imports will overwrite mapped fields in existing entries.}}',
    '{total} total: {ready} ready, {needsReview, plural, =1{# needs review} other{# need review}}, {excluded} excluded, {resolving} resolving, {failed} failed.'
        => '{total} total: {ready} ready, {needsReview, plural, =1{# needs review} other{# need review}}, {excluded} excluded, {resolving} resolving, {failed} failed.',

    // Scalar option groups (MappingOptionsBuilder::SCALAR_GROUPS) and the
    // destination/API warnings added by the 2026-08-18 critique fixes.
    'Text' => 'Text',
    'Numbers' => 'Numbers',
    'Dates' => 'Dates',
    'Links and IDs' => 'Links and IDs',
    'Other' => 'Other',
    'Save to choose a headshot field on this entry type.' => 'Save to choose a headshot field on this entry type.',
    'Save to load this entry type’s fields.' => 'Save to load this entry type’s fields.',
    'Genres were not imported: no genre section or entry type is configured in Movie Importer’s settings.'
        => 'Genres were not imported: no genre section or entry type is configured in Movie Importer’s settings.',
    'Cast and crew were not imported: no people section or entry type is configured in Movie Importer’s settings.'
        => 'Cast and crew were not imported: no people section or entry type is configured in Movie Importer’s settings.',
    'The “{field}” field is mapped to genres, but no Genre section is set — nothing will be imported into it. Choose one under Related entry destinations.'
        => 'The “{field}” field is mapped to genres, but no Genre section is set — nothing will be imported into it. Choose one under Related entry destinations.',
    'The “{field}” field is mapped to a credit role, but no People section is set — nothing will be imported into it. Choose one under Related entry destinations.'
        => 'The “{field}” field is mapped to a credit role, but no People section is set — nothing will be imported into it. Choose one under Related entry destinations.',
    'The “{field}” field is mapped to genres, but no Genre entry type is set — nothing will be imported into it. Choose one under Related entry destinations.'
        => 'The “{field}” field is mapped to genres, but no Genre entry type is set — nothing will be imported into it. Choose one under Related entry destinations.',
    'The “{field}” field is mapped to a credit role, but no Person entry type is set — nothing will be imported into it. Choose one under Related entry destinations.'
        => 'The “{field}” field is mapped to a credit role, but no Person entry type is set — nothing will be imported into it. Choose one under Related entry destinations.',
    'Couldn’t reach TMDB with this key, so the image sizes below are defaults rather than TMDB’s own list. Check that the environment variable is set in this environment. ({error})'
        => 'Couldn’t reach TMDB with this key, so the image sizes below are defaults rather than TMDB’s own list. Check that the environment variable is set in this environment. ({error})',
    'Fields that can’t receive TMDB values' => 'Fields that can’t receive TMDB values',
    'Genre and people destinations' => 'Genre and people destinations',
    'Genre and people destinations — not needed until a field is mapped to a relation'
        => 'Genre and people destinations — not needed until a field is mapped to a relation',
    '{count, plural, =1{# field that can’t receive TMDB values} other{# fields that can’t receive TMDB values}}'
        => '{count, plural, =1{# field that can’t receive TMDB values} other{# fields that can’t receive TMDB values}}',
];
