<?php

namespace tinch\movieimporter\web\assets\bulk;

use craft\web\assets\cp\CpAsset;
use tinch\movieimporter\web\assets\TranslatedAssetBundle;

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
            'Action',
            'Already imported',
            'Choose match',
            'Duplicate',
            'Duplicate of pasted line {line}.',
            'Edit entry',
            'Edit entry for {title}',
            'Edit pasted list',
            'Import {count, plural, =1{# ready movie} other{# ready movies}}',
            'Invalid',
            'No matches were found.',
            'No TMDB movie was found for this ID.',
            'Pasted line',
            'Ready',
            'Re-import',
            'Re-import {title}: mapped fields will be overwritten.',
            'Resolving',
            'Retry',
            'Retry resolving {title}',
            'Review movies',
            'Status',
            'TMDB asked Movie Importer to slow down. Retrying in {seconds} seconds.',
            'TMDB match',
            'Unable to resolve this movie. Please try again.',
            'Untitled',
            '{ready, plural, =1{# ready} other{# ready}}, {needsMatch, plural, =1{# needs a match} other{# need a match}}, {invalid, plural, =1{# invalid} other{# invalid}}.',
        ];
    }
}
