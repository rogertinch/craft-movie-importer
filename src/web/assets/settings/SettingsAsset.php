<?php

namespace tinch\movieimporter\web\assets\settings;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

final class SettingsAsset extends AssetBundle
{
    public $sourcePath = __DIR__ . '/dist';
    public $depends = [CpAsset::class];
    public $js = ['settings.js'];
}
