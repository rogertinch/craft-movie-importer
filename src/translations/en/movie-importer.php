<?php

return [
    'New entry from TMDB' => 'New entry from TMDB',
    'TMDB API key' => 'TMDB API key',
    'Destination section' => 'Destination section',
    'Entry type' => 'Entry type',
    'Field mapping' => 'Field mapping',
    'Select a section to configure field mapping.' => 'Select a section to configure field mapping.',
    'Select an entry type to configure field mapping.' => 'Select an entry type to configure field mapping.',
    'The saved entry type no longer exists in this section. Choose an entry type above to configure field mapping.'
        => 'The saved entry type no longer exists in this section. Choose an entry type above to configure field mapping.',
    'Use an environment variable reference such as {example}.' => 'Use an environment variable reference such as {example}.',
    'This product uses the TMDB API but is not endorsed or certified by TMDB.'
        => 'This product uses the TMDB API but is not endorsed or certified by TMDB.',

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
];
