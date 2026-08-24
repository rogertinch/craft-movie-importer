<?php

namespace tinch\movieimporter\web\assets\importtracker;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

/**
 * Shared import submission, polling, and announcement behaviour.
 */
class ImportTrackerAsset extends AssetBundle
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
    public $js = [
        'import-tracker.js',
    ];
}
