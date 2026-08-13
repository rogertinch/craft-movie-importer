<?php

namespace tinch\movieimporter\web\assets\search;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use craft\web\View;

/**
 * The CP search UI's behaviour and styles.
 *
 * These lived in a {% js %}/{% css %} block inside _search-modal.twig, which
 * made them a *rendering* of a template rather than a file: unlintable,
 * unrunnable by either test suite, and impossible to share with a second mount
 * point. Moving them here is what lets the entries-index slideout reuse the
 * same module instead of forking it.
 *
 * Layout follows Craft's own bundles (see craft\web\assets\updates): sources in
 * a dist/ subdirectory so publishing to cpresources never copies PHP alongside
 * them.
 */
class SearchAsset extends AssetBundle
{
    /**
     * @inheritdoc
     */
    public $sourcePath = __DIR__ . '/dist';

    /**
     * @inheritdoc
     */
    public $depends = [
        CpAsset::class,
    ];

    /**
     * @inheritdoc
     */
    public $css = [
        'search.css',
    ];

    /**
     * @inheritdoc
     */
    public $js = [
        'search.js',
    ];

    /**
     * Every string the script passes to Craft.t().
     *
     * Craft.t() falls back to the source string when nothing is registered, so
     * an omission here is invisible in English and untranslatable in every
     * other language — which is precisely how the inline block shipped. The
     * list is public because a test walks the script's t() calls and asserts
     * each one appears here; keeping the two in sync by hand is exactly the
     * kind of drift that survives review.
     *
     * @return string[]
     */
    public static function translations(): array
    {
        return [
            'Check again',
            'Check again for {title}',
            'Checking…',
            'Edit entry',
            'Edit entry for {title}',
            'Import',
            'Import {title}',
            'Import failed',
            'Imported',
            'Importing {title}…',
            'Importing…',
            'No matches for “{query}”.',
            'No queue runner has picked this up yet.',
            'Nothing imported',
            'Re-import',
            'Re-import {title}: mapped fields are overwritten with the latest TMDB values. Fields you have not mapped are left alone.',
            'Retry import',
            'Retry importing {title}',
            'Searching…',
            'Something went wrong. Please check your connection and try again.',
            'Still queued',
            'Try again',
            'Type at least two characters to search.',
            'Untitled',
            'Top {count, number} {count, plural, =1{match} other{matches}} for “{query}”.',
            '{title} is already imported.',
            '{title} — importing',
            '{title}: {state}',
        ];
    }

    /**
     * @inheritdoc
     */
    public function registerAssetFiles($view): void
    {
        parent::registerAssetFiles($view);

        if ($view instanceof View) {
            $view->registerTranslations('movie-importer', static::translations());
        }
    }
}
