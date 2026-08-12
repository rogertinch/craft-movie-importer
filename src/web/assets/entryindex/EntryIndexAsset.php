<?php

namespace tinch\movieimporter\web\assets\entryindex;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use craft\web\View;
use tinch\movieimporter\web\assets\search\SearchAsset;

/**
 * The entries-index entry point: the toolbar button and the slideout it opens.
 *
 * Separate from SearchAsset rather than folded into it, because the two have
 * different audiences. SearchAsset is the search itself and is registered by
 * both mounts; this is only ever wanted on an entries index. Depending on
 * SearchAsset is what makes "one module, two mounts" true — the slideout boots
 * the same script the nav page runs, via Craft.MovieImporter.boot(scope).
 *
 * Layout follows Craft's own bundles (see craft\web\assets\updates): sources in
 * a dist/ subdirectory so publishing to cpresources never copies PHP alongside
 * them.
 */
class EntryIndexAsset extends AssetBundle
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
        SearchAsset::class,
    ];

    /**
     * @inheritdoc
     */
    public $css = [
        'entry-index.css',
    ];

    /**
     * @inheritdoc
     */
    public $js = [
        'entry-index.js',
    ];

    /**
     * Every string this bundle's script passes to Craft.t().
     *
     * Craft.t() falls back to the source string when nothing is registered, so
     * an omission here is invisible in English and untranslatable in every
     * other language. A test walks the script's t() calls and asserts each one
     * appears here, and that nothing here has stopped being used.
     *
     * @return string[]
     */
    public static function translations(): array
    {
        return [
            'New entry from TMDB',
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
