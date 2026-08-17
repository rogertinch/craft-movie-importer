<?php

return [
    'New entry from TMDB' => 'New entry from TMDB',
    'TMDB API key' => 'TMDB API key',
    'Destination section' => 'Destination section',
    'Entry type' => 'Entry type',
    'Field mapping' => 'Field mapping',
    'Each row below is one of your fields — choose which TMDB value fills it. A mapped field is refreshed from TMDB on every import, overwriting what is there; a field left on “—” is never touched.'
        => 'Each row below is one of your fields — choose which TMDB value fills it. A mapped field is refreshed from TMDB on every import, overwriting what is there; a field left on “—” is never touched.',
    'Select a section to configure field mapping.' => 'Select a section to configure field mapping.',
    'Select an entry type to configure field mapping.' => 'Select an entry type to configure field mapping.',
    'The saved entry type no longer exists in this section. Choose an entry type above to configure field mapping.'
        => 'The saved entry type no longer exists in this section. Choose an entry type above to configure field mapping.',
    'Use an environment variable reference such as {example}.' => 'Use an environment variable reference such as {example}.',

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

    // ---------------------------------------------------------------------
    // Image mapping
    // ---------------------------------------------------------------------
    'Each row below is one of your Assets fields — choose which image it receives. Each image downloads once into that field’s own upload location and is reused on re-import.'
        => 'Each row below is one of your Assets fields — choose which image it receives. Each image downloads once into that field’s own upload location and is reused on re-import.',

    // ---------------------------------------------------------------------
    // Genre mapping. The one region whose rows run TMDB -> your field rather
    // than your field -> TMDB, hence the instructions calling out the
    // direction explicitly.
    // ---------------------------------------------------------------------
    'Which of your Entries fields holds the relation' => 'Which of your Entries fields holds the relation',

    // Labels for MovieDetail::mappablePaths(), translated in settings.twig because
    // MovieDetail is Craft-free and can't call Craft::t() itself. MovieDetailTest
    // asserts every advertised label has an entry here.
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

    // ---------------------------------------------------------------------
    // People mapping
    // ---------------------------------------------------------------------
    'People mapping' => 'People mapping',
    'Each row below is one of your Entries fields — choose which credits it receives. People are found-or-created in the section below, one role per field, so a cast field and a director field are two separate mappings. Roles you don’t configure are simply skipped.'
        => 'Each row below is one of your Entries fields — choose which credits it receives. People are found-or-created in the section below, one role per field, so a cast field and a director field are two separate mappings. Roles you don’t configure are simply skipped.',
    'A person is matched by their TMDB person id, never by name. An entry this plugin has not imported is never adopted, so if someone with the same name already exists a second entry is created rather than reusing it — two different people really can share a name, and a wrong match would quietly follow that person onto every film imported afterwards.'
        => 'A person is matched by their TMDB person id, never by name. An entry this plugin has not imported is never adopted, so if someone with the same name already exists a second entry is created rather than reusing it — two different people really can share a name, and a wrong match would quietly follow that person onto every film imported afterwards.',
    'People section' => 'People section',
    'Person entry type' => 'Person entry type',
    'This entry type has no Entries fields. Add one to relate cast or crew.'
        => 'This entry type has no Entries fields. Add one to relate cast or crew.',
    'The “{field}” field can’t relate entries from the “{section}” section, so people credited to it won’t be saved on import. Add that section to the field’s sources, or choose a different field or section.'
        => 'The “{field}” field can’t relate entries from the “{section}” section, so people credited to it won’t be saved on import. Add that section to the field’s sources, or choose a different field or section.',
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
];
