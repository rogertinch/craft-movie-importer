<?php

use tinch\movieimporter\jobs\ImportMovieJob;

it('accepts a tmdb id and title', function () {
    $job = new ImportMovieJob(['tmdbId' => 550, 'movieTitle' => 'Fight Club']);

    expect($job->tmdbId)->toBe(550);
    expect($job->movieTitle)->toBe('Fight Club');
});
