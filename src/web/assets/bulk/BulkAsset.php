<?php

namespace tinch\movieimporter\web\assets\bulk;

use craft\web\assets\cp\CpAsset;
use tinch\movieimporter\web\assets\TranslatedAssetBundle;
use tinch\movieimporter\web\assets\importtracker\ImportTrackerAsset;

/**
 * The bulk import control-panel review UI's styles and scripts.
 */
class BulkAsset extends TranslatedAssetBundle
{
    /** @inheritdoc */
    public $sourcePath = __DIR__ . '/dist';

    /** @inheritdoc */
    public $depends = [
        CpAsset::class,
        ImportTrackerAsset::class,
    ];

    /** @inheritdoc */
    public $css = [
        'bulk-import.css',
    ];

    /** @inheritdoc */
    public $js = [
        'bulk-model.js',
        'bulk-import.js',
    ];

    /** @return string[] */
    public static function translations(): array
    {
        return [
            '{count} no longer found on TMDB.',
            '{count} unconfirmed.',
            '{count} imported.',
            '{count} saved with warnings.',
            '{count} queued or importing.',
            '{count} submitting.',
            'This linked entry is unavailable for re-import.',
            'Saved with warnings',
            'Review the entry and ask an administrator to check the logs.',
            '{state}. {detail}',
            'Action',
            '{count, plural, =1{# movie was queued. You can leave this page while Craft processes it.} other{All # movies were queued. You can leave this page while Craft processes them.}}',
            'Already imported',
            'Check status',
            'Check status for {title}',
            'Checking…',
            'Choose match',
            'Duplicate',
            'Duplicate of pasted line {line}.',
            'Edit entry',
            'Edit entry for {title}',
            'Edit pasted list',
            'Import {count, plural, =1{# ready movie} other{# ready movies}}',
            'Import failed',
            'Imported',
            'Invalid',
            'Movie Importer could not queue this movie. Please try again.',
            'Movie Importer received an invalid response. Please try again.',
            'No matches were found.',
            'No TMDB movie was found for this ID.',
            'Nothing imported',
            'Paste no more than 50 movies at a time.',
            'Pasted line',
            'Queued/importing',
            'Queueing',
            'Queueing {count, plural, =1{# movie} other{# movies}}—keep this page open.',
            'Ready',
            'Re-import and overwrite the title and mapped values',
            'Re-import {title} and overwrite its title and mapped values',
            'Resolving',
            'Retry',
            'Retry import',
            'Retry importing {title}',
            'Retry resolving {title}',
            'Retrying movie review now.',
            'Review movies',
            'Return to the pasted list? Your match choices and review progress will be cleared.',
            'Show all movies',
            'Show movies needing attention',
            'Show {count, plural, =1{# more match} other{# more matches}}',
            'Status',
            'Completion unconfirmed',
            'TMDB asked Movie Importer to slow down. Retrying in {seconds} seconds.',
            'TMDB asked Movie Importer to slow down. Movie review is paused briefly.',
            'TMDB match',
            'Unable to resolve this movie. Please try again.',
            'Untitled',
            '{queued} queued, {failed} could not be queued.',
            '{title}: {state}',
            '{count} of {limit} movies',
            '{count, plural, =1{# re-import will update an existing entry.} other{# re-imports will update existing entries.}} Changes to live movies can appear immediately.',
            '{total} total: {ready} ready, {needsReview, plural, =1{# needs review} other{# need review}}, {excluded} excluded, {resolving} resolving, {failed} failed.',
        ];
    }
}
