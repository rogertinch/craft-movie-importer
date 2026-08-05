<?php

// Bootstrap Yii for model validation
if (!class_exists(\Yii::class)) {
    require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
}

if (!\Yii::$app) {
    new \yii\console\Application([
        'id' => 'test-app',
        'basePath' => dirname(__FILE__) . '/..',
        'components' => [],
    ]);
}

uses()->in('Unit');
