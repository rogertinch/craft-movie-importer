<?php

use craft\base\PluginInterface;
use tinch\movieimporter\Plugin;

function composerConfig(): array
{
    return json_decode(file_get_contents(__DIR__ . '/../../composer.json'), true);
}

it('declares the expected plugin handle in composer extra', function () {
    expect(composerConfig()['extra']['handle'])->toBe('movie-importer');
});

it('resolves composer extra.class to a real, loadable plugin class', function () {
    $class = composerConfig()['extra']['class'];

    // Plugin::class is a compile-time string baked in by the `use` import
    // above — it resolves to "tinch\movieimporter\Plugin" even if
    // src/Plugin.php were deleted, so comparing against it alone proves
    // nothing about the file actually existing. class_exists() forces
    // autoloading, which is the assertion that actually matters: the class
    // composer.json's extra.class names can really be loaded.
    expect(class_exists($class))->toBeTrue();
    expect($class)->toBe(Plugin::class);
    expect(is_subclass_of($class, PluginInterface::class))->toBeTrue();
});

it('keeps schemaVersion in sync with composer extra.schemaVersion', function () {
    // Plugin's constructor talks to Craft::$app (translation category setup),
    // so it can't be instantiated under Pest without a bootstrapped Craft
    // application. Reading the typed property's declared default via
    // reflection verifies the same value without instantiating.
    $default = (new ReflectionProperty(Plugin::class, 'schemaVersion'))->getDefaultValue();

    expect($default)->toBe(composerConfig()['extra']['schemaVersion']);
});
