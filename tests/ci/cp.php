<?php

use craft\elements\User;
use craft\enums\CmsEdition;
use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\Plugin;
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
require $base . '/vendor/autoload.php';
$app = require $base . '/vendor/craftcms/cms/bootstrap/' . ($web ? 'web' : 'console') . '.php';
assertFixtureDatabase($app->getDb());
$app->setEdition(CmsEdition::Pro);
if (!$web && ($argv[1] ?? '') === 'prepare') {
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
$settings->defaultSectionId = Seeder::moviesSectionId();
$settings->defaultEntryTypeHandle = Seeder::moviesEntryTypeHandle();
$settings->relationMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];
$movie = ['id' => (int)getenv('MITEST_MOVIE_ID'), 'title' => 'Summer screening', 'release_date' => '2024-05-21'];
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
