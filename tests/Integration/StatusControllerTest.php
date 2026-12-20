<?php

use craft\elements\User;
use tinch\movieimporter\controllers\StatusController;
use tinch\movieimporter\records\ImportAttempt;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tests\Integration\Support\FakeRequest;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use yii\web\BadRequestHttpException;

function stc_make(array $body): StatusController
{
    $controller = new StatusController('status', Plugin::$plugin);
    $controller->request = new FakeRequest(bodyParams: $body);
    $controller->response = new \craft\web\Response();
    return $controller;
}

/** One item in, that item's status out — keeps the ported single-row cases readable. */
function stc_one(int $tmdbId, ?string $jobId = null): array
{
    $response = stc_make(['items' => [['tmdbId' => (string)$tmdbId, 'jobId' => $jobId]]])->actionIndex();

    return $response->data['statuses'][$tmdbId] ?? [];
}

it('throws BadRequest when items is missing entirely', function () {
    stc_make([])->actionIndex();
})->throws(BadRequestHttpException::class);

it('rejects an items value that is not a non-empty list', function () {
    $response = stc_make(['items' => []])->actionIndex();

    expect($response->statusCode)->toBe(400);
    expect($response->data['message'])->toBe('A non-empty list of items is required.');
});

it('caps the batch at 50 items and ignores the rest rather than failing the request', function () {
    $items = [];
    for ($i = 0; $i < 60; $i++) {
        $items[] = ['tmdbId' => (string)(990200 + $i), 'jobId' => null];
    }

    $response = stc_make(['items' => $items])->actionIndex();

    expect($response->statusCode)->toBe(200);
    expect($response->data['statuses'])->toHaveCount(50);
    expect($response->data['statuses'])->toHaveKey(990200);
    expect($response->data['statuses'])->toHaveKey(990249);
    expect($response->data['statuses'])->not->toHaveKey(990250);
    expect($response->data['statuses'])->not->toHaveKey(990259);
});

it('does not let malformed items ahead of real ones consume the 50-item cap', function () {
    // The cap used to apply BEFORE filtering out non-array items, so 50
    // malformed entries followed by real ones would slice the batch down to
    // nothing but junk, dropping every legitimate row behind it. Filtering
    // first means the well-formed items are what the cap counts against.
    $items = [];
    for ($i = 0; $i < 50; $i++) {
        $items[] = 'not-an-array'; // malformed: getRequiredBodyParam() cannot guarantee shape
    }
    $items[] = ['tmdbId' => '990260', 'jobId' => null];
    $items[] = ['tmdbId' => '990261', 'jobId' => null];

    $response = stc_make(['items' => $items])->actionIndex();

    expect($response->statusCode)->toBe(200);
    expect($response->data['statuses'])->toHaveKey(990260);
    expect($response->data['statuses'])->toHaveKey(990261);
});

beforeEach(function () {
    $this->actor = Craft::$app->getUser()->getIdentity();
    Craft::$app->getUser()->setIdentity(User::find()->admin(true)->one());
    $settings = Plugin::$plugin->getSettings();
    $settings->defaultSectionId = Seeder::moviesSectionId();
    $settings->defaultEntryTypeHandle = Seeder::moviesEntryTypeHandle();
});

afterEach(function () {
    Craft::$app->getUser()->setIdentity($this->actor);
});

function stc_attempt(int $movie): ImportAttempt
{
    return ImportAttempt::begin($movie, Craft::$app->getUser()->getId(),
        Craft::$app->getSites()->getPrimarySite()->id, null, hash('sha256', 'fixture'));
}

it('reports unknown without a valid attempt even when the movie has a link', function () {
    $entry = Seeder::movieEntry('Existing import');
    Seeder::movieLink(990102, $entry->id);
    expect(stc_one(990102))->toBe(['state' => 'unknown']);
    expect(stc_one(990102, '123'))->toBe(['state' => 'unknown']);
});

it('resolves mixed outcomes by actor and movie without consulting the queue', function () {
    $items = [['tmdbId' => 0, 'jobId' => 'bad']];
    foreach (['pending', 'nothing-imported', 'failed', 'imported'] as $index => $state) {
        $movie = 990200 + $index;
        $attempt = stc_attempt($movie);
        $items[] = ['tmdbId' => $movie, 'jobId' => $attempt->uid];
        if ($state === 'imported') {
            $entry = Seeder::movieEntry('Completed');
            Seeder::movieLink($movie, $entry->id);
            $attempt->finish($state, $entry->id);
        } elseif ($state !== 'pending') {
            $attempt->finish($state);
        }
    }
    $statuses = stc_make(['items' => $items])->actionIndex()->data['statuses'];
    expect($statuses[0])->toBe(['state' => 'unknown']);
    expect($statuses[990200])->toBe(['state' => 'pending']);
    expect($statuses[990201])->toBe(['state' => 'nothing-imported']);
    expect($statuses[990202])->toBe(['state' => 'failed']);
    expect($statuses[990203]['state'])->toBe('imported');
    expect($statuses[990203]['editUrl'])->toContain((string)$entry->id);
});

it('never treats a missing or moved element as success', function () {
    $entry = Seeder::movieEntry('Vanished');
    Seeder::movieLink(990204, $entry->id);
    $attempt = stc_attempt(990204);
    $attempt->finish('imported', $entry->id);
    Plugin::$plugin->getSettings()->defaultSectionId = Seeder::genresSectionId();
    expect(stc_one(990204, $attempt->uid))->toBe(['state' => 'unknown']);
    Plugin::$plugin->getSettings()->defaultSectionId = Seeder::moviesSectionId();
    Craft::$app->getElements()->deleteElement($entry);
    expect(stc_one(990204, $attempt->uid))->toBe(['state' => 'unknown']);
});

it('expires old operations and prunes them when another operation is created', function () {
    $attempt = stc_attempt(990205);
    ImportAttempt::updateAll(['dateCreated' => '2000-01-01 00:00:00'], ['uid' => $attempt->uid]);
    expect(stc_one(990205, $attempt->uid))->toBe(['state' => 'unknown']);
    stc_attempt(990206);
    expect(ImportAttempt::findOne(['uid' => $attempt->uid]))->toBeNull();
});

it('batches completed link reads and fails closed on lookup exceptions', function (bool $broken) {
    $controller = new class('status', Plugin::$plugin) extends StatusController {
        public bool $broken;
        public int $reads = 0;

        protected function linkedEntries(array $tmdbIds): array
        {
            $this->reads++;
            if ($this->broken) {
                throw new RuntimeException('private diagnostic');
            }
            return parent::linkedEntries($tmdbIds);
        }
    };
    $controller->broken = $broken;
    $items = [];
    foreach (range(990210, 990214) as $movie) {
        $entry = Seeder::movieEntry("Movie $movie");
        Seeder::movieLink($movie, $entry->id);
        $attempt = stc_attempt($movie);
        $attempt->finish('imported', $entry->id);
        $items[] = ['tmdbId' => $movie, 'jobId' => $attempt->uid];
    }
    $controller->request = new FakeRequest(bodyParams: ['items' => $items]);
    $controller->response = new craft\web\Response();
    $statuses = $controller->actionIndex()->data['statuses'];
    expect($controller->reads)->toBe(1);
    expect(array_column($statuses, 'state'))->toBe(array_fill(0, 5, $broken ? 'unknown' : 'imported'));
})->with([true, false]);

it('never casts an invalid id onto another status', function ($id) {
    $statuses = stc_make(['items' => [['tmdbId' => $id], ['tmdbId' => 42]]])->actionIndex()->data['statuses'];
    expect($statuses)->toBe([0 => ['state' => 'unknown'], 42 => ['state' => 'unknown']]);
})->with('invalid movie IDs');

it('reads one scoped attempt batch independently of queue driver and size', function (int $size, string $mode, bool $fake) {
    $driver = Craft::$app->getQueue();
    $queue = $fake ? new tinch\movieimporter\tests\Integration\Support\CapturingQueue() : $driver;
    $items = $expected = [];
    for ($i = 0; $i < $size; $i++) {
        $movie = 977000 + $i;
        $attempt = stc_attempt($movie);
        $state = $mode === 'mixed' ? ['imported', 'pending', 'failed', 'unknown'][$i % 4] : $mode;
        $expected[$movie] = $state;
        if ($state === 'imported') {
            $entry = Seeder::movieEntry("Status $movie");
            Seeder::movieLink($movie, $entry->id);
            $attempt->finish('imported', $entry->id);
        } elseif ($state === 'failed') {
            $attempt->finish('failed', reason: 'failed');
        }
        $items[] = ['tmdbId' => $movie, 'jobId' => $state === 'unknown' ? craft\helpers\StringHelper::UUID() : $attempt->uid];
    }

    try {
        Craft::$app->set('queue', $queue);
        $controller = stc_make(['items' => $items]);
        $profile = new tinch\movieimporter\tests\Integration\Support\QueryProfile();
        $statuses = $profile->measure(fn() => $controller->actionIndex()->data['statuses']);
        expect(array_map(fn($row) => $row['state'], $statuses))->toBe($expected)
            ->and($profile->attempts)->toBe(1)
            ->and($profile->links)->toBe($mode === 'mixed' ? 1 : 0)
            ->and($profile->queue)->toBe(0);
        if ($fake) {
            expect($queue->statusCalls)->toBe(0);
        }
        foreach ($expected as $id => $state) {
            if ($state === 'unknown') {
                expect($statuses[$id])->toBe(['state' => 'unknown']);
            }
        }
    } finally {
        Craft::$app->set('queue', $driver);
    }
})->with([1, 10, 50])->with(['pending', 'failed', 'mixed'])->with([false, true]);

it('expires a saved cooldown instead of restarting it when the page reloads', function () {
    $attempt = stc_attempt(990220);
    $attempt->finish('failed', reason: 'unavailable', retryAfter: 90);
    expect($attempt->outcome()['retryAfter'])->toBeBetween(88, 90);
    ImportAttempt::updateAll(['dateUpdated' => craft\helpers\Db::prepareDateForDb(new DateTimeImmutable('-2 minutes'))],
        ['uid' => $attempt->uid]);
    $expired = stc_one(990220, $attempt->uid);
    expect($expired)->not->toHaveKey('retryAfter')->and($expired['reason'])->toBe('unavailable');
});
