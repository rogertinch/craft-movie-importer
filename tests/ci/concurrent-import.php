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

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/fixture.php';
require dirname(__DIR__) . '/bootstrap-craft.php';

$settings = Plugin::$plugin->getSettings();
$settings->setAttributes((new \tinch\movieimporter\models\Settings())->getAttributes(), false);
$settings->apiKey = 'fixture';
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
    $controller->request = new FakeRequest(bodyParams: ['tmdbId' => $id, 'rulesVersion' => $settings->resolved()->rulesVersion()]);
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

// A normal CP edit does not acquire the import mutex. Use another connection
// to try a site-content update while the worker is about to save a re-import.
$db = Craft::$app->getDb();
$writer = new PDO($db->dsn, $db->username, $db->password);
$writer->exec($db->getIsMysql() ? 'SET SESSION innodb_lock_wait_timeout = 1' : "SET lock_timeout = '500ms'");
$entryId = LinkRecord::findOne(['tmdbId' => $first, 'type' => 'movie'])->elementId;
$movie = Entry::find()->id($entryId)->status(null)->one();
$controller->request = new FakeRequest(bodyParams: [
    'tmdbId' => $first, 'reimport' => true,
    'rulesVersion' => $settings->resolved()->rulesVersion(),
    'review' => \tinch\movieimporter\services\ImportAccess::fingerprint($settings->resolved(), $movie),
]);
$controller->response = new craft\web\Response();
$token = $controller->actionIndex()->data['jobId'] ?? null;
if (!$token || count($jobs) !== 4) {
    throw new RuntimeException('Could not submit the competing-editor check.');
}
$blocked = false;
$edit = static function (craft\events\ElementEvent $event) use ($writer, $db, $entryId, &$blocked) {
    if (!$event->element instanceof Entry || $event->element->id !== $entryId || $blocked) {
        return;
    }
    $writer->beginTransaction();
    try {
        $statement = $writer->prepare($db->quoteSql('UPDATE {{%elements_sites}} SET [[title]] = ? WHERE [[elementId]] = ?'));
        $statement->execute(['Concurrent title', $entryId]);
    } catch (PDOException $error) {
        if ($error->getCode() !== '55P03' && ($error->errorInfo[1] ?? null) !== 1205) {
            throw $error;
        }
        $blocked = true;
    } finally {
        $writer->rollBack();
    }
};
$elements = Craft::$app->getElements();
$elements->on(craft\services\Elements::EVENT_BEFORE_SAVE_ELEMENT, $edit);
try {
    FakeTmdb::inject(json_encode(['id' => $first, 'title' => 'Reviewed change'], JSON_THROW_ON_ERROR));
    $queue->executeJob($jobs[3][0]);
} finally {
    $elements->off(craft\services\Elements::EVENT_BEFORE_SAVE_ELEMENT, $edit);
}
if (!$blocked || ImportAttempt::findOne(['uid' => $token])->state !== 'imported'
    || Entry::find()->id($entryId)->status(null)->one()->title !== 'Reviewed change') {
    throw new RuntimeException('The reviewed entry was not protected during the save.');
}
echo "A competing editor could not change site content during the final save.\n";
