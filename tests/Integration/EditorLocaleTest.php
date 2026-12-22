<?php

use craft\i18n\Translation;
use tinch\movieimporter\jobs\ImportMovieJob;
use tinch\movieimporter\models\ImportState;
use tinch\movieimporter\records\ImportAttempt;
use yii\i18n\PhpMessageSource;

function localeParse(string $input): array
{
    $controller = new \tinch\movieimporter\controllers\BulkController('bulk', \tinch\movieimporter\Plugin::$plugin);
    $controller->request = new \tinch\movieimporter\tests\Integration\Support\FakeRequest(bodyParams: ['input' => $input]);
    $controller->response = new craft\web\Response();
    return $controller->actionParse()->data;
}

beforeEach(function () {
    $this->configureDestination();
    $this->previousLocale = Craft::$app->language;
    $this->previousSources = Craft::$app->getI18n()->translations;
    Craft::$app->getI18n()->translations['movie-importer'] = new PhpMessageSource([
        'basePath' => dirname(__DIR__) . '/fixtures/translations',
    ]);
    Craft::$app->language = 'ar';
});

afterEach(function () {
    Craft::$app->language = $this->previousLocale;
    Craft::$app->getI18n()->translations = $this->previousSources;
});

it('localizes invalid lines without changing numeric titles or machine reasons', function () {
    $rows = localeParse("0\ntitle: 1917")['rows'];
    expect($rows[0])->toMatchArray(['error' => 'معرّف غير صالح', 'reason' => 'invalid-id'])
        ->and($rows[1]['title'])->toBe('1917')
        ->and(localeParse(implode("\n", range(1, 51)))['message'])->toBe('الحد الأقصى 50');
});

it('defers queue title translation until the editor views the job', function () {
    Craft::$app->language = 'en-US';
    $title = str_repeat('فيلم 1917 ', 12) . 'Movie';
    $first = (new ImportMovieJob(['movieTitle' => $title, 'tmdbId' => 123]))->getDescription();
    $second = (new ImportMovieJob(['tmdbId' => 123]))->getDescription();
    Craft::$app->language = 'ar';
    expect(Translation::translate($first))->toBe("استيراد $title")
        ->and(Translation::translate($second))->toBe('استيراد رقم 123');
});

it('localizes the stored retry delay and conflict status at read time', function () {
    $attempt = new ImportAttempt();
    $attempt->state = ImportState::FAILED;
    $attempt->reason = 'throttled:120';
    $attempt->dateUpdated = new DateTimeImmutable();
    expect($attempt->outcome()['error'])->toStartWith('انتظر ');
    $attempt->reason = 'conflict';
    expect($attempt->outcome()['error'])->toBe('راجع الفيلم');
});

it('translates retry labels, plural counts and roles while preserving TMDB keys', function () {
    $bulk = \tinch\movieimporter\web\assets\bulk\BulkAsset::translations();
    $search = \tinch\movieimporter\web\assets\search\SearchAsset::translations();
    $count = 'Import {count, plural, =1{# ready movie} other{# ready movies}}';
    expect($bulk)->toContain('Retry import', 'Saved with warnings', $count)
        ->and($search)->toContain('Retry import', 'Saved with warnings')
        ->and(Craft::t('movie-importer', 'Retry import'))->toBe('إعادة الاستيراد')
        ->and(Craft::t('movie-importer', $count, ['count' => 1]))->toBe('فيلم واحد')
        ->and(Craft::t('movie-importer', $count, ['count' => 4]))->toBe('أفلام جاهزة');
    $options = (new \tinch\movieimporter\services\MappingOptionsBuilder())->optionsForField(new craft\fields\Entries());
    expect(array_column($options, 'label', 'value')['job:Director'])->toBe('مخرج');
});

it('translates partial outcomes when read and tolerates old or damaged warning details', function () {
    $attempt = new ImportAttempt();
    $attempt->state = ImportState::IMPORTED;
    $attempt->reason = 'warnings';
    foreach ([null, '{', '{"unknown":["SECRET"]}'] as $details) {
        $attempt->warningDetails = $details;
        expect($attempt->outcome())->toBe(['state' => 'imported', 'reason' => 'warnings']);
    }
    $attempt->warningDetails = '{"people":["<i>Cast</i>"],"unknown":["SECRET"]}';
    $summary = $attempt->outcome();
    expect($summary['warningCodes'])->toBe(['people'])
        ->and($summary['warningSummary'])->toContain('راجع روابط الأشخاص', "\u{2068}Cast\u{2069}")
        ->not->toContain('SECRET', '<i>');
});

it('bounds and deduplicates field labels and discards unknown warning groups', function () {
    $warnings = new \tinch\movieimporter\services\ImportWarnings();
    $warnings->add('unknown');
    foreach (['One', 'One', 'Two', str_repeat('م', 100), 'Four'] as $name) {
        $warnings->add('fields', new craft\fields\PlainText(['name' => $name]));
    }
    expect(json_decode($warnings->encode(), true))->toBe(['fields' => ['One', 'Two', str_repeat('م', 64)]]);
});
