<?php

namespace tinch\movieimporter;

use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use tinch\movieimporter\models\Settings;

class Plugin extends BasePlugin
{
    public static Plugin $plugin;

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSettings = true;

    public function init(): void
    {
        parent::init();
        self::$plugin = $this;
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }
}
