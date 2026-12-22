<?php

use craft\elements\Entry;
use craft\elements\User;
use craft\events\AuthorizationCheckEvent;
use craft\services\Elements;
use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\controllers\ImportController;
use tinch\movieimporter\controllers\StatusController;
use tinch\movieimporter\jobs\ImportMovieJob;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tests\Integration\Support\CapturingQueue;
use tinch\movieimporter\tests\Integration\Support\FakeImages;
use tinch\movieimporter\tests\Integration\Support\FakeRequest;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use yii\base\Event;

function safetyReview(): ?string
{
    $preview = new class('preview', Plugin::$plugin) extends \tinch\movieimporter\controllers\BaseController {
        public function review(): ?string
        {
            $movie = new \tinch\movieimporter\tmdb\dto\MovieSearchResult(998001, 'Movie', null, null, null);
            return $this->moviePreviews([$movie])[0]['review'] ?? null;
        }
    };
    return $preview->review();
}

function safetySubmit(bool $refresh = false, ?string $review = null): \yii\web\Response
{
    $controller = new ImportController('import', Plugin::$plugin);
    $controller->request = new FakeRequest(bodyParams: ['tmdbId' => 998001, 'reimport' => $refresh,
        'rulesVersion' => Plugin::$plugin->getSettings()->resolved()->rulesVersion(),
        'review' => $review ?? ($refresh ? safetyReview() : null)]);
    $controller->response = new craft\web\Response();
    return $controller->actionIndex();
}

function safetyJobs(CapturingQueue $queue): array
{
    return array_values(array_filter($queue->pushed, static fn($job) => $job instanceof ImportMovieJob));
}

function safetyStatus(string $token, int $movie = 998001): array
{
    $controller = new StatusController('status', Plugin::$plugin);
    $controller->request = new FakeRequest(bodyParams: ['items' => [['tmdbId' => $movie, 'jobId' => $token]]]);
    $controller->response = new craft\web\Response();
    return $controller->actionIndex()->data['statuses'][$movie];
}

function safetyFixture(): void
{
    FakeTmdb::inject('{"id":998001,"title":"New movie"}');
}

beforeEach(function () {
    $this->logger = Craft::getLogger();
    $this->logInterval = $this->logger->flushInterval;
    $this->logger->flushInterval = 0; // Keep this operation's messages available until assertions.
    $this->priorQueue = Craft::$app->getQueue();
    $this->priorIdentity = Craft::$app->getUser()->getIdentity();
    $this->settings = Plugin::$plugin->getSettings();
    $this->priorSettings = $this->settings->getAttributes();
    $this->settings->setAttributes((new tinch\movieimporter\models\Settings())->getAttributes(), false);
    $this->settings->apiKey = 'fixture';
    $this->settings->defaultSectionId = Seeder::moviesSectionId();
    $this->settings->defaultEntryTypeHandle = Seeder::moviesEntryTypeHandle();
    Craft::$app->getUser()->setIdentity(User::find()->admin(true)->one());
    $this->queue = new CapturingQueue();
    Craft::$app->set('queue', $this->queue);
    safetyFixture();
});

afterEach(function () {
    $this->logger->flushInterval = $this->logInterval;
    $this->settings->setAttributes($this->priorSettings, false);
    Craft::$app->set('queue', $this->priorQueue);
    Craft::$app->getUser()->setIdentity($this->priorIdentity);
});

it('reports the current refresh, including a missing upstream record, independently of the old link', function () {
    $entry = Seeder::movieEntry('Keep');
    Seeder::movieLink(998001, $entry->id);
    $token = safetySubmit(true)->data['jobId'];
    expect(safetyStatus($token))->toBe(['state' => 'pending']);
    expect(safetyStatus($token, 998002))->toBe(['state' => 'unknown']);
    FakeTmdb::injectResponses([new Response(404)]);
    safetyJobs($this->queue)[0]->execute($this->queue);
    expect(safetyStatus($token)['state'])->toBe('nothing-imported');
    expect(Entry::find()->id($entry->id)->status(null)->one()->title)->toBe('Keep');
});

it('does not turn a queued create into an update when another editor wins', function () {
    $token = safetySubmit()->data['jobId'];
    $entry = Seeder::movieEntry('Editorial title');
    Seeder::movieLink(998001, $entry->id);
    safetyJobs($this->queue)[0]->execute($this->queue);
    expect(Entry::find()->id($entry->id)->status(null)->one()->title)->toBe('Editorial title');
    expect(safetyStatus($token)['state'])->toBe('failed');
});

it('rejects a refresh after the target was edited or replaced', function (bool $replace) {
    $entry = Seeder::movieEntry('Original');
    $link = Seeder::movieLink(998001, $entry->id);
    $token = safetySubmit(true)->data['jobId'];
    if ($replace) {
        $entry = Seeder::movieEntry('Edited');
        $link->elementId = $entry->id;
        $link->save();
    } else {
        $entry->title = 'Edited';
        Craft::$app->getElements()->saveElement($entry);
    }
    safetyJobs($this->queue)[0]->execute($this->queue);
    expect(Entry::find()->id($entry->id)->status(null)->one()->title)->toBe('Edited');
    expect(safetyStatus($token)['state'])->toBe('failed');
})->with([true, false]);

it('rejects a queued import after the mapping changes', function () {
    $token = safetySubmit()->data['jobId'];
    $this->settings->movieMap = [Seeder::TEXT_FIELD => 'title'];
    safetyJobs($this->queue)[0]->execute($this->queue);
    expect(LinkRecord::findOne(['tmdbId' => 998001]))->toBeNull();
    expect(safetyStatus($token)['state'])->toBe('failed');
});

it('checks real element authorization again in the worker', function () {
    $token = safetySubmit()->data['jobId'];
    $elements = Craft::$app->getElements();
    $deny = static function (AuthorizationCheckEvent $event) {
        $event->authorized = false;
    };
    $elements->on(Elements::EVENT_AUTHORIZE_SAVE, $deny);
    try {
        safetyJobs($this->queue)[0]->execute($this->queue);
        expect(LinkRecord::findOne(['tmdbId' => 998001]))->toBeNull();
        expect(safetyStatus($token)['state'])->toBe('failed');
    } finally {
        $elements->off(Elements::EVENT_AUTHORIZE_SAVE, $deny);
    }
});

it('binds the outcome to the initiating user and treats delivery replay as a no-op', function () {
    $token = safetySubmit()->data['jobId'];
    $job = unserialize(serialize(safetyJobs($this->queue)[0]));
    $actor = Craft::$app->getUser()->getIdentity();
    Craft::$app->getUser()->setIdentity(null);
    $job->execute($this->queue);
    expect(safetyStatus($token))->toBe(['state' => 'unknown']);
    Craft::$app->getUser()->setIdentity($actor);
    expect(safetyStatus($token)['state'])->toBe('imported');
    $id = LinkRecord::findOne(['tmdbId' => 998001])->elementId;
    $entry = Entry::find()->id($id)->status(null)->one();
    $entry->title = 'Edited';
    Craft::$app->getElements()->saveElement($entry);
    safetyFixture();
    $job->execute($this->queue);
    expect(Entry::find()->id($id)->status(null)->one()->title)->toBe('Edited');
    Craft::$app->getElements()->deleteElement($entry);
    expect(safetyStatus($token)['state'])->toBe('unknown');
});

it('rolls back the saved movie on a failed link and returns no raw diagnostics', function () {
    $token = safetySubmit()->data['jobId'];
    $stop = static function (yii\base\ModelEvent $event) {
        $event->isValid = false;
    };
    Event::on(LinkRecord::class, LinkRecord::EVENT_BEFORE_INSERT, $stop);
    try {
        try {
            safetyJobs($this->queue)[0]->execute($this->queue);
        } catch (RuntimeException) {
            // Queue failure is expected for a persistence failure.
        }
        expect(Entry::find()->sectionId(Seeder::moviesSectionId())->title('New movie')->status(null)->exists())->toBeFalse();
        expect(safetyStatus($token)['state'])->toBe('failed');
        expect(safetyStatus($token))->not->toHaveKey('error');
    } finally {
        Event::off(LinkRecord::class, LinkRecord::EVENT_BEFORE_INSERT, $stop);
    }
});

it('refuses legacy jobs with no verifiable actor or intent', function () {
    $job = new ImportMovieJob(['tmdbId' => 998001]);
    expect(fn() => $job->execute($this->queue))->toThrow(RuntimeException::class);
    expect(LinkRecord::findOne(['tmdbId' => 998001]))->toBeNull();
});

it('does not re-use a link in a different destination', function () {
    $entry = Seeder::movieEntry('Earlier');
    Seeder::movieLink(998001, $entry->id);
    $this->settings->defaultSectionId = Seeder::genresSectionId();
    $this->settings->defaultEntryTypeHandle = Seeder::genresEntryTypeHandle();
    expect(safetySubmit(true)->statusCode)->toBe(400);
    expect(safetyJobs($this->queue))->toBe([]);
});

it('does not expose raw queue failures to editors', function () {
    Craft::$app->set('queue', $this->priorQueue);
    $jobId = Craft::$app->getQueue()->push(new ImportMovieJob(['tmdbId' => 998001]));
    Craft::$app->getDb()->createCommand()->update('{{%queue}}', ['fail' => true, 'error' => 'private detail'], ['id' => $jobId])->execute();
    expect(safetyStatus($jobId))->toBe(['state' => 'unknown']);
});

it('uses destination UIDs even if legacy IDs point to a different local section', function () {
    $this->settings->setAttributes([
        'defaultSectionUid' => Craft::$app->getEntries()->getSectionById(Seeder::moviesSectionId())->uid,
        'defaultEntryTypeUid' => Seeder::movieEntryType()->uid,
        'defaultSectionId' => Seeder::genresSectionId(),
        'defaultEntryTypeHandle' => Seeder::genresEntryTypeHandle(),
    ], false);
    $result = Plugin::$plugin->getImport()->import(998001);
    expect(Entry::find()->id($result->elementId)->status(null)->one()->sectionId)->toBe(Seeder::moviesSectionId());
});

it('refuses a stale UID instead of falling back to a valid legacy ID', function () {
    $this->settings->setAttributes(['defaultSectionUid' => craft\helpers\StringHelper::UUID()], false);
    expect(safetySubmit()->statusCode)->toBe(400);
    expect(safetyJobs($this->queue))->toBe([]);
});

function safetyRelations($settings): void
{
    $settings->genreSectionId = Seeder::genresSectionId();
    $settings->genreEntryTypeHandle = Seeder::genresEntryTypeHandle();
    $settings->peopleSectionId = Seeder::peopleSectionId();
    $settings->peopleEntryTypeHandle = Seeder::peopleEntryTypeHandle();
    $settings->relationMap = [Seeder::GENRES_FIELD => 'genre', Seeder::PEOPLE_CAST_FIELD => 'cast'];
    FakeTmdb::inject('{"id":998001,"title":"Feature","genres":[{"id":998002,"name":"New genre"}],"credits":{"cast":[{"id":998003,"name":"New person"}]}}');
}

it('skips forbidden supporting entries without publishing them', function () {
    safetyRelations($this->settings);
    $elements = Craft::$app->getElements();
    $deny = static function (AuthorizationCheckEvent $event) {
        if ($event->element instanceof Entry && $event->element->sectionId !== Seeder::moviesSectionId()) {
            $event->authorized = false;
        }
    };
    $elements->on(Elements::EVENT_AUTHORIZE_SAVE, $deny);
    try {
        $token = safetySubmit()->data['jobId'];
        safetyJobs($this->queue)[0]->execute($this->queue);
        expect(LinkRecord::find()->where(['tmdbId' => [998002, 998003]])->count())->toBe(0);
        expect(safetyStatus($token))->toMatchArray(['state' => 'imported', 'reason' => 'warnings']);
    } finally {
        $elements->off(Elements::EVENT_AUTHORIZE_SAVE, $deny);
    }
});

it('does not leave enabled people or genres behind when their link insert fails', function () {
    safetyRelations($this->settings);
    $stop = static function (yii\base\ModelEvent $event) {
        if ($event->sender->type !== LinkRecord::TYPE_MOVIE) {
            $event->isValid = false;
        }
    };
    Event::on(LinkRecord::class, LinkRecord::EVENT_BEFORE_INSERT, $stop);
    try {
        safetySubmit();
        safetyJobs($this->queue)[0]->execute($this->queue);
        expect(Entry::find()->title(['New genre', 'New person'])->status(null)->exists())->toBeFalse();
    } finally {
        Event::off(LinkRecord::class, LinkRecord::EVENT_BEFORE_INSERT, $stop);
    }
});

it('does not adopt a linked person or genre from a different destination', function () {
    safetyRelations($this->settings);
    $other = Seeder::movieEntry('Not the actor');
    foreach ([998002 => 'genre', 998003 => 'person'] as $source => $kind) {
        LinkRecord::write($source, $other->id, $kind, $other->siteId);
    }
    $result = Plugin::$plugin->getImport()->import(998001);
    expect($result->warnings)->toHaveCount(2);
    $movie = Entry::find()->id($result->elementId)->status(null)->one();
    expect($movie->getFieldValue(Seeder::PEOPLE_CAST_FIELD)->ids())->toBe([])
        ->and($movie->getFieldValue(Seeder::GENRES_FIELD)->ids())->toBe([]);
});

it('loads the serialized refresh through the real Craft DB queue', function () {
    Craft::$app->set('queue', $this->priorQueue);
    $queue = Craft::$app->getQueue();
    $entry = Seeder::movieEntry('Before refresh');
    Seeder::movieLink(998001, $entry->id);
    $queueId = null;
    $capture = static function (\yii\queue\PushEvent $event) use (&$queueId) {
        if ($event->job instanceof ImportMovieJob) {
            $queueId = $event->id;
        }
    };
    $queue->on(\yii\queue\Queue::EVENT_AFTER_PUSH, $capture);
    try {
        $token = safetySubmit(true)->data['jobId'];
        expect(safetyStatus($token)['state'])->toBe('pending');
        expect($queueId)->not->toBeNull();
        expect($queue->executeJob((string)$queueId))->toBeTrue();
        expect(safetyStatus($token)['state'])->toBe('imported');
        expect(Entry::find()->id($entry->id)->status(null)->one()->title)->toBe('New movie');
    } finally {
        $queue->off(\yii\queue\Queue::EVENT_AFTER_PUSH, $capture);
    }
});

it('does not report a canceled queue push as accepted', function () {
    Craft::$app->set('queue', $this->priorQueue);
    $queue = Craft::$app->getQueue();
    $cancel = static function (\yii\queue\PushEvent $event) {
        $event->handled = true;
    };
    $queue->on(\yii\queue\Queue::EVENT_BEFORE_PUSH, $cancel);
    try {
        expect(safetySubmit()->statusCode)->toBe(400);
        $attempt = \tinch\movieimporter\records\ImportAttempt::findOne(['tmdbId' => 998001]);
        expect($attempt->state)->toBe('failed');
    } finally {
        $queue->off(\yii\queue\Queue::EVENT_BEFORE_PUSH, $cancel);
    }
});

it('keeps approval bound to the film shown at preview time', function () {
    $entry = Seeder::movieEntry('Reviewed');
    $link = Seeder::movieLink(998001, $entry->id);
    $review = safetyReview();
    expect($review)->toBeString();
    $replacement = Seeder::movieEntry('Replacement');
    $link->elementId = $replacement->id;
    $link->save();
    expect(safetySubmit(true, $review)->statusCode)->toBe(400);
    expect(safetyJobs($this->queue))->toBe([]);
});

it('rejects an import begun without an active actor', function () {
    Craft::$app->getUser()->setIdentity(null);
    expect(safetySubmit()->statusCode)->toBe(400);
    expect(safetyJobs($this->queue))->toBe([]);
});

it('rejects a mismatched source before creating any movie, person or genre', function () {
    safetyRelations($this->settings);
    FakeTmdb::inject('{"id":998002,"title":"Wrong film","genres":[{"id":998002,"name":"New genre"}],"credits":{"cast":[{"id":998003,"name":"New person"}]}}');
    $token = safetySubmit()->data['jobId'];
    expect(fn() => safetyJobs($this->queue)[0]->execute($this->queue))->toThrow(RuntimeException::class);
    expect(safetyStatus($token)['state'])->toBe('failed');
    expect(LinkRecord::find()->where(['tmdbId' => [998001, 998002, 998003]])->exists())->toBeFalse();
    expect(Entry::find()->title(['Wrong film', 'New genre', 'New person'])->status(null)->exists())->toBeFalse();
});

it('expires a lost delivery before a late worker can act on it', function () {
    $token = safetySubmit()->data['jobId'];
    \tinch\movieimporter\records\ImportAttempt::updateAll([
        'dateCreated' => craft\helpers\Db::prepareDateForDb(new DateTimeImmutable('-2 days')),
    ], ['uid' => $token]);
    expect(safetyStatus($token))->toMatchArray(['state' => 'failed', 'reason' => 'expired']);
    safetyJobs($this->queue)[0]->execute($this->queue);
    expect(LinkRecord::findOne(['tmdbId' => 998001]))->toBeNull();
});

it('preserves an explicit legacy file override when a UID was saved in project config', function () {
    $this->settings->defaultSectionUid = Craft::$app->getEntries()->getSectionById(Seeder::genresSectionId())->uid;
    $this->settings->defaultEntryTypeUid = Craft::$app->getEntries()->getSectionById(Seeder::genresSectionId())->getEntryTypes()[0]->uid;
    $config = Craft::$app->getConfig();
    Craft::$app->set('config', new class extends \craft\services\Config {
        public function getConfigFromFile(string $filename): array
        {
            return ['defaultSectionId' => Seeder::moviesSectionId(), 'defaultEntryTypeHandle' => Seeder::moviesEntryTypeHandle()];
        }
    });
    try {
        $settings = $this->settings->resolved();
        expect($settings->defaultSectionId)->toBe(Seeder::moviesSectionId());
        expect($settings->defaultEntryTypeHandle)->toBe(Seeder::moviesEntryTypeHandle());
    } finally {
        Craft::$app->set('config', $config);
    }
});

it('refuses a second delivery while a worker owns the request and identifies an interrupted worker', function () {
    $token = safetySubmit()->data['jobId'];
    $attempt = \tinch\movieimporter\records\ImportAttempt::findOne(['uid' => $token]);
    expect($attempt->claim())->toBeTrue();
    expect(safetyStatus($token))->toBe(['state' => 'pending']);
    safetyJobs($this->queue)[0]->execute($this->queue);
    expect(LinkRecord::findOne(['tmdbId' => 998001]))->toBeNull();
    $attempt::updateAll(['dateUpdated' => craft\helpers\Db::prepareDateForDb(new DateTimeImmutable('-2 days'))], ['uid' => $token]);
    expect(safetyStatus($token))->toMatchArray(['state' => 'failed', 'reason' => 'interrupted']);
});

it('does not reveal an attempt to another actor with the same import rights', function () {
    $token = safetySubmit()->data['jobId'];
    $other = clone Craft::$app->getUser()->getIdentity();
    $other->id = 998008;
    Craft::$app->getUser()->setIdentity($other);
    expect(safetyStatus($token))->toBe(['state' => 'unknown']);
});

it('requires create rights for a new entry and peer rights for the actual existing entry', function () {
    $owner = Craft::$app->getUser()->getIdentity();
    $editor = new class extends User {
        public array $grants = [];
        public function can(string $permission): bool
        {
            return in_array($permission, $this->grants, true);
        }
        public function getStatus(): ?string
        {
            return User::STATUS_ACTIVE;
        }
    };
    $editor->id = 998009;
    $section = Craft::$app->getEntries()->getSectionById(Seeder::moviesSectionId());
    $editor->grants = ['accessCp', 'accessPlugin-movie-importer', "saveEntries:$section->uid", "viewEntries:$section->uid"];
    $target = \tinch\movieimporter\services\ImportAccess::target($this->settings, null);
    expect(\tinch\movieimporter\services\ImportAccess::writable($target, $editor))->toBeFalse();
    $editor->grants[] = "createEntries:$section->uid";
    expect(\tinch\movieimporter\services\ImportAccess::writable($target, $editor))->toBeTrue();
    $entry = Seeder::movieEntry('Other editor');
    $entry->setAuthor($owner);
    Craft::$app->getElements()->saveElement($entry);
    Seeder::movieLink(998001, $entry->id);
    Craft::$app->getUser()->setIdentity($editor);
    expect(safetyReview())->toBeNull();
    expect(safetySubmit(true)->statusCode)->toBe(400);
    $editor->grants[] = "viewPeerEntries:$section->uid";
    expect(safetyReview())->toBeNull();
    $editor->grants[] = "savePeerEntries:$section->uid";
    expect(safetyReview())->toBeString();
});

it('keeps a deleted target from turning a refresh into a new movie', function () {
    $entry = Seeder::movieEntry('Removed');
    Seeder::movieLink(998001, $entry->id);
    $token = safetySubmit(true)->data['jobId'];
    Craft::$app->getElements()->deleteElement($entry);
    safetyJobs($this->queue)[0]->execute($this->queue);
    expect(safetyStatus($token))->toMatchArray(['state' => 'failed', 'reason' => 'conflict']);
    expect(Entry::find()->title('New movie')->status(null)->exists())->toBeFalse();
});

it('refuses an import if the primary site changed since the page was opened', function () {
    $controller = new ImportController('import', Plugin::$plugin);
    $controller->request = new FakeRequest(bodyParams: ['tmdbId' => 998001, 'primarySiteId' => '999999']);
    $controller->response = new craft\web\Response();
    expect($controller->actionIndex()->statusCode)->toBe(400);
    expect(safetyJobs($this->queue))->toBe([]);
});

it('blocks a live link outside the entry query instead of claiming it for a new movie', function () {
    $actorId = Craft::$app->getUser()->getId();
    Seeder::movieLink(998001, $actorId);
    expect(safetySubmit()->statusCode)->toBe(400);
    expect(safetyJobs($this->queue))->toBe([]);
    expect(Plugin::$plugin->getImport()->import(998001)->isSuccess())->toBeFalse();
    expect(LinkRecord::findOne(['tmdbId' => 998001])->elementId)->toBe($actorId);
});

it('still permits an explicit new import after a movie was trashed', function () {
    $old = Seeder::movieEntry('Old');
    Seeder::movieLink(998001, $old->id);
    Craft::$app->getElements()->deleteElement($old);
    $token = safetySubmit()->data['jobId'];
    safetyJobs($this->queue)[0]->execute($this->queue);
    expect(safetyStatus($token)['state'])->toBe('imported');
    expect(LinkRecord::findOne(['tmdbId' => 998001])->elementId)->not->toBe($old->id);
});

function safetyHistory(): array
{
    $page = new class('default', Plugin::$plugin) extends \tinch\movieimporter\controllers\DefaultController {
        public function renderTemplate(string $template, array $variables = [], ?string $templateMode = null): \yii\web\Response
        {
            return new craft\web\Response(['data' => $variables['recentImports'] ?? []]);
        }
    };
    $view = Craft::$app->getView();
    $bundles = $view->assetBundles;
    try {
        return $page->actionIndex()->data;
    } finally {
        // Do not ask a later console test to render control panel assets.
        $view->assetBundles = $bundles;
    }
}

it('recovers the most recent request on reload without revealing tokens or submitting again', function () {
    $token = safetySubmit()->data['jobId'];
    $pending = safetyHistory()[0] ?? [];
    expect($pending)->toMatchArray(['tmdbId' => 998001, 'state' => 'pending']);
    expect(json_encode($pending))->not->toContain($token);
    safetyJobs($this->queue)[0]->execute($this->queue);
    $saved = safetyHistory()[0];
    expect($saved)->toMatchArray(['state' => 'imported', 'title' => 'New movie']);
    expect($saved['editUrl'])->not->toBeEmpty();
    $refresh = safetySubmit(true)->data['jobId'];
    $history = array_filter(safetyHistory(), fn($row) => $row['tmdbId'] === 998001);
    expect($history)->toHaveCount(1);
    expect($history[0]['state'])->toBe('pending');
    FakeTmdb::injectResponses([new Response(404)]);
    safetyJobs($this->queue)[1]->execute($this->queue);
    expect(safetyHistory()[0]['state'])->toBe('nothing-imported');
    expect(safetyJobs($this->queue))->toHaveCount(2);
    $other = clone Craft::$app->getUser()->getIdentity();
    $other->id = 998008;
    Craft::$app->getUser()->setIdentity($other);
    expect(safetyHistory())->toBe([]);
});

it('never links a deleted movie from the recent imports table', function () {
    safetySubmit();
    safetyJobs($this->queue)[0]->execute($this->queue);
    $id = LinkRecord::findOne(['tmdbId' => 998001])->elementId;
    Craft::$app->getElements()->deleteElementById($id);
    $row = safetyHistory()[0] ?? [];
    expect($row)->toMatchArray(['state' => 'unknown', 'editUrl' => null, 'title' => null]);
});

it('does not trust cached permissions after another process revoked save access', function () {
    $token = safetySubmit()->data['jobId'];
    $permissions = Craft::$app->getUserPermissions();
    $probe = new class extends \craft\services\UserPermissions {
        public bool $stale = true;

        public function reset(): void
        {
            $this->stale = false;
        }
    };
    Craft::$app->set('userPermissions', $probe);
    $elements = Craft::$app->getElements();
    $authorize = static function (AuthorizationCheckEvent $event) use ($probe) {
        $event->authorized = $probe->stale;
    };
    $elements->on(Elements::EVENT_AUTHORIZE_SAVE, $authorize);
    try {
        safetyJobs($this->queue)[0]->execute($this->queue);
        expect(safetyStatus($token)['state'])->toBe('failed');
        expect(LinkRecord::findOne(['tmdbId' => 998001]))->toBeNull();
    } finally {
        $elements->off(Elements::EVENT_AUTHORIZE_SAVE, $authorize);
        Craft::$app->set('userPermissions', $permissions);
    }
});

it('explains each mapped supporting section missing from the primary site only once', function () {
    safetyRelations($this->settings);
    $this->settings->relationMap[Seeder::GENRES_FIELD_ALT] = 'genre';
    $sections = [
        Craft::$app->getEntries()->getSectionById(Seeder::genresSectionId()),
        Craft::$app->getEntries()->getSectionById(Seeder::peopleSectionId()),
    ];
    $original = array_map(fn($section) => $section->getSiteSettings(), $sections);
    try {
        foreach ($sections as $section) {
            $section->setSiteSettings([]);
        }
        $result = Plugin::$plugin->getImport()->import(998001);
        expect(array_unique($result->warnings))->toHaveCount(2);
        expect($result->warnings[0])->toContain('genre section');
        expect($result->warnings[1])->toContain('people section');
        expect(\tinch\movieimporter\services\ImportAccess::siteWarnings($this->settings))->toBe($result->warnings);
        expect(LinkRecord::find()->where(['tmdbId' => [998002, 998003]])->exists())->toBeFalse();
        $this->settings->relationMap = [];
        expect(\tinch\movieimporter\services\ImportAccess::siteWarnings($this->settings))->toBe([]);
    } finally {
        foreach ($sections as $i => $section) {
            $section->setSiteSettings($original[$i]);
        }
    }
});

it('keeps the original link, entry, and revisions intact when the refresh link fails', function () {
    $entry = Seeder::movieEntry('Preserved');
    $link = Seeder::movieLink(998001, $entry->id);
    $revisions = Entry::find()->revisionOf($entry->id)->status(null)->ids();
    $token = safetySubmit(true)->data['jobId'];
    $reject = static function (\yii\base\ModelEvent $event) {
        $event->isValid = false;
    };
    Event::on(LinkRecord::class, LinkRecord::EVENT_BEFORE_UPDATE, $reject);
    try {
        expect(fn() => safetyJobs($this->queue)[0]->execute($this->queue))->toThrow(RuntimeException::class);
    } finally {
        Event::off(LinkRecord::class, LinkRecord::EVENT_BEFORE_UPDATE, $reject);
    }
    expect(safetyStatus($token)['state'])->toBe('failed');
    expect(LinkRecord::findOne($link->id)->elementId)->toBe($entry->id);
    expect(Entry::find()->id($entry->id)->status(null)->one()->title)->toBe('Preserved');
    expect(Entry::find()->revisionOf($entry->id)->status(null)->ids())->toBe($revisions);
});

/** Look only at plugin-authored log messages, separate from host and DB tracing. */
function safetyDiagnostics(): string
{
    $lines = [];
    foreach (Craft::getLogger()->messages as [$message, , $category]) {
        if (is_string($message) && str_starts_with($category, 'tinch\\movieimporter')) {
            $lines[] = $message;
        }
    }
    return implode("\n", $lines);
}

it('keeps private TMDB diagnostics out of service, queue, status and plugin logs', function () {
    $token = safetySubmit()->data['jobId'];
    $bad = static fn() => new Response(401, [], '{"status_message":"PRIVATE_SENTINEL SQL /private/path"}');
    FakeTmdb::injectResponses([$bad(), $bad()]);
    $result = Plugin::$plugin->getImport()->import(998001);
    expect($result->error)->not->toContain('PRIVATE_SENTINEL');
    try {
        safetyJobs($this->queue)[0]->execute($this->queue);
        $this->fail('Expected the queue to record the failure');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->not->toContain('PRIVATE_SENTINEL');
    }
    expect(safetyStatus($token)['state'])->toBe('failed');
    expect(json_encode(safetyStatus($token)))->not->toContain('PRIVATE_SENTINEL');
    expect(safetyDiagnostics())->toContain('stage=movie', 'reason=configuration', 'tmdbId=998001', $token)
        ->not->toContain('PRIVATE_SENTINEL');
});

it('does not forward custom field validation messages to the importer', function () {
    $reject = static function ($event) {
        $event->sender->addError('title', 'PRIVATE_VALIDATION /private/path SQL');
        $event->isValid = false;
    };
    Event::on(Entry::class, Entry::EVENT_BEFORE_VALIDATE, $reject);
    try {
        $result = Plugin::$plugin->getImport()->import(998001);
        expect($result->error)->toContain('validation')->not->toContain('PRIVATE_VALIDATION');
        expect(safetyDiagnostics())->toContain('reason=validation')->not->toContain('PRIVATE_VALIDATION');
    } finally {
        Event::off(Entry::class, Entry::EVENT_BEFORE_VALIDATE, $reject);
    }
});

it('protects queue failures while claiming an attempt', function () {
    $token = safetySubmit()->data['jobId'];
    $job = safetyJobs($this->queue)[0];
    $reject = static function () {
        throw new RuntimeException('PRIVATE_CLAIM /private/path SQL');
    };
    Event::on(\tinch\movieimporter\records\ImportAttempt::class, \yii\db\BaseActiveRecord::EVENT_AFTER_FIND, $reject);
    try {
        try {
            $job->execute($this->queue);
            $this->fail('Expected a failed claim');
        } catch (RuntimeException $e) {
            expect($e->getMessage())->not->toContain('PRIVATE_CLAIM');
        }
    } finally {
        Event::off(\tinch\movieimporter\records\ImportAttempt::class, \yii\db\BaseActiveRecord::EVENT_AFTER_FIND, $reject);
    }
    expect(safetyStatus($token)['state'])->toBe('pending');
});

it('keeps upstream names and optional validation details out of worker logs', function () {
    safetyRelations($this->settings);
    FakeTmdb::inject('{"id":998001,"title":"Feature","genres":[{"id":998002,"name":"PRIVATE_GENRE"}]}');
    $reject = static function ($event) {
        if ($event->sender->sectionId === Seeder::genresSectionId()) {
            $event->sender->addError('title', 'PRIVATE_OPTIONAL /private/path SQL');
            $event->isValid = false;
        }
    };
    Event::on(Entry::class, Entry::EVENT_BEFORE_VALIDATE, $reject);
    try {
        $token = safetySubmit()->data['jobId'];
        safetyJobs($this->queue)[0]->execute($this->queue);
        expect(safetyStatus($token))->toMatchArray(['state' => 'imported', 'reason' => 'warnings']);
        $details = \tinch\movieimporter\records\ImportAttempt::findOne(['uid' => $token])->warningDetails;
        expect($details)->toContain('genres');
        expect($details . json_encode(safetyStatus($token)))->not->toContain('PRIVATE_OPTIONAL', 'PRIVATE_GENRE');
        expect(safetyDiagnostics())->toContain('stage=genres', $token)
            ->not->toContain('PRIVATE_OPTIONAL', 'PRIVATE_GENRE');
    } finally {
        Event::off(Entry::class, Entry::EVENT_BEFORE_VALIDATE, $reject);
    }
});

it('refreshes an enabled movie with the selected artwork policy and preserves manual relations and missing text', function ($policy) {
    $this->settings->artworkPolicy = $policy;
    $files = FakeImages::snapshot();
    try {
        safetyRelations($this->settings);
        $this->settings->movieMap = [Seeder::TEXT_FIELD => 'tagline'];
        $this->settings->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
        $this->settings->personImageFieldHandle = Seeder::HEADSHOT_FIELD;
        $detail = [
            'id' => 998001, 'title' => 'Original film', 'poster_path' => '/poster.png',
            'genres' => [['id' => 998002, 'name' => 'Imported genre']],
            'credits' => ['cast' => [['id' => 998003, 'name' => 'Imported person', 'profile_path' => '/profile.png']]],
        ];
        FakeTmdb::inject(json_encode($detail));
        FakeTmdb::injectConfig();
        FakeImages::inject(
            FakeImages::pngResponse(),
            FakeImages::pngResponse(),
        );
        $token = safetySubmit()->data['jobId'];
        safetyJobs($this->queue)[0]->execute($this->queue);
        expect(safetyStatus($token)['state'])->toBe('imported');
        $load = static function (int $id, string $type): Entry {
            $link = LinkRecord::findOne(['tmdbId' => $id, 'type' => $type]);
            return Entry::find()->id($link->elementId)->status(null)->one();
        };
        $movie = $load(998001, LinkRecord::TYPE_MOVIE);
        $person = $load(998003, LinkRecord::TYPE_PERSON);
        $genre = $load(998002, LinkRecord::TYPE_GENRE);
        expect($movie->enabled)->toBeFalse()->and($person->enabled)->toBeTrue()->and($genre->enabled)->toBeTrue();
        $poster = $movie->getFieldValue(Seeder::IMG_POSTER_FIELD)->ids();
        $profile = $person->getFieldValue(Seeder::HEADSHOT_FIELD)->ids();
        expect($poster)->toHaveCount(1)->and($profile)->toHaveCount(1)->not->toBe($poster);

        // Swap the files manually and add a disabled, unlinked genre.
        $manual = new Entry();
        $manual->sectionId = $genre->sectionId;
        $manual->typeId = $genre->typeId;
        $manual->siteId = $genre->siteId;
        $manual->enabled = false;
        $manual->title = 'Editorial genre';
        expect(Craft::$app->getElements()->saveElement($manual))->toBeTrue();
        $movie->enabled = true;
        $movie->title = 'Manual title';
        $movie->setFieldValue(Seeder::TEXT_FIELD, 'Keep this copy');
        $movie->setFieldValue(Seeder::IMG_POSTER_FIELD, $profile);
        $movie->setFieldValue(Seeder::GENRES_FIELD, [$manual->id, $genre->id]);
        $person->setFieldValue(Seeder::HEADSHOT_FIELD, $poster);
        expect(Craft::$app->getElements()->saveElement($person))->toBeTrue();
        expect(Craft::$app->getElements()->saveElement($movie))->toBeTrue();
        expect($load(998003, LinkRecord::TYPE_PERSON)->getFieldValue(Seeder::HEADSHOT_FIELD)->ids())->toBe($poster);
        expect($load(998001, LinkRecord::TYPE_MOVIE)->getFieldValue(Seeder::IMG_POSTER_FIELD)->ids())->toBe($profile);

        $detail['title'] = 'Updated film';
        $detail['poster_path'] = '/changed.png';
        $detail['credits']['cast'][0]['profile_path'] = '/changed-profile.png';
        FakeTmdb::inject(json_encode($detail));
        FakeImages::inject(...($policy === 'refresh' ? [FakeImages::pngResponse(), FakeImages::pngResponse()] : []));
        $token = safetySubmit(true)->data['jobId'];
        safetyJobs($this->queue)[1]->execute($this->queue);
        expect(safetyStatus($token)['state'])->toBe('imported');
        $updated = $load(998001, LinkRecord::TYPE_MOVIE);
        expect($updated->id)->toBe($movie->id)->and($updated->enabled)->toBeTrue()
            ->and($updated->title)->toBe('Updated film')
            ->and($updated->getFieldValue(Seeder::TEXT_FIELD))->toBe('Keep this copy')
            ->and($updated->getFieldValue(Seeder::GENRES_FIELD)->status(null)->ids())->toContain($manual->id, $genre->id);
        $nowPoster = $updated->getFieldValue(Seeder::IMG_POSTER_FIELD)->ids();
        $nowProfile = $load(998003, LinkRecord::TYPE_PERSON)->getFieldValue(Seeder::HEADSHOT_FIELD)->ids();
        if ($policy === 'refresh') {
            expect(FakeImages::requestedUrls())->toHaveCount(2)
                ->and($nowPoster)->toHaveCount(1)->not->toBe($poster)->not->toBe($profile)
                ->and($nowProfile)->toHaveCount(1)->not->toBe($poster)->not->toBe($profile);
        } else {
            expect($nowPoster)->toBe($policy === 'preserve' ? $profile : $poster)
                ->and($nowProfile)->toBe($policy === 'preserve' ? $poster : $profile)
                ->and(FakeImages::requestedUrls())->toBe([]);
        }
    } finally {
        FakeImages::removeNewFixtures($files);
    }
})->with(['reuse', 'refresh', 'preserve']);

it('shares one configuration failure across artwork and recovers in the next job on the same worker', function () {
    $this->settings->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster', Seeder::IMG_BACKDROP_FIELD => 'backdrop'];
    $files = FakeImages::snapshot();
    $movie = new Response(200, [], '{"id":998001,"title":"Movie","poster_path":"/p.jpg","backdrop_path":"/b.jpg"}');
    $history = [];
    FakeTmdb::injectResponses([$movie, new Response(503), $movie, new Response(200, [],
        '{"images":{"secure_base_url":"https://image.tmdb.org/t/p/","poster_sizes":["original"],"backdrop_sizes":["original"]}}')], $history);
    $config = new tinch\movieimporter\tmdb\TmdbConfig(Plugin::$plugin->getTmdb());
    Plugin::$plugin->set('tmdbConfig', $config);
    FakeImages::inject(FakeImages::pngResponse(), FakeImages::pngResponse());
    try {
        foreach ([false, true] as $i => $refresh) {
            $token = safetySubmit($refresh)->data['jobId'];
            safetyJobs($this->queue)[$i]->execute($this->queue);
            expect($history)->toHaveCount(2 * ($i + 1))
                ->and(safetyStatus($token)['state'])->toBe('imported');
            $map = LinkRecord::importedElementIds([998001], 'poster', Craft::$app->getSites()->getPrimarySite()->id);
            expect(isset($map[998001]))->toBe($refresh);
        }
    } finally {
        FakeImages::removeNewFixtures($files);
    }
});

it('keeps detail recovery within a single claim and never retries a saved movie', function (bool $recover) {
    $token = safetySubmit()->data['jobId'];
    $job = safetyJobs($this->queue)[0];
    $history = [];
    FakeTmdb::injectResponses([new Response(503), new Response(503),
        $recover ? new Response(200, [], '{"id":998001,"title":"Recovered"}') : new Response(503)], $history);
    expect($job->getTtr())->toBe(300)->and($job->canRetry(1, new RuntimeException()))->toBeFalse();
    if ($recover) {
        $job->execute($this->queue);
    } else {
        expect(fn() => $job->execute($this->queue))->toThrow(RuntimeException::class);
        expect(safetyStatus($token)['reason'])->toBe('unavailable');
    }
    unserialize(serialize($job))->execute($this->queue);
    expect(safetyStatus($token)['state'])->toBe($recover ? 'imported' : 'failed')
        ->and($history)->toHaveCount(3)
        ->and((int)Entry::find()->title('Recovered')->status(null)->count())->toBe((int)$recover)
        ->and(safetyDiagnostics())->toContain('stage=movie-retry', 'attempt=2', 'attempt=3', $token);
})->with([true, false]);

it('preserves the terminal TMDB category and safe retry delay through queue status', function (int $code, string $reason) {
    $token = safetySubmit()->data['jobId'];
    $job = safetyJobs($this->queue)[0];
    $history = [];
    $response = new Response($code, ['Retry-After' => '90'], '{"message":"PRIVATE_SENTINEL"}');
    FakeTmdb::injectResponses([$response, $response], $history);
    $manual = Plugin::$plugin->getImport()->import(998001);
    expect($manual->reason)->toBe($reason)->and($manual->retryAfter)->toBe(in_array($code, [429, 503]) ? 90 : null);
    expect(fn() => $job->execute($this->queue))->toThrow(RuntimeException::class);
    $status = safetyStatus($token);
    expect($status['reason'])->toBe($reason)->and($history)->toHaveCount(2)
        ->and($status['error'])->not->toContain('PRIVATE_SENTINEL')
        ->and(LinkRecord::findOne(['tmdbId' => 998001]))->toBeNull();
    if (in_array($code, [429, 503])) {
        expect($status['retryAfter'])->toBeBetween(88, 90)->and($status['error'])->toContain('seconds');
    }
})->with([[401, 'configuration'], [429, 'throttled'], [503, 'unavailable'], [200, 'invalid-response']]);

it('stops optional downloads when a slow profile consumes the artwork window', function () {
    safetyRelations($this->settings);
    $this->settings->personImageFieldHandle = Seeder::HEADSHOT_FIELD;
    $token = safetySubmit()->data['jobId'];
    $job = new class extends ImportMovieJob {
        public int $ms = 0;
        protected function createBudget(): tinch\movieimporter\services\ImportBudget
        {
            return new tinch\movieimporter\services\ImportBudget(fn() => $this->ms);
        }
    };
    $job->tmdbId = 998001;
    $job->attemptUid = $token;
    $files = FakeImages::snapshot();
    try {
        FakeTmdb::injectConfig();
        FakeTmdb::inject('{"id":998001,"title":"Slow","credits":{"cast":[{"id":998003,"name":"One","profile_path":"/one.jpg"},{"id":998004,"name":"Two","profile_path":"/two.jpg"}]}}');
        FakeImages::inject(function () use ($job) {
            $job->ms = 235000;
            return FakeImages::pngResponse();
        }, FakeImages::pngResponse());
        $job->execute($this->queue);
        $job->execute($this->queue);
        expect(FakeImages::requestedUrls())->toHaveCount(1)
            ->and(safetyStatus($token)['state'])->toBe('imported')
            ->and(safetyStatus($token)['reason'])->toBe('warnings')
            ->and(safetyStatus($token)['warningSummary'])->toContain('Mitest Headshot')
            ->and((int)LinkRecord::find()->where(['type' => 'person', 'tmdbId' => [998003, 998004]])->count())->toBe(2)
            ->and((int)Entry::find()->title('Slow')->status(null)->count())->toBe(1);
    } finally {
        FakeImages::removeNewFixtures($files);
    }
});

it('keeps partial import guidance identical in status and recent history', function ($code, $action) {
    if ($code === 'images') {
        $this->settings->imageMap = [Seeder::IMG_LOGO_FIELD => 'logo'];
        FakeTmdb::injectConfig();
        FakeImages::inject(new Response(503, [], 'PRIVATE_DOWNLOAD'));
        FakeTmdb::inject('{"id":998001,"title":"Feature","images":{"logos":[{"file_path":"/logo.png","iso_639_1":"en"}]}}');
    } elseif ($code === 'collision') {
        safetyRelations($this->settings);
        $entry = new Entry();
        $entry->sectionId = Seeder::peopleSectionId();
        $entry->typeId = Craft::$app->getEntries()->getSectionById($entry->sectionId)->getEntryTypes()[0]->id;
        $entry->title = 'PRIVATE_NAME';
        expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
        FakeTmdb::inject('{"id":998001,"title":"Feature","credits":{"cast":[{"id":998003,"name":"PRIVATE_NAME"}]}}');
    } else {
        $this->settings->relationMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];
    }
    $token = safetySubmit()->data['jobId'];
    safetyJobs($this->queue)[0]->execute($this->queue);
    $live = safetyStatus($token);
    expect($live)->toMatchArray(['state' => 'imported', 'reason' => 'warnings', 'warningCodes' => [$code]]);
    expect($live['editUrl'])->not->toBeEmpty();
    expect($live['warningSummary'])->toContain($action);
    expect(safetyHistory()[0])->toMatchArray(array_intersect_key($live, array_flip([
        'state', 'reason', 'editUrl', 'warningSummary', 'warningCodes',
    ])));
    $details = \tinch\movieimporter\records\ImportAttempt::findOne(['uid' => $token])->warningDetails;
    expect($details . json_encode($live))->not->toContain('PRIVATE_');
})->with([['images', 'Mitest Image Logo'], ['collision', 'same name'], ['people', 'People']]);

it('keeps optional missing logos quiet on both surfaces', function () {
    $this->settings->imageMap = [Seeder::IMG_LOGO_FIELD => 'logo'];
    $token = safetySubmit()->data['jobId'];
    safetyJobs($this->queue)[0]->execute($this->queue);
    foreach ([safetyStatus($token), safetyHistory()[0]] as $row) {
        expect($row['state'])->toBe('imported');
        expect($row)->not->toHaveKey('warningCodes')->not->toHaveKey('warningSummary');
    }
});

it('keeps multiple warning groups and local labels visible after a key disappears', function () {
    $this->settings->relationMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];
    $this->settings->movieMap = [Seeder::IMG_LOGO_FIELD => 'tagline'];
    FakeTmdb::inject('{"id":998001,"title":"Feature","tagline":"PRIVATE_TAGLINE"}');
    $token = safetySubmit()->data['jobId'];
    safetyJobs($this->queue)[0]->execute($this->queue);
    $this->settings->apiKey = '';
    foreach ([safetyStatus($token), safetyHistory()[0]] as $row) {
        expect($row['warningCodes'])->toBe(['fields', 'people']);
        expect($row['warningSummary'])->toContain('Mitest Image Logo', 'Mitest People Cast')
            ->not->toContain('PRIVATE_TAGLINE');
    }
});

it('stops before publishing supporting entries when the editor is suspended during the detail request', function () {
    safetyRelations($this->settings);
    $token = safetySubmit()->data['jobId'];
    FakeTmdb::injectResponses([static function () {
        Craft::$app->getDb()->createCommand()->update('{{%users}}', ['suspended' => true], ['id' => Craft::$app->getUser()->getId()])->execute();
        return new Response(200, [], '{"id":998001,"title":"Feature","genres":[{"id":998002,"name":"New genre"}],"credits":{"cast":[{"id":998003,"name":"New person"}]}}');
    }]);
    safetyJobs($this->queue)[0]->execute($this->queue);
    expect(safetyStatus($token))->toMatchArray(['state' => 'failed', 'reason' => 'permission'])
        ->and(LinkRecord::find()->where(['tmdbId' => [998001, 998002, 998003]])->exists())->toBeFalse();
});

it('rechecks the uploader after receiving the image bytes', function () {
    $files = FakeImages::snapshot();
    $this->settings->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    FakeTmdb::inject('{"id":998001,"title":"Feature","poster_path":"/poster.png"}');
    FakeTmdb::injectConfig();
    FakeImages::inject(static function () {
        Craft::$app->getDb()->createCommand()->update('{{%users}}', ['suspended' => true], ['id' => Craft::$app->getUser()->getId()])->execute();
        return FakeImages::pngResponse();
    });
    try {
        $token = safetySubmit()->data['jobId'];
        safetyJobs($this->queue)[0]->execute($this->queue);
        expect(FakeImages::requestedUrls())->toHaveCount(1)
            ->and(safetyStatus($token))->toMatchArray(['state' => 'failed', 'reason' => 'permission'])
            ->and(LinkRecord::find()->where(['tmdbId' => 998001])->exists())->toBeFalse()
            ->and(FakeImages::snapshot())->toBe($files);
    } finally {
        FakeImages::removeNewFixtures($files);
    }
});

it('keeps the new owner when an author changes without a timestamp change', function () {
    safetyRelations($this->settings);
    $entry = Seeder::movieEntry('Original');
    Seeder::movieLink(998001, $entry->id);
    $token = safetySubmit(true)->data['jobId'];
    $edition = Craft::$app->getEdition();
    try {
        Craft::$app->setEdition(craft\enums\CmsEdition::Pro);
        $owner = new User(['username' => 'new-owner', 'email' => 'owner@example.test', 'active' => true]);
        expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue();
    } finally {
        Craft::$app->setEdition($edition);
    }
    FakeTmdb::injectResponses([static function () use ($entry, $owner) {
        $db = Craft::$app->getDb();
        $db->createCommand()->delete('{{%entries_authors}}', ['entryId' => $entry->id])->execute();
        $db->createCommand()->insert('{{%entries_authors}}', ['entryId' => $entry->id, 'authorId' => $owner->id, 'sortOrder' => 1])->execute();
        return new Response(200, [], '{"id":998001,"title":"New title","genres":[{"id":998002,"name":"New genre"}]}');
    }]);
    safetyJobs($this->queue)[0]->execute($this->queue);
    $saved = Entry::find()->id($entry->id)->status(null)->one();
    expect(LinkRecord::findOne(['tmdbId' => 998002]))->toBeNull()
        ->and(safetyStatus($token))->toMatchArray(['state' => 'failed', 'reason' => 'conflict'])
        ->and($saved->getAuthorIds())->toBe([$owner->id])->and($saved->title)->toBe('Original');
});

it('keeps a headshot selected by an editor during the download', function () {
    $files = FakeImages::snapshot();
    try {
        safetyRelations($this->settings);
        $this->settings->artworkPolicy = 'preserve';
        $this->settings->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
        $this->settings->personImageFieldHandle = Seeder::HEADSHOT_FIELD;
        FakeTmdb::inject('{"id":998001,"title":"Feature","poster_path":"/poster.png","credits":{"cast":[{"id":998003,"name":"Person","profile_path":"/face.png"}]}}');
        FakeTmdb::injectConfig();
        $edited = false;
        FakeImages::inject(FakeImages::pngResponse(), static function () use (&$edited) {
            $person = Entry::find()->id(LinkRecord::findOne(['tmdbId' => 998003, 'type' => 'person'])->elementId)->one();
            $poster = LinkRecord::findOne(['tmdbId' => 998001, 'type' => 'poster']);
            $person->title = 'Editor credit';
            $person->setFieldValue(Seeder::HEADSHOT_FIELD, [$poster->elementId]);
            $edited = Craft::$app->getElements()->saveElement($person);
            return FakeImages::pngResponse();
        });
        $token = safetySubmit()->data['jobId'];
        safetyJobs($this->queue)[0]->execute($this->queue);
        $person = Entry::find()->id(LinkRecord::findOne(['tmdbId' => 998003, 'type' => 'person'])->elementId)->one();
        $poster = LinkRecord::findOne(['tmdbId' => 998001, 'type' => 'poster']);
        expect($edited)->toBeTrue()
            ->and(LinkRecord::findOne(['tmdbId' => 998003, 'type' => 'profile']))->toBeNull()
            ->and($person->title)->toBe('Editor credit')
            ->and($person->getFieldValue(Seeder::HEADSHOT_FIELD)->ids())->toBe([(int)$poster->elementId])
            ->and(safetyStatus($token)['state'])->toBe('imported');
    } finally {
        FakeImages::removeNewFixtures($files);
    }
});

it('preserves a simultaneous edit during a synchronous PHP re-import', function () {
    $entry = Seeder::movieEntry('Original');
    Seeder::movieLink(998001, $entry->id);
    FakeTmdb::injectResponses([static function () use ($entry) {
        $entry->title = 'Editor title';
        Craft::$app->getElements()->saveElement($entry);
        return new Response(200, [], '{"id":998001,"title":"Remote title"}');
    }]);
    $result = Plugin::$plugin->getImport()->import(998001);
    expect(Entry::find()->id($entry->id)->status(null)->one()->title)->toBe('Editor title')
        ->and($result->isSuccess())->toBeFalse();
});

it('declines an upload if a different editor takes over the movie during transfer', function () {
    $entry = Seeder::movieEntry('Original');
    Seeder::movieLink(998001, $entry->id);
    $files = FakeImages::snapshot();
    safetyRelations($this->settings);
    $this->settings->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    FakeTmdb::inject('{"id":998001,"title":"Feature","poster_path":"/poster.png","genres":[{"id":998002,"name":"New genre"}]}');
    FakeTmdb::injectConfig();
    FakeImages::inject(static function () use ($entry) {
        Craft::$app->getDb()->createCommand()->delete('{{%entries_authors}}', ['entryId' => $entry->id])->execute();
        return FakeImages::pngResponse();
    });
    $deny = static function (AuthorizationCheckEvent $event) use ($entry) {
        if ($event->element instanceof Entry && $event->element->id === $entry->id && !$event->element->getAuthorIds()) {
            $event->authorized = false;
        }
    };
    $elements = Craft::$app->getElements();
    $elements->on(Elements::EVENT_AUTHORIZE_SAVE, $deny);
    try {
        $token = safetySubmit(true)->data['jobId'];
        safetyJobs($this->queue)[0]->execute($this->queue);
        expect(FakeImages::requestedUrls())->toHaveCount(1)
            ->and(safetyStatus($token)['state'])->toBe('failed')
            ->and(LinkRecord::findOne(['tmdbId' => 998002]))->toBeNull()
            ->and(LinkRecord::find()->where(['tmdbId' => 998001, 'type' => 'poster'])->exists())->toBeFalse()
            ->and(FakeImages::snapshot())->toBe($files);
    } finally {
        $elements->off(Elements::EVENT_AUTHORIZE_SAVE, $deny);
        FakeImages::removeNewFixtures($files);
    }
});
