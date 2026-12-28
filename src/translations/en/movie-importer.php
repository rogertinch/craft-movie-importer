<?php

return [
    'Cancel' => 'Cancel',
    'Checking for changes…' => 'Checking for changes…',
    'Empty' => 'Empty',
    'From TMDB' => 'From TMDB',
    'In Craft' => 'In Craft',
    'No mapped text or numbers are available to update.' => 'No mapped text or numbers are available to update.',
    'Only the text and number fields you select will change. The entry title, Craft Date fields, artwork and relationships stay as they are.' => 'Only the text and number fields you select will change. The entry title, Craft Date fields, artwork and relationships stay as they are.',
    'Review changes' => 'Review changes',
    'Review changes for {title}' => 'Review changes for {title}',
    'Review changes to {title}' => 'Review changes to {title}',
    'Search again' => 'Search again',
    'Selected fields updated' => 'Selected fields updated',
    'Unavailable' => 'Unavailable',
    'Unknown edit history. Select only values you want to replace. Published changes may appear immediately.' => 'Unknown edit history. Select only values you want to replace. Published changes may appear immediately.',
    'Update selected fields ({count})' => 'Update selected fields ({count})',
    'Updating selected fields…' => 'Updating selected fields…',
    'This review is unavailable or has changed. Search again and review the fields.' => 'This review is unavailable or has changed. Search again and review the fields.',
    'Import settings changed. Reload the page and review the import rules before continuing.' => 'Import settings changed. Reload the page and review the import rules before continuing.',
    'Saving this entry would move existing artwork. Ask an administrator to review restricted upload folders.' => 'Saving this entry would move existing artwork. Ask an administrator to review restricted upload folders.',
    '{count, plural, =1{# re-import will update an existing entry.} other{# re-imports will update existing entries.}} Changes to live movies can appear immediately.' => '{count, plural, =1{# re-import will update an existing entry.} other{# re-imports will update existing entries.}} Changes to live movies can appear immediately.',
    'Re-import and overwrite the title and mapped values' => 'Re-import and overwrite the title and mapped values',
    'Re-import {title} and overwrite its title and mapped values' => 'Re-import {title} and overwrite its title and mapped values',
    'Re-import replaces the title and mapped values. Changes to live movies can appear immediately.' => 'Re-import replaces the title and mapped values. Changes to live movies can appear immediately.',
    'Re-import {title}' => 'Re-import {title}',
    'Re-import replaces the title and mapped values in place, including on live entries. Missing values are skipped. Genres and credits are added. Existing linked files are reused.' => 'Re-import replaces the title and mapped values in place, including on live entries. Missing values are skipped. Genres and credits are added. Existing linked files are reused.',
    'New movies start disabled. Any new people and genres start enabled. Mapped photos can replace manual headshots.' => 'New movies start disabled. Any new people and genres start enabled. Mapped photos can replace manual headshots.',
    'Choose an Assets field on the person entry type. Importing a credit can replace a manually selected headshot, even on an existing person. Leave on “—” to keep manual photos.' => 'Choose an Assets field on the person entry type. Importing a credit can replace a manually selected headshot, even on an existing person. Leave on “—” to keep manual photos.',
    'Choose a TMDB value for each field you want to update. Re-import updates the existing entry, including its title and mapped values. Missing values are skipped. Existing linked files are reused. You can change this under Artwork on re-import. Genres and credits are added without removing manual relations. Leave a field on “—” to keep it untouched.' => 'Choose a TMDB value for each field you want to update. Re-import updates the existing entry, including its title and mapped values. Missing values are skipped. Existing linked files are reused. You can change this under Artwork on re-import. Genres and credits are added without removing manual relations. Leave a field on “—” to keep it untouched.',
    '{count} no longer found on TMDB.' => '{count} no longer found on TMDB.',
    '{count} unconfirmed.' => '{count} unconfirmed.',
    '{count} imported.' => '{count} imported.',
    '{count} queued or importing.' => '{count} queued or importing.',
    '{count} submitting.' => '{count} submitting.',
    'Image sizes do not verify your API key. They may be cached for a day. After saving, search for a movie to test the connection.' => 'Image sizes do not verify your API key. They may be cached for a day. After saving, search for a movie to test the connection.',
    'Using default image sizes.' => 'Using default image sizes.',
    'The TMDB API key is missing in this environment. Check the environment variable.' => 'The TMDB API key is missing in this environment. Check the environment variable.',
    'Settings in config/movie-importer.php take precedence here. Change these in the file to update this environment.' => 'Settings in config/movie-importer.php take precedence here. Change these in the file to update this environment.',
    'Submission could not be confirmed. Check recent imports before retrying.' => 'Submission could not be confirmed. Check recent imports before retrying.',
    'The movie could not be queued.' => 'The movie could not be queued.',
    'The entry has changed. Search again before re-importing.' => 'The entry has changed. Search again before re-importing.',
    'The original entry is unavailable. Search again before importing.' => 'The original entry is unavailable. Search again before importing.',
    'This movie is already imported. Select re-import to overwrite it.' => 'This movie is already imported. Select re-import to overwrite it.',
    'This destination is unavailable or you cannot save this entry.' => 'This destination is unavailable or you cannot save this entry.',
    'The movie title must be text.' => 'The movie title must be text.',
    'Entry validation failed. Check the field mappings.' => 'Entry validation failed. Check the field mappings.',
    'The movie could not be saved. Check the import logs.' => 'The movie could not be saved. Check the import logs.',
    'A four-digit release year is required.' => 'A four-digit release year is required.',
    'Enter a movie title of up to 150 characters.' => 'Enter a movie title of up to 150 characters.',
    'Paste no more than 10,000 characters at a time.' => 'Paste no more than 10,000 characters at a time.',
    'A valid TMDB ID is required.' => 'A valid TMDB ID is required.',
    'Pasted movies must be text.' => 'Pasted movies must be text.',
    'TMDB is unavailable or returned an invalid response. Please try again.' => 'TMDB is unavailable or returned an invalid response. Please try again.',
    'TMDB has no record for this movie ID.' => 'TMDB has no record for this movie ID.',
    'TMDB is busy. Wait {seconds} seconds, then search again.'
        => 'TMDB is busy. Wait {seconds} seconds, then search again.',
    'Saving removes incompatible mappings for these fields. Existing entry values stay unchanged.' => 'Saving removes incompatible mappings for these fields. Existing entry values stay unchanged.',
    'Replace “{section}” with a Channel or Structure available on the primary site.' => 'Replace “{section}” with a Channel or Structure available on the primary site.',
    'Check the site, section and allowed entry types for “{field}” before importing.' => 'Check the site, section and allowed entry types for “{field}” before importing.',
    'Artwork on re-import' => 'Artwork on re-import',
    'Reuse linked files' => 'Reuse linked files',
    'Keep populated artwork fields' => 'Keep populated artwork fields',
    'Refresh changed artwork' => 'Refresh changed artwork',
    'Applies to movie images and headshots. Keep skips any populated field. Refresh downloads a new file when the path or requested size changes, and once for older links without source history. Reuse and Refresh can replace manual selections. Old files stay in Craft.' => 'Applies to movie images and headshots. Keep skips any populated field. Refresh downloads a new file when the path or requested size changes, and once for older links without source history. Reuse and Refresh can replace manual selections. Old files stay in Craft.',
    'New movies start disabled. Any new people and genres start enabled.' => 'New movies start disabled. Any new people and genres start enabled.',
    'Re-import replaces the title and mapped values in place, including on live entries. Missing values are skipped. Genres and credits are added.' => 'Re-import replaces the title and mapped values in place, including on live entries. Missing values are skipped. Genres and credits are added.',
    'Populated artwork fields and manual headshots are kept. Empty fields can use linked files.' => 'Populated artwork fields and manual headshots are kept. Empty fields can use linked files.',
    'Changed artwork and older linked files without source history download again. This can replace manual artwork and headshots. Older files stay in Craft.' => 'Changed artwork and older linked files without source history download again. This can replace manual artwork and headshots. Older files stay in Craft.',
    'TMDB IDs must be positive integers.' => 'TMDB IDs must be positive integers.',
    'Only themoviedb.org movie URLs are supported.' => 'Only themoviedb.org movie URLs are supported.',
    'TMDB URL must reference a movie.' => 'TMDB URL must reference a movie.',
    'Movie title cannot be empty.' => 'Movie title cannot be empty.',
    'Movie Importer has no destination section configured.' => 'Movie Importer has no destination section configured.',
    'You cannot import movies into this site.' => 'You cannot import movies into this site.',
    'A non-empty list of items is required.' => 'A non-empty list of items is required.',
    'Import queued.' => 'Import queued.',
    'This legacy import must be reviewed and queued again.' => 'This legacy import must be reviewed and queued again.',
    'Movie import {reference} failed. Review and resubmit.' => 'Movie import {reference} failed. Review and resubmit.',
    'Importing “{title}” from TMDB' => 'Importing “{title}” from TMDB',
    'Importing TMDB movie {id}' => 'Importing TMDB movie {id}',
    'Choose a movie section and entry type in Movie Importer settings.' => 'Choose a movie section and entry type in Movie Importer settings.',
    'The movie destination must be a Channel or Structure available on the primary site.' => 'The movie destination must be a Channel or Structure available on the primary site.',
    'The movie entry type is missing or no longer belongs to this section.' => 'The movie entry type is missing or no longer belongs to this section.',
    'Credits will be skipped. Choose an available People section and entry type.' => 'Credits will be skipped. Choose an available People section and entry type.',
    'Genres will be skipped. Choose an available Genre section and entry type.' => 'Genres will be skipped. Choose an available Genre section and entry type.',
    'Review Movie Importer settings and the configuration for this environment.' => 'Review Movie Importer settings and the configuration for this environment.',
    'Ask an administrator to check Movie Importer settings for this environment.' => 'Ask an administrator to check Movie Importer settings for this environment.',
    'Settings are read-only here. Update configuration in the source environment and deploy it.' => 'Settings are read-only here. Update configuration in the source environment and deploy it.',
    'For a numeric movie title, use {example}. A number alone is a TMDB ID.' => 'For a numeric movie title, use {example}. A number alone is a TMDB ID.',
    'Save the people section and entry type first. Then choose a headshot field and save again.' => 'Save the people section and entry type first. Then choose a headshot field and save again.',
    'Ask an administrator to review skipped field mappings.' => 'Ask an administrator to review skipped field mappings.',
    'Check the artwork and upload settings before re-importing.' => 'Check the artwork and upload settings before re-importing.',
    'Review genre links and settings before re-importing.' => 'Review genre links and settings before re-importing.',
    'Review People links, permissions and settings before re-importing.' => 'Review People links, permissions and settings before re-importing.',
    'A separate person was created with the same name. Check the linked credits. Re-importing will not merge them.' => 'A separate person was created with the same name. Check the linked credits. Re-importing will not merge them.',
    'Review full fields before adding more entries. Existing selections were kept.' => 'Review full fields before adding more entries. Existing selections were kept.',
    'Ask an administrator to enable a title field or format.' => 'Ask an administrator to enable a title field or format.',
    'The upload folder needs an entry ID. Review the saved movie before re-importing to add the image.' => 'The upload folder needs an entry ID. Review the saved movie before re-importing to add the image.',
    'Saved with warnings' => 'Saved with warnings',
    'Review the entry and ask an administrator to check the logs.' => 'Review the entry and ask an administrator to check the logs.',
    'Affected fields: {fields}.' => 'Affected fields: {fields}.',
    '{state}. {detail}' => '{state}. {detail}',
    '{count} saved with warnings.' => '{count} saved with warnings.',
    'Importing movie from TMDB'
        => 'Importing movie from TMDB',
    'TMDB returned invalid movie details. Check the movie ID before submitting again.'
        => 'TMDB returned invalid movie details. Check the movie ID before submitting again.',
    'TMDB asked us to slow down. Try again later.' => 'TMDB asked us to slow down. Try again later.',
    'Ask an administrator to check the TMDB API key.' => 'Ask an administrator to check the TMDB API key.',
    'Genres will be skipped. Choose a genre section available on the primary site.' => 'Genres will be skipped. Choose a genre section available on the primary site.',
    'Credits will be skipped. Choose a people section available on the primary site.' => 'Credits will be skipped. Choose a people section available on the primary site.',
    'Your recent imports' => 'Your recent imports',
    'Latest result per movie from your last 50 submissions in the past seven days. Reload the page to check again.' => 'Latest result per movie from your last 50 submissions in the past seven days. Reload the page to check again.',
    'Movie' => 'Movie',
    'Submitted' => 'Submitted',
    'Awaiting completion' => 'Awaiting completion',
    'Completion unconfirmed' => 'Completion unconfirmed',
    'The primary site changed. Reload the page before importing.' => 'The primary site changed. Reload the page before importing.',
    'The worker stopped reporting. Check the entry before submitting a new import.' => 'The worker stopped reporting. Check the entry before submitting a new import.',
    'Import approval expired. Review the movie again.' => 'Import approval expired. Review the movie again.',
    'This linked entry is unavailable for re-import.' => 'This linked entry is unavailable for re-import.',
    'Completion is unconfirmed. Check again before resubmitting.' => 'Completion is unconfirmed. Check again before resubmitting.',
    'The entry, settings or permissions changed. Review the movie again.' => 'The entry, settings or permissions changed. Review the movie again.',
    'Credits' => 'Credits',
    'This product uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.' => 'This product uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.',
    'Imports go to {site}, the primary site.' => 'Imports go to {site}, the primary site.',
    'New Movie Import entry' => 'New Movie Import entry',
    'TMDB API key' => 'TMDB API key',
    'Set this to an environment variable such as $TMDB_API_KEY.' => 'Set this to an environment variable such as $TMDB_API_KEY.',
    'Destination section' => 'Destination section',
    'Entry type' => 'Entry type',
    'Save to load this entry type’s fields. The mapping below still describes the saved entry type, so it has been turned off until you save.'
        => 'Save to load this entry type’s fields. The mapping below still describes the saved entry type, so it has been turned off until you save.',
    'Import mapping' => 'Import mapping',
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
    '{count, plural, =1{# movie was queued. You can leave this page while Craft processes it.} other{All # movies were queued. You can leave this page while Craft processes them.}}'
        => '{count, plural, =1{# movie was queued. You can leave this page while Craft processes it.} other{All # movies were queued. You can leave this page while Craft processes them.}}',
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
    'Fields that can’t receive TMDB values' => 'Fields that can’t receive TMDB values',
    'Genre and people destinations' => 'Genre and people destinations',
    'Genre and people destinations — not needed until a field is mapped to a relation'
        => 'Genre and people destinations — not needed until a field is mapped to a relation',
    '{count, plural, =1{# field that can’t receive TMDB values} other{# fields that can’t receive TMDB values}}'
        => '{count, plural, =1{# field that can’t receive TMDB values} other{# fields that can’t receive TMDB values}}',
];
