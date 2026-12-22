<?php

namespace tinch\movieimporter\web\assets\search;

use tinch\movieimporter\web\assets\TranslatedAssetBundle;
use tinch\movieimporter\web\assets\importtracker\ImportTrackerAsset;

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
class SearchAsset extends TranslatedAssetBundle
{
    /**
     * @inheritdoc
     */
    public $sourcePath = __DIR__ . '/dist';

    /**
     * @inheritdoc
     */
    public $depends = [
        ImportTrackerAsset::class,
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
            'Re-import replaces the title and mapped values. Changes to live movies can appear immediately.',
            'This linked entry is unavailable for re-import.',
            'Saved with warnings',
            'Review the entry and ask an administrator to check the logs.',
            '{state}. {detail}',
            'Completion is unconfirmed. Check again before resubmitting.',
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
            'Nothing imported',
            'Re-import',
            'Re-import {title}',
            'Retry import',
            'Retry importing {title}',
            'Searching…',
            'Something went wrong. Please check your connection and try again.',
            'Completion unconfirmed',
            'Try again',
            'Type at least two characters to search.',
            'Untitled',
            'Top {count, number} {count, plural, =1{match} other{matches}} for “{query}”.',
            '{title} is already imported.',
            '{title} — importing',
            '{title}: {state}',
        ];
    }
}
