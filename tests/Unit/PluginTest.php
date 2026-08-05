<?php

use tinch\movieimporter\Plugin;

it('declares the expected plugin handle in composer extra', function () {
    $composer = json_decode(file_get_contents(__DIR__ . '/../../composer.json'), true);

    expect($composer['extra']['handle'])->toBe('movie-importer');
    expect($composer['extra']['class'])->toBe(Plugin::class);
});
