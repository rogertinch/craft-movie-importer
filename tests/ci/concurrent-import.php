<?php

// This test commits rows. Only invoke on a disposable host after the integration suite.
use craft\elements\Entry;
use craft\elements\User;
use tinch\movieimporter\controllers\ImportController;
use tinch\movieimporter\jobs\ImportMovieJob;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\ImportAttempt;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tests\Integration\Support\FakeRequest;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use yii\queue\PushEvent;
use yii\queue\Queue;

if (PHP_SAPI !== 'cli' || !getenv('MITEST_CRAFT_BASE_PATH') || !getenv('MITEST_DB_DATABASE')
    || getenv('MITEST_DISPOSABLE_DATABASE') !== getenv('MITEST_DB_DATABASE')) {
    fwrite(STDERR, "Set MITEST_DISPOSABLE_DATABASE to the disposable MITEST_DB_DATABASE name.\n");
    exit(1);
}

require dirname(__DIR__) . '/bootstrap-craft.php';

$settings = Plugin::$plugin->getSettings();
$settings->setAttributes((new \tinch\movieimporter\models\Settings())->getAttributes(), false);
$settings->defaultSectionId = Seeder::moviesSectionId();
$settings->defaultEntryTypeHandle = Seeder::moviesEntryTypeHandle();
$settings->peopleSectionId = Seeder::peopleSectionId();
$settings->peopleEntryTypeHandle = Seeder::peopleEntryTypeHandle();
$settings->relationMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];
$queue = Craft::$app->getQueue();

if (isset($argv[1])) {
    [, $queueId, $movieId, $personId] = $argv;
    FakeTmdb::inject(json_encode([
        'id' => (int)$movieId,
        'title' => "Race movie $movieId",
        'credits' => ['cast' => [['id' => (int)$personId, 'name' => "Race person $personId"]]],
    ], JSON_THROW_ON_ERROR));
    // All workers must boot before any worker starts the real DB job.
    fwrite(STDOUT, "ready\n");
    exit(fgets(STDIN) === "start\n" && $queue->executeJob($queueId) ? 0 : 1);
}

$first = random_int(1000000000, 1999999997);
$second = $first + 1;
$person = $first + 2;
Craft::$app->getUser()->setIdentity(User::find()->admin(true)->one());
$jobs = [];
$queue->on(Queue::EVENT_AFTER_PUSH, static function (PushEvent $event) use (&$jobs) {
    if ($event->job instanceof ImportMovieJob) {
        if ((int)$event->ttr !== 300) {
            throw new RuntimeException('Unexpected reservation on the DB queue.');
        }
        $jobs[] = [$event->id, $event->job->tmdbId];
    }
});
foreach ([$first, $first, $second] as $id) {
    $controller = new ImportController('import', Plugin::$plugin);
    $controller->request = new FakeRequest(bodyParams: ['tmdbId' => $id]);
    $controller->response = new craft\web\Response();
    if ($controller->actionIndex()->statusCode !== 200) {
        throw new RuntimeException('Race fixture submission failed.');
    }
}

$workers = [];
try {
    foreach ($jobs as [$queueId, $movieId]) {
        $process = proc_open([PHP_BINARY, __FILE__, $queueId, $movieId, $person],
            [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
        if (!$process) {
            throw new RuntimeException('Could not start a worker.');
        }
        $workers[] = [$process, ...$pipes];
    }
    foreach ($workers as [, , $output]) {
        stream_set_timeout($output, 30);
        if (fgets($output) !== "ready\n") {
            throw new RuntimeException('A worker could not boot.');
        }
    }
    foreach ($workers as [, $input]) {
        fwrite($input, "start\n");
    }
} finally {
    $failed = false;
    foreach ($workers as [$process, $input, $output]) {
        fclose($input);
        fclose($output);
        if (proc_close($process) !== 0) {
            $failed = true;
        }
    }
}
$movies = Entry::find()->sectionId(Seeder::moviesSectionId())->status(null)
    ->title(["Race movie $first", "Race movie $second"])->all();
$people = Entry::find()->sectionId(Seeder::peopleSectionId())->status(null)->title("Race person $person")->ids();
$links = LinkRecord::find()->where(['tmdbId' => [$first, $second, $person]])->count();
$attempts = ImportAttempt::find()->where(['tmdbId' => [$first, $second]]);
if ($failed || count($movies) !== 2 || count($people) !== 1 || (int)$links !== 3
    || (int)(clone $attempts)->andWhere(['state' => 'imported', 'reason' => null])->count() !== 2
    || (int)(clone $attempts)->andWhere(['state' => 'failed', 'reason' => 'conflict'])->count() !== 1) {
    throw new RuntimeException('Concurrent import did not converge on two movies, one person and one conflict.');
}
foreach ($movies as $movie) {
    if ($movie->getFieldValue(Seeder::PEOPLE_CAST_FIELD)->ids() !== $people) {
        throw new RuntimeException('Movies do not share the expected person.');
    }
}
echo "Three workers saved two movies with one shared person and declined one duplicate.\n";
