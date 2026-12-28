<?php

use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\CmsEdition;
use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\ImportAttempt;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;

// A real local CP and database queue. Only the TMDB HTTP transport is fake.
if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
    exit(1);
}
require __DIR__ . '/fixture.php';
$web = PHP_SAPI === 'cli-server';
if (!$web) {
    $_SERVER['SCRIPT_FILENAME'] = $base . '/craft';
}
$loader = require $base . '/vendor/autoload.php';
// Allow the same CP exercise to run against a copied distribution without autoload-dev.
$loader->addPsr4('tinch\\movieimporter\\tests\\', dirname(__DIR__));
$app = require $base . '/vendor/craftcms/cms/bootstrap/' . ($web ? 'web' : 'console') . '.php';
assertFixtureDatabase($app->getDb());
$app->setEdition(CmsEdition::Pro);
if (!$web && ($argv[1] ?? '') === 'prepare') {
    foreach (['.mi-refresh', '.mi-winter'] as $flag) {
        if (is_file("$base/$flag")) {
            unlink("$base/$flag");
        }
    }
    Seeder::run();
    $section = $app->getEntries()->getSectionById(Seeder::moviesSectionId());
    foreach (['editor', 'viewer'] as $name) {
        $user = User::find()->username($name)->one() ?? new User([
            'username' => $name,
            'email' => "$name@example.test",
            'active' => true,
            'newPassword' => file_get_contents($base . '/.mi-password'),
        ]);
        if (!$user->id && !$app->getElements()->saveElement($user)) {
            throw new RuntimeException("Cannot create $name fixture.");
        }
        $grants = ['accessCp', 'accessPlugin-movie-importer', "viewEntries:$section->uid"];
        if ($name === 'editor') {
            $grants[] = "saveEntries:$section->uid";
            $grants[] = "createEntries:$section->uid";
        }
        $app->getUserPermissions()->saveUserPermissions($user->id, $grants);
    }
    file_put_contents($base . '/web/index.php', '<?php require dirname(__DIR__) . "/tests-ci/cp.php";');
    exit(0);
}

$settings = Plugin::$plugin->getSettings();
$settings->apiKey = '$TMDB_API_KEY';
// Keep the smoke destination independent of any saved upgrade fixture mappings.
$settings->defaultSectionUid = $settings->defaultEntryTypeUid = null;
$settings->movieMap = [];
$settings->defaultSectionId = Seeder::moviesSectionId();
$settings->defaultEntryTypeHandle = Seeder::moviesEntryTypeHandle();
$settings->relationMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];
$movie = ['id' => (int)getenv('MITEST_MOVIE_ID'), 'title' => 'Summer screening', 'release_date' => '2024-05-21'];
// Switch the disposable host only after the original, default-off smoke test.
$command = $web ? '' : ($argv[1] ?? '');
$refresh = in_array($command, ['prepare-refresh', 'prepare-winter'], true);
if ($refresh || $settings->selectiveRefresh) {
    $winter = $command === 'prepare-winter' || is_file($base . '/.mi-winter');
    $movie['id'] += $winter ? 10000001 : 10000000;
    $movie['title'] = $winter ? 'Winter screening' : 'Summer screening';
    $movie += ['runtime' => 119, 'vote_average' => $winter ? null : 8.3, 'overview' => 'A new TMDB synopsis.', 'tagline' => 'A new tagline.'];
    $settings->relationMap = [];
    $settings->defaultEntryTypeHandle = 'mitest_typed';
    $settings->movieMap = [
        'mitest_minutes' => 'runtime', 'mitest_score' => 'vote_average',
        'mitest_synopsis' => 'overview', Seeder::TEXT_FIELD => 'tagline',
    ];
    if ($command === 'edit-refresh') {
        $link = LinkRecord::forTmdbId($movie['id'], LinkRecord::TYPE_MOVIE, $app->getSites()->getPrimarySite()->id);
        $entry = Entry::find()->id($link->elementId)->one();
        $entry->setFieldValue('mitest_synopsis', 'Revised festival copy.');
        if (!$app->getElements()->saveElement($entry)) {
            throw new RuntimeException('Could not save competing edit.');
        }
        exit(0);
    }
    $title = $movie['title'] . ' · Festival edition';
    $state = $base . '/.mi-refresh';
    if ($refresh) {
        $poster = new Asset();
        $poster->newFolderId = $app->getAssets()->getRootFolderByVolumeId(Seeder::uploadsVolumeId())->id;
        $poster->setScenario(Asset::SCENARIO_CREATE);
        $poster->filename = 'festival-' . $movie['id'] . '.png';
        $poster->tempFilePath = $base . '/' . $poster->filename;
        copy(dirname(__DIR__) . '/fixtures/pixel.png', $poster->tempFilePath);
        if (!$app->getElements()->saveElement($poster)) {
            throw new RuntimeException('Could not save poster fixture.');
        }
        $entry = new Entry([
            'sectionId' => $settings->defaultSectionId,
            'typeId' => $app->getEntries()->getEntryTypeByHandle('mitest_typed')->id,
            'title' => $title,
            'enabled' => true,
        ]);
        $entry->setAuthor(User::find()->username('editor')->one());
        $entry->setFieldValues([
            'mitest_minutes' => 105, 'mitest_score' => 7.1, 'mitest_synopsis' => 'Our festival synopsis.',
            Seeder::TEXT_FIELD => '', Seeder::IMG_POSTER_FIELD => [$poster->id],
        ]);
        if (!$app->getElements()->saveElement($entry)) {
            throw new RuntimeException('Could not save editor fixture.');
        }
        Seeder::movieLink($movie['id'], $entry->id);
        $draft = $app->getDrafts()->createDraft($entry, $entry->getAuthor()->id, 'Later cut', null, ['title' => 'Draft title']);
        file_put_contents($state, json_encode([$entry->id, $poster->id, $draft->id], JSON_THROW_ON_ERROR));
        if ($winter) {
            touch($base . '/.mi-winter');
        }
        exit(0);
    }
    if (in_array($command, ['check-summer', 'check-stale', 'check-winter'], true)) {
        $stale = $command === 'check-stale';
        [$entryId, $posterId, $draftId] = json_decode(file_get_contents($state), true, flags: JSON_THROW_ON_ERROR);
        $entry = Entry::find()->id($entryId)->one();
        $draft = Entry::find()->draftOf($entryId)->id($draftId)->status(null)->one();
        $attempts = ImportAttempt::findAll(['tmdbId' => $movie['id']]);
        if ($winter !== ($command !== 'check-summer') || !$entry || !$entry->enabled || $entry->title !== $title
            || $entry->mitest_minutes !== ($stale ? 105 : 119) || (float)$entry->mitest_score !== ($winter ? 7.1 : 8.3)
            || (string)$entry->mitest_synopsis !== ($winter ? 'Revised festival copy.' : 'Our festival synopsis.')
            || (string)$entry->getFieldValue(Seeder::TEXT_FIELD) !== ''
            || $entry->getFieldValue(Seeder::IMG_POSTER_FIELD)->one()?->id !== $posterId
            || !$draft || $draft->title !== 'Draft title' || $draft->mitest_minutes !== 105
            || count($attempts) !== ($stale ? 0 : 1) || (!$stale && $attempts[0]->reason !== 'selective')) {
            throw new RuntimeException("Unexpected editorial result for $command. Stop and review the session.");
        }
        echo "$command passed. Confirmed facts, copy, publication, poster, draft and submission count.\n";
        exit(0);
    }
}
$payload = $web && str_contains($app->getRequest()->getPathInfo(), 'search') ? ['results' => [$movie]] : $movie;
FakeTmdb::injectResponses(array_fill(0, 5, new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR))));
FakeTmdb::injectConfig();
if (!$web) {
    if (($argv[1] ?? '') !== 'drain') {
        throw new RuntimeException('Expected prepare or drain.');
    }
    $app->getQueue()->run();
    exit(0);
}
if (isset($_COOKIE['miRtl'])) {
    $app->language = 'ar';
    $app->getI18n()->translations['movie-importer'] = new yii\i18n\PhpMessageSource([
        'basePath' => dirname(__DIR__) . '/fixtures/translations',
    ]);
}
exit($app->run());
