<?php

namespace tinch\movieimporter\web\assets;

use craft\web\AssetBundle;
use craft\web\View;

/**
 * An asset bundle that registers its own Craft.t() strings.
 *
 * Both of this plugin's bundles ship a script calling Craft.t(), and Craft.t()
 * silently falls back to the source string when nothing is registered — so a
 * missing registration is invisible in English and untranslatable everywhere
 * else, which is exactly how the pre-extraction inline block shipped. Declaring
 * translations() abstract makes the registration structural rather than
 * something each bundle has to remember to override.
 *
 * The list stays public on each subclass because a test walks the script's t()
 * calls and asserts every one appears in it.
 */
abstract class TranslatedAssetBundle extends AssetBundle
{
    /**
     * Every string this bundle's script passes to Craft.t().
     *
     * @return string[]
     */
    abstract public static function translations(): array;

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
