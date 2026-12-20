<?php

// This test stops its own worker while it is writing a synthetic image. It
// commits data and must only run on a disposable database and test volume.
use craft\elements\Asset;
use craft\elements\User;
use tinch\movieimporter\controllers\ImportController;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\ImportAttempt;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tests\Integration\Support\FakeImages;
use tinch\movieimporter\tests\Integration\Support\FakeRequest;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use yii\base\Event;
use yii\queue\file\Queue;

if (PHP_SAPI !== 'cli' || !getenv('MITEST_CRAFT_BASE_PATH') || !getenv('MITEST_DB_DATABASE')
    || getenv('MITEST_DISPOSABLE_DATABASE') !== getenv('MITEST_DB_DATABASE')) {
    fwrite(STDERR, "Set MITEST_DISPOSABLE_DATABASE to the disposable MITEST_DB_DATABASE name.\n");
    exit(1);
}
require dirname(__DIR__) . '/bootstrap-craft.php';

$id = isset($argv[1]) ? (int)$argv[1] : random_int(1700000000, 1999999999);
$path = Seeder::uploadsPath() . "/tmdb-$id-poster.png";
$queue = new Queue(['path' => Craft::$app->getPath()->getRuntimePath() . "/mi-interrupt-$id"]);
Craft::$app->set('queue', $queue);
$settings = Plugin::$plugin->getSettings();
$settings->setAttributes((new \tinch\movieimporter\models\Settings())->getAttributes(), false);
$settings->defaultSectionId = Seeder::moviesSectionId();
$settings->defaultEntryTypeHandle = Seeder::moviesEntryTypeHandle();
$settings->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];

function interruptionFixture(int $id): void
{
    FakeImages::inject(FakeImages::pngResponse());
    FakeTmdb::injectConfig();
    FakeTmdb::inject(json_encode(['id' => $id, 'title' => "Interrupted $id", 'poster_path' => '/pixel.png']));
}

if (isset($argv[1])) {
    Event::on(LinkRecord::class, LinkRecord::EVENT_BEFORE_INSERT, static function ($event) use ($path) {
        if ($event->sender->type === 'poster' && is_file($path)) {
            fwrite(STDOUT, "stored\n");
            fgets(STDIN);
        }
    });
    interruptionFixture($id);
    $queue->run(false);
    exit(1);
}

function submitFixture(int $id, bool $refresh = false): ImportAttempt
{
    $params = ['tmdbId' => $id, 'reimport' => $refresh];
    if ($refresh) {
        $entry = \craft\elements\Entry::find()->status(null)->id(LinkRecord::findOne(['type' => 'movie', 'tmdbId' => $id])->elementId)->one();
        $params['review'] = \tinch\movieimporter\services\ImportAccess::fingerprint(Plugin::$plugin->getSettings()->resolved(), $entry);
    }
    $controller = new ImportController('import', Plugin::$plugin);
    $controller->request = new FakeRequest(bodyParams: $params);
    $controller->response = new craft\web\Response();
    $result = $controller->actionIndex();
    if ($result->statusCode !== 200) {
        throw new RuntimeException('Fixture submission was refused.');
    }
    return ImportAttempt::findOne(['uid' => $result->data['jobId']]);
}

if (file_exists($path) || LinkRecord::find()->where(['tmdbId' => $id])->exists()) {
    throw new RuntimeException('Fixture already exists.');
}
Craft::$app->getUser()->setIdentity(User::find()->admin(true)->one());
$first = submitFixture($id);
$worker = proc_open([PHP_BINARY, __FILE__, $id], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
if (!$worker) {
    throw new RuntimeException('Could not start the file queue worker.');
}
try {
    stream_set_timeout($pipes[1], 30);
    if (fgets($pipes[1]) !== "stored\n") {
        throw new RuntimeException('Worker never reached the storage checkpoint.');
    }
} finally {
    proc_terminate($worker, 9);
    fclose($pipes[0]);
    fclose($pipes[1]);
    proc_close($worker);
}
$first->refresh();
if ($first->state !== ImportAttempt::RUNNING || !is_file($path) || LinkRecord::find()->where(['tmdbId' => $id])->exists()) {
    throw new RuntimeException('Unexpected state after interruption.');
}

// Retrying the claimed delivery cannot touch the orphan or create an entry.
(new \tinch\movieimporter\jobs\ImportMovieJob(['tmdbId' => $id, 'attemptUid' => $first->uid]))->execute($queue);
if (LinkRecord::find()->where(['tmdbId' => $id])->exists()) {
    throw new RuntimeException('The interrupted approval was replayed.');
}
$next = submitFixture($id);
interruptionFixture($id);
$queue->run(false);
$next->refresh();
if ($next->state !== 'imported' || $next->reason !== 'warnings' ||
    count(glob(Seeder::uploadsPath() . "/tmdb-$id-poster*")) !== 1 ||
    Asset::find()->filename("tmdb-$id-poster*")->status(null)->exists()) {
    throw new RuntimeException('Retry created a duplicate file or failed to flag the interrupted upload.');
}

// The test owns these exact fixture bytes. Simulate an administrator moving
// the verified orphan aside, then retry with a new review.
if (file_get_contents($path) !== FakeImages::png() || !unlink($path)) {
    throw new RuntimeException('Unexpected fixture bytes after interruption.');
}
$retry = submitFixture($id, true);
interruptionFixture($id);
$queue->run(false);
$retry->refresh();
if ($retry->state !== 'imported' || $retry->reason || !is_file($path) ||
    (int)LinkRecord::find()->where(['tmdbId' => $id])->count() !== 2) {
    throw new RuntimeException('Recovery failed after administrator reconciliation.');
}
echo "File queue worker interrupted. No duplicate. Reviewed retry restored one movie and one poster.\n";
