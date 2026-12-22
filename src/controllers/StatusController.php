<?php

namespace tinch\movieimporter\controllers;

use Craft;
use Throwable;
use tinch\movieimporter\models\ImportState;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\ImportAttempt;
use tinch\movieimporter\services\ImportAccess;
use tinch\movieimporter\services\ImportFailure;
use tinch\movieimporter\services\MovieInput;
use yii\web\Response;

class StatusController extends BaseController
{
    // The review table can submit up to 50 independent operations.
    private const MAX_BATCH_SIZE = 50;

    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $items = $this->request->getRequiredBodyParam('items');

        if (!is_array($items) || $items === []) {
            return $this->asFailure(Craft::t('movie-importer', 'A non-empty list of items is required.'));
        }

        $requests = [];
        $statuses = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $tmdbId = MovieInput::id($item['tmdbId'] ?? null);
            if ($tmdbId === null) {
                // Invalid references never shadow a valid sibling or consume its slot.
                $statuses[0] = ['state' => ImportState::UNKNOWN];
                continue;
            }
            $jobId = is_string($item['jobId'] ?? null) ? $item['jobId'] : null;
            $requests[$tmdbId] = $jobId;
            if (count($requests) >= self::MAX_BATCH_SIZE) {
                break;
            }
        }

        return $this->asJson(['statuses' => $statuses + $this->resolveBatch($requests)]);
    }

    /** @param array<int, string|null> $requests */
    private function resolveBatch(array $requests): array
    {
        $statuses = array_fill_keys(array_keys($requests), ['state' => ImportState::UNKNOWN]);
        $actor = Craft::$app->getUser()->getIdentity();
        $tokens = array_filter($requests, static fn($token) => is_string($token)
            && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $token));
        if (!$actor || !$tokens) {
            return $statuses;
        }

        try {
            $attempts = ImportAttempt::visibleTo($actor->id)->andWhere(['uid' => array_values($tokens)])->all();
            $complete = [];
            foreach ($attempts as $attempt) {
                $movie = (int)$attempt->tmdbId;
                if (($tokens[$movie] ?? null) !== $attempt->uid) {
                    continue;
                }
                if ($attempt->state === ImportState::IMPORTED) {
                    $complete[$movie] = $attempt;
                } else {
                    $statuses[$movie] = $attempt->outcome();
                }
            }

            if ($complete) {
                $entries = $this->linkedEntries(array_keys($complete));
                $settings = Plugin::$plugin->getSettings()->resolved();
                foreach ($complete as $movie => $attempt) {
                    $entry = $this->completedEntry($attempt, $entries[$movie] ?? null, $settings, $actor);
                    if ($entry) {
                        $statuses[$movie] = $attempt->outcome() + [
                            'editUrl' => $entry->getCpEditUrl(),
                            'review' => ImportAccess::fingerprint($settings, $entry),
                        ];
                    }
                }
            }
        } catch (Throwable) {
            ImportFailure::report('status', 'unavailable');
        }

        return $statuses;
    }
}
