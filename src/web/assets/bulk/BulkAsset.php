<?php

namespace tinch\movieimporter\web\assets\bulk;

use craft\web\assets\cp\CpAsset;
use tinch\movieimporter\web\assets\TranslatedAssetBundle;

/**
 * The bulk import control-panel shell's styles and boot-only script.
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

    /**
     * This first bundle does not present client-rendered messages yet.
     *
     * @return string[]
     */
    public static function translations(): array
    {
        return [];
    }
}
