<?php

// Ensure Yii is defined for model validation (no Application instantiation needed).
// The Integration suite boots a real Craft, which loads Craft's own bundled
// Yii.php — loading this plugin-vendored one too would fatal with "Cannot
// redeclare class Yii", so skip it there and let Craft provide Yii.
$runningIntegration = false;
foreach ($_SERVER['argv'] ?? [] as $arg) {
    if (str_contains($arg, 'phpunit.integration.xml')) {
        $runningIntegration = true;
        break;
    }
}
if (!$runningIntegration && !class_exists(\Yii::class)) {
    require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
}

uses()->in('Unit');

// Integration suite only: bind the Craft-bootstrapping base class to tests in
// Integration/. Inert during a Unit run — no Integration files are loaded, so
// this never boots Craft (see phpunit.xml vs phpunit.integration.xml).
uses(\tinch\movieimporter\tests\Integration\Support\CraftTestCase::class)->in('Integration');

dataset('invalid movie IDs', [[true], [550.0], [550.2], ['550x'], ['550e1'], ['0550'], ['550 '], ['2147483648'], ['-1'], [[550]]]);
