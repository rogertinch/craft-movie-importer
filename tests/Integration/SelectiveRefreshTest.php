<?php

use craft\elements\Entry;
use craft\elements\User;
use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\controllers\ImportController;
use tinch\movieimporter\jobs\ImportMovieJob;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\ImportAttempt;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\services\ImportAccess;
use tinch\movieimporter\tests\Integration\Support\CapturingQueue;
use tinch\movieimporter\tests\Integration\Support\FakeImages;
use tinch\movieimporter\tests\Integration\Support\FakeRequest;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;

const REFRESH_MOVIE = 992731;
const REFRESH_FACTS = ['mitest_minutes', 'mitest_score'];

function refreshSource(array $changes = []): string
{
    return json_encode($changes + [
        'id' => REFRESH_MOVIE, 'title' => 'Source title', 'runtime' => 110, 'vote_average' => 8.438,
        'overview' => 'Remote synopsis', 'tagline' => 'Remote tagline', 'poster_path' => '/new.png',
    ], JSON_THROW_ON_ERROR);
}

function refreshEntry(): Entry
{
    $id = LinkRecord::findOne(['type' => 'movie', 'tmdbId' => REFRESH_MOVIE])->elementId;
    return Entry::find()->id($id)->status(null)->one();
}

function refreshRequest(string $method, array $body = []): yii\web\Response
{
    $controller = new ImportController('import', Plugin::$plugin);
    $controller->request = new FakeRequest(bodyParams: $body + [
        'tmdbId' => REFRESH_MOVIE,
        'primarySiteId' => (string)Craft::$app->getSites()->getPrimarySite()->id,
        'rulesVersion' => Plugin::$plugin->getSettings()->resolved()->rulesVersion(),
    ]);
    $controller->response = new craft\web\Response();
    return $controller->$method();
}

function refreshPreview(): yii\web\Response
{
    return refreshRequest('actionReview', [
        'review' => ImportAccess::fingerprint(Plugin::$plugin->getSettings()->resolved(), refreshEntry()),
    ]);
}

/** @return array<int, ImportMovieJob> */
function queuedRefreshJobs(CapturingQueue $queue): array
{
    return array_filter($queue->pushed, fn($job) => $job instanceof ImportMovieJob);
}

function refreshJob(): ImportMovieJob
{
    $preview = refreshPreview();
    expect($preview->statusCode)->toBe(200);
    $response = refreshRequest('actionRefresh', ['token' => $preview->data['token'], 'fields' => REFRESH_FACTS]);
    expect($response->statusCode)->toBe(200);
    $jobs = queuedRefreshJobs(Craft::$app->getQueue());
    return unserialize(serialize(end($jobs)));
}

beforeEach(function () {
    $this->configureDestination();
    $this->settings = Plugin::$plugin->getSettings();
    $this->settings->defaultEntryTypeHandle = 'mitest_typed';
    $this->settings->movieMap = [
        'mitest_score' => 'vote_average', 'mitest_minutes' => 'runtime',
        'mitest_synopsis' => 'overview', Seeder::TEXT_FIELD => 'tagline', 'mitest_date' => 'release_date',
    ];
    $this->oldActor = Craft::$app->getUser()->getIdentity();
    $this->oldQueue = Craft::$app->getQueue();
    $this->files = FakeImages::snapshot();
    Craft::$app->set('queue', $this->queue = new CapturingQueue());
    Craft::$app->getUser()->setIdentity(User::find()->admin(true)->one());
    FakeTmdb::inject(refreshSource(['runtime' => 90, 'vote_average' => 7]));
    $result = Plugin::$plugin->getImport()->import(REFRESH_MOVIE);
    expect($result->isSuccess())->toBeTrue();
    $entry = refreshEntry();
    $entry->enabled = true;
    $entry->title = 'Festival cut';
    $entry->setFieldValue('mitest_synopsis', 'Editor copy');
    $entry->setFieldValue(Seeder::TEXT_FIELD, '');
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    $this->settings->selectiveRefresh = true;
    FakeTmdb::injectResponses([new Response(200, [], refreshSource()), new Response(200, [], refreshSource())]);
});

afterEach(function () {
    Craft::$app->set('queue', $this->oldQueue);
    Craft::$app->getUser()->setIdentity($this->oldActor);
    FakeImages::removeNewFixtures($this->files);
});

it('reviews normalized values and applies only two chosen facts without touching publication, title or editorial copy', function () {
    $history = [];
    FakeTmdb::injectResponses(array_fill(0, 2, new Response(200, [], refreshSource())), $history);
    $entry = refreshEntry();
    $link = LinkRecord::findOne(['tmdbId' => REFRESH_MOVIE, 'type' => 'movie']);
    $link->lastImported = '2020-01-01 00:00:00';
    $link->save(false);
    $job = refreshJob();
    expect(serialize($job))->not->toContain('Editor copy', 'Remote synopsis');
    $job->execute($this->queue);
    $saved = refreshEntry();
    $link->refresh();
    expect(ImportAttempt::findOne(['uid' => $job->attemptUid])->state)->toBe('imported')
        ->and($saved->id)->toBe($entry->id)->and($saved->enabled)->toBeTrue()
        ->and($saved->mitest_score)->toEqual(8.4)->and($saved->mitest_minutes)->toBe(110)
        ->and($saved->title)->toBe('Festival cut')->and($saved->slug)->toBe($entry->slug)
        ->and((string)$saved->mitest_synopsis)->toBe('Editor copy')
        ->and((string)$saved->getFieldValue(Seeder::TEXT_FIELD))->toBe('')
        ->and((string)$link->lastImported)->toStartWith('2020-01-01')
        ->and($history)->toHaveCount(2);
    foreach ($history as $call) {
        expect($call['request']->getUri()->getQuery())->not->toContain('append_to_response');
    }
});

it('shows actual rounded values and empty local fields, and never offers Craft Date fields, missing or unchanged values', function () {
    FakeTmdb::inject(refreshSource(['runtime' => null, 'overview' => 'Editor copy', 'release_date' => '2026-01-01']));
    $data = refreshPreview()->data;
    $rows = array_column($data['changes'], null, 'handle');
    expect($rows['mitest_minutes']['proposed'])->toBeNull()
        ->and($rows['mitest_score']['current'])->toBe('7')
        ->and($rows['mitest_score']['proposed'])->toBe('8.4')
        ->and($rows[Seeder::TEXT_FIELD]['current'])->toBe('')
        ->and($rows[Seeder::TEXT_FIELD]['proposed'])->toBe('Remote tagline')
        ->and($rows)->not->toHaveKeys(['mitest_synopsis', 'mitest_date'])
        ->and($data['token'])->not->toContain('Remote tagline', 'Editor copy');
    expect(refreshRequest('actionRefresh', ['token' => $data['token'], 'fields' => ['mitest_minutes']])->statusCode)->toBe(400);
});

it('protects the Craft Date field and changes a release date stored as text only when chosen', function (bool $selectText) {
    $this->settings->movieMap[Seeder::TEXT_FIELD] = 'release_date';
    $entry = refreshEntry();
    $entry->setFieldValue(Seeder::TEXT_FIELD, 'Local opening');
    $entry->setFieldValue('mitest_date', new DateTime('2026-03-04 12:00:00'));
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    $movie = refreshSource(['release_date' => '2025-12-20']);
    FakeTmdb::injectResponses([new Response(200, [], $movie), new Response(200, [], $movie)]);
    $review = refreshPreview()->data;
    $values = array_column($review['changes'], 'proposed', 'handle');
    expect($values)->not->toHaveKey('mitest_date')
        ->and($values[Seeder::TEXT_FIELD])->toBe('2025-12-20');

    $fields = $selectText ? [Seeder::TEXT_FIELD] : ['mitest_minutes'];
    expect(refreshRequest('actionRefresh', ['token' => $review['token'], 'fields' => $fields])->statusCode)->toBe(200);
    $jobs = queuedRefreshJobs($this->queue);
    $job = unserialize(serialize(end($jobs)));
    $job->execute($this->queue);

    $saved = refreshEntry();
    expect($saved->mitest_date->format('Y-m-d'))->toBe('2026-03-04')
        ->and((string)$saved->getFieldValue(Seeder::TEXT_FIELD))->toBe($selectText ? '2025-12-20' : 'Local opening')
        ->and($saved->mitest_minutes)->toBe($selectText ? 90 : 110);
})->with(['selected' => true, 'unchecked' => false]);

it('rejects missing, malformed, duplicate or unreviewed choices without queuing a full import', function ($fields) {
    $token = refreshPreview()->data['token'];
    $result = refreshRequest('actionRefresh', ['token' => $token, 'fields' => $fields]);
    expect($result->statusCode)->toBe(400)->and(ImportAttempt::find()->where(['tmdbId' => REFRESH_MOVIE])->count())->toEqual(0);
})->with([ [null], [[]], ['mitest_minutes'], [['mitest_minutes', 'title']], [['mitest_score', 'mitest_score']], [[[]]], [['mitest_date']] ]);

it('rejects stale local and remote values at pickup, including a missing selection in the queue', function ($change) {
    $job = refreshJob();
    switch ($change) {
        case 'local':
            $entry = refreshEntry();
            $entry->setFieldValue('mitest_synopsis', 'Second editor');
            Craft::$app->getElements()->saveElement($entry);
            break;
        case 'remote':
            FakeTmdb::inject(refreshSource(['runtime' => 111]));
            break;
        case 'map':
            $this->settings->movieMap['mitest_minutes'] = 'budget';
            break;
        case 'disabled':
            $this->settings->selectiveRefresh = false;
            break;
        case 'lost':
            $job->refreshFields = null;
            break;
        case 'altered':
            $job->refreshFields = ['mitest_synopsis'];
            break;
    }
    $job->execute($this->queue);
    $entry = refreshEntry();
    expect(ImportAttempt::findOne(['uid' => $job->attemptUid])->reason)->toBe('conflict')
        ->and($entry->title)->toBe('Festival cut')->and($entry->mitest_minutes)->toBe(90)
        ->and((string)$entry->mitest_synopsis)->toBe($change === 'local' ? 'Second editor' : 'Editor copy');
})->with(['local', 'remote', 'map', 'disabled', 'lost', 'altered']);

it('distinguishes a successful selection in history and keeps the poster, relationships and draft', function () {
    $this->settings->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    FakeTmdb::inject(refreshSource(['runtime' => 90, 'vote_average' => 7, 'poster_path' => '/original.png']));
    FakeTmdb::injectConfig();
    FakeImages::inject(FakeImages::pngResponse());
    expect(Plugin::$plugin->getImport()->import(REFRESH_MOVIE)->warnings)->toBe([]);
    $entry = refreshEntry();
    $poster = $entry->getFieldValue(Seeder::IMG_POSTER_FIELD)->one();
    expect($poster)->not->toBeNull();
    $related = Seeder::movieEntry('Other film');
    $entry->setFieldValue('mitest_one', [$related->id]);
    $entry->setFieldValue('mitest_synopsis', 'Independent copy');
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    $draft = Craft::$app->getDrafts()->createDraft($entry, Craft::$app->getUser()->id, 'Draft', null, ['title' => 'Draft copy']);
    $this->settings->relationMap = ['mitest_one' => 'cast'];
    $this->settings->artworkPolicy = 'refresh';
    FakeImages::inject();
    FakeTmdb::injectResponses(array_fill(0, 2, new Response(200, [], refreshSource())));
    $job = refreshJob();
    $job->execute($this->queue);
    $job->execute($this->queue);
    $entry = refreshEntry();
    expect($entry->mitest_minutes)->toBe(110)->and((string)$entry->mitest_synopsis)->toBe('Independent copy')
        ->and($entry->mitest_one->one()->id)->toBe($related->id)
        ->and($entry->getFieldValue(Seeder::IMG_POSTER_FIELD)->one()->id)->toBe($poster->id)
        ->and(FakeImages::requestedUrls())->toBe([])
        ->and(Entry::find()->draftOf($entry->id)->id($draft->id)->status(null)->one()->mitest_minutes)->toBe(90)
        ->and(ImportAttempt::findOne(['uid' => $job->attemptUid])->outcome())->toBe(['state' => 'imported', 'reason' => 'selective']);
});

it('requires opt-in, matching review, live canonical link and current access before requesting details', function ($case) {
    $entry = refreshEntry();
    $old = ImportAccess::fingerprint($this->settings->resolved(), $entry);
    if ($case === 'disabled') {
        $this->settings->selectiveRefresh = false;
    } elseif ($case === 'stale') {
        $entry->title = 'Revised';
        Craft::$app->getElements()->saveElement($entry);
    } elseif ($case === 'draft') {
        $draft = Craft::$app->getDrafts()->createDraft($entry, Craft::$app->getUser()->id);
        LinkRecord::updateAll(['elementId' => $draft->id], ['tmdbId' => REFRESH_MOVIE]);
    } elseif ($case === 'missing') {
        LinkRecord::deleteAll(['tmdbId' => REFRESH_MOVIE]);
    } elseif ($case === 'denied') {
        Craft::$app->getUser()->setIdentity(null);
    }
    $history = [];
    FakeTmdb::injectResponses([new Response(200, [], refreshSource())], $history);
    $response = refreshRequest('actionReview', ['review' => $old]);
    expect($response->statusCode)->toBe(400)->and($history)->toBe([])
        ->and($response->data)->not->toHaveKey('changes');
})->with(['disabled', 'stale', 'draft', 'missing', 'denied']);

it('rejects tampered, expired or stale approval before creating an attempt', function ($case) {
    $token = refreshPreview()->data['token'];
    if ($case === 'tampered') {
        $token .= 'invalid';
    } elseif ($case === 'expired') {
        $security = Craft::$app->getSecurity();
        $data = json_decode($security->validateData($token), true);
        $data[1] = time() - 1;
        $token = $security->hashData(json_encode($data));
    } else {
        $entry = refreshEntry();
        $entry->setFieldValue('mitest_minutes', 91);
        Craft::$app->getElements()->saveElement($entry);
    }
    expect(refreshRequest('actionRefresh', ['token' => $token, 'fields' => REFRESH_FACTS])->statusCode)->toBe(400)
        ->and(ImportAttempt::find()->where(['tmdbId' => REFRESH_MOVIE])->exists())->toBeFalse();
})->with(['tampered', 'expired', 'stale']);

it('never applies an old selection after a later edit and accepts a fresh review', function () {
    $job = refreshJob();
    $entry = refreshEntry();
    $entry->setFieldValue('mitest_minutes', 88);
    Craft::$app->getElements()->saveElement($entry);
    $job->execute($this->queue);
    expect(refreshEntry()->mitest_minutes)->toBe(88);
    FakeTmdb::injectResponses(array_fill(0, 3, new Response(200, [], refreshSource())));
    $new = refreshJob();
    $new->execute($this->queue);
    expect(refreshEntry()->mitest_minutes)->toBe(110)
        ->and(array_column(refreshPreview()->data['changes'], 'handle'))->not->toContain(...REFRESH_FACTS);
});

it('only offers review for an opt-in layout with eligible mappings', function () {
    $settings = $this->settings->resolved();
    expect($settings->canReviewChanges())->toBeTrue();
    $settings->movieMap = ['mitest_score' => 'id', 'mitest_date' => 'release_date'];
    expect($settings->canReviewChanges())->toBeFalse();
    $settings->movieMap = ['mitest_score' => 'vote_average'];
    $settings->selectiveRefresh = false;
    expect($settings->canReviewChanges())->toBeFalse();
});

it('keeps full approvals valid when the selective pilot is toggled', function () {
    $settings = $this->settings->resolved();
    $entry = refreshEntry();
    $rules = $settings->rulesVersion();
    $local = ImportAccess::fingerprint($settings, $entry);
    $settings->selectiveRefresh = false;
    expect($rules)->toBe($settings->rulesVersion())
        ->and($local)->toBe(ImportAccess::fingerprint($settings, $entry));
});

it('rejects a different editor even when both can save the movie', function () {
    $token = refreshPreview()->data['token'];
    $edition = Craft::$app->getEdition();
    try {
        Craft::$app->setEdition(craft\enums\CmsEdition::Pro);
        $other = new User(['username' => 'reviewer', 'email' => 'reviewer@example.test', 'admin' => true, 'active' => true]);
        expect(Craft::$app->getElements()->saveElement($other))->toBeTrue();
        Craft::$app->getUser()->setIdentity($other);
        expect(ImportAccess::writable(refreshEntry(), $other))->toBeTrue()
            ->and(refreshRequest('actionRefresh', ['token' => $token, 'fields' => REFRESH_FACTS])->statusCode)->toBe(400)
            ->and(ImportAttempt::find()->where(['tmdbId' => REFRESH_MOVIE])->exists())->toBeFalse();
    } finally {
        Craft::$app->setEdition($edition);
    }
});

it('checks the editor again after the final detail request', function () {
    $job = refreshJob();
    FakeTmdb::injectResponses([static function () {
        Craft::$app->getDb()->createCommand()->update('{{%users}}', ['suspended' => true], ['id' => Craft::$app->getUser()->getId()])->execute();
        return new Response(200, [], refreshSource());
    }]);
    $job->execute($this->queue);
    expect(ImportAttempt::findOne(['uid' => $job->attemptUid])->reason)->toBe('permission')
        ->and(refreshEntry()->mitest_minutes)->toBe(90);
});

it('keeps the movie intact when TMDB removes it between review and save', function () {
    $job = refreshJob();
    FakeTmdb::injectResponses([new Response(404)]);
    $job->execute($this->queue);
    expect(ImportAttempt::findOne(['uid' => $job->attemptUid])->state)->toBe('nothing-imported')
        ->and(refreshEntry()->mitest_minutes)->toBe(90);
});

it('does not disclose local text or upstream errors when a comparison fails', function ($status, $reason) {
    FakeTmdb::injectResponses([new Response($status, [], 'Sensitive response')]);
    $review = refreshPreview();
    expect($review->statusCode)->toBe(400)
        ->and($review->data['reason'])->toBe($reason)
        ->and(json_encode($review->data))->not->toContain('Sensitive response', 'Editor copy');
})->with([[404, 'not-found'], [429, 'throttled'], [503, 'unavailable']]);

it('rolls back both selected values if the success record cannot be written', function () {
    $job = refreshJob();
    $elements = Craft::$app->getElements();
    $fail = static function () use ($job) {
        ImportAttempt::deleteAll(['uid' => $job->attemptUid]);
    };
    $elements->on(craft\services\Elements::EVENT_AFTER_SAVE_ELEMENT, $fail);
    try {
        expect(fn() => $job->execute($this->queue))->toThrow(RuntimeException::class);
    } finally {
        $elements->off(craft\services\Elements::EVENT_AFTER_SAVE_ELEMENT, $fail);
    }
    $entry = refreshEntry();
    expect(ImportAttempt::findOne(['uid' => $job->attemptUid])->state)->toBe('failed')
        ->and($entry->mitest_minutes)->toBe(90)->and((float)$entry->mitest_score)->toBe(7.0);
});

it('can explicitly restore a cleared text field without accepting other proposals', function () {
    $token = refreshPreview()->data['token'];
    $body = ['token' => $token, 'fields' => [Seeder::TEXT_FIELD]];
    expect(refreshRequest('actionIndex', $body + ['reimport' => true])->statusCode)->toBe(400)
        ->and(refreshRequest('actionRefresh', $body)->statusCode)->toBe(200);
    $jobs = queuedRefreshJobs($this->queue);
    expect($jobs)->toHaveCount(1);
    end($jobs)->execute($this->queue);
    $entry = refreshEntry();
    expect((string)$entry->getFieldValue(Seeder::TEXT_FIELD))->toBe('Remote tagline')
        ->and($entry->mitest_minutes)->toBe(90)->and((string)$entry->mitest_synopsis)->toBe('Editor copy');
});

it('omits conditional fields and tabs even for administrators', function () {
    $layout = refreshEntry()->getFieldLayout();
    $condition = new craft\elements\conditions\users\UserCondition();
    foreach ($layout->getTabs() as $tab) {
        foreach ($tab->getElements() as $element) {
            if (!$element instanceof craft\fieldlayoutelements\CustomField || $element->getField()->handle !== 'mitest_synopsis') {
                continue;
            }
            try {
                $element->setEditCondition($condition);
                $review = refreshPreview()->data;
                expect(array_column($review['changes'], 'handle'))->not->toContain('mitest_synopsis')
                    ->and(json_encode($review))->not->toContain('Editor copy');
                $element->setEditCondition(null);
                $tab->setUserCondition($condition);
                expect(array_column(refreshPreview()->data['changes'], 'handle'))->not->toContain('mitest_synopsis');
            } finally {
                $tab->setUserCondition(null);
                $element->setEditCondition(null);
            }
            return;
        }
    }
    $this->fail('Expected the mapped synopsis field.');
});

it('declines a disabled entry whose blank title could be generated from a selected field', function () {
    $entry = refreshEntry();
    $entry->enabled = false;
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    Craft::$app->getDb()->createCommand()->update('{{%elements_sites}}', ['title' => null], [
        'elementId' => $entry->id, 'siteId' => $entry->siteId,
    ])->execute();
    $type = $entry->getType();
    $format = $type->titleFormat;
    try {
        $type->titleFormat = '{mitest_tagline}';
        $blank = refreshEntry();
        expect(trim($blank->title ?? ''))->toBe('');
        $blank->setFieldValue(Seeder::TEXT_FIELD, 'Generated');
        $blank->updateTitle();
        expect($blank->title)->toBe('Generated');
        $history = [];
        FakeTmdb::injectResponses([new Response(200, [], refreshSource())], $history);
        expect(refreshPreview()->statusCode)->toBe(400)->and($history)->toBe([]);
    } finally {
        $type->titleFormat = $format;
    }
});

it('refuses a selective save if the entry type loses its title field during the final read', function () {
    $job = refreshJob();
    $type = refreshEntry()->getType();
    FakeTmdb::injectResponses([static function () use ($type) {
        $type->hasTitleField = false;
        return new Response(200, [], refreshSource());
    }]);
    try {
        $job->execute($this->queue);
        expect(ImportAttempt::findOne(['uid' => $job->attemptUid])->reason)->toBe('conflict')
            ->and(refreshEntry()->title)->toBe('Festival cut')->and(refreshEntry()->mitest_minutes)->toBe(90);
    } finally {
        $type->hasTitleField = true;
    }
});

it('refuses stale Project Config even if the loaded plugin settings did not change', function ($stage) {
    $change = static function () {
        Craft::$app->getDb()->createCommand()->update('{{%info}}', ['configVersion' => 'changed12345'], ['id' => 1])->execute();
        return new Response(200, [], refreshSource());
    };
    if ($stage === 'worker') {
        $job = refreshJob();
        FakeTmdb::injectResponses([$change]);
        $job->execute($this->queue);
        expect(ImportAttempt::findOne(['uid' => $job->attemptUid])->reason)->toBe('conflict')
            ->and(refreshEntry()->mitest_minutes)->toBe(90);
    } elseif ($stage === 'submit') {
        $token = refreshPreview()->data['token'];
        $change();
        expect(refreshRequest('actionRefresh', ['token' => $token, 'fields' => REFRESH_FACTS])->statusCode)->toBe(400)
            ->and(ImportAttempt::find()->where(['tmdbId' => REFRESH_MOVIE])->exists())->toBeFalse();
    } else {
        FakeTmdb::injectResponses([$change]);
        $review = refreshPreview();
        expect($review->statusCode)->toBe(400)->and($review->data)->not->toHaveKey('changes');
    }
})->with(['review', 'submit', 'worker']);

it('invalidates a selection when a new worker loads a different project configuration', function () {
    $job = refreshJob();
    $info = Craft::$app->getInfo();
    $original = $info->configVersion;
    try {
        $info->configVersion = 'changed12345';
        Craft::$app->getDb()->createCommand()->update('{{%info}}', ['configVersion' => $info->configVersion], ['id' => 1])->execute();
        $job->execute($this->queue);
        expect(ImportAttempt::findOne(['uid' => $job->attemptUid])->reason)->toBe('conflict')
            ->and(refreshEntry()->mitest_minutes)->toBe(90);
    } finally {
        $info->configVersion = $original;
    }
});

it('saves the exact plain text shown in review without decoding a shortcode twice', function () {
    $movie = refreshSource(['overview' => 'Keep \\:smile\\: as text']);
    FakeTmdb::injectResponses(array_fill(0, 2, new Response(200, [], $movie)));
    $preview = refreshPreview()->data;
    $values = array_column($preview['changes'], 'proposed', 'handle');
    expect($values['mitest_synopsis'])->toBe('Keep :smile: as text');
    $body = ['token' => $preview['token'], 'fields' => ['mitest_synopsis']];
    expect(refreshRequest('actionRefresh', $body)->statusCode)->toBe(200);
    $jobs = queuedRefreshJobs($this->queue);
    end($jobs)->execute($this->queue);
    expect((string)refreshEntry()->mitest_synopsis)->toBe('Keep :smile: as text');
});

it('requires the site and rules shown on the mounted search page even with a fresh fingerprint', function (array $stale) {
    $token = refreshPreview()->data['token'];
    $history = [];
    FakeTmdb::injectResponses([new Response(200, [], refreshSource())], $history);
    $before = $this->queue->pushed;
    $fresh = ImportAccess::fingerprint($this->settings->resolved(), refreshEntry());
    $preview = refreshRequest('actionReview', $stale + ['review' => $fresh]);
    $submit = refreshRequest('actionRefresh', $stale + ['token' => $token, 'fields' => REFRESH_FACTS]);
    foreach ([$preview, $submit] as $response) {
        expect($response->statusCode)->toBe(400)
            ->and($response->data['message'])->toContain('Reload the page');
    }
    expect($history)->toBeEmpty()->and($this->queue->pushed)->toBe($before);
})->with([
    'previous primary' => [['primarySiteId' => '999999']],
    'missing site' => [['primarySiteId' => null]],
    'malformed site' => [['primarySiteId' => []]],
    'previous rules' => [['rulesVersion' => 'previous']],
    'missing rules' => [['rulesVersion' => null]],
]);

it('distinguishes duplicate field labels in a review', function () {
    $layout = refreshEntry()->getFieldLayout();
    $minutes = $layout->getFieldByHandle('mitest_minutes');
    $score = $layout->getFieldByHandle('mitest_score');
    $original = $minutes->name;
    try {
        $minutes->name = $score->name;
        $labels = array_column(refreshPreview()->data['changes'], 'label', 'handle');
        expect($labels['mitest_minutes'])->toBe($score->getUiLabel() . ' (mitest_minutes)')
            ->and($labels['mitest_score'])->toBe($score->getUiLabel() . ' (mitest_score)');
    } finally {
        $minutes->name = $original;
    }
});
