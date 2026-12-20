<?php

namespace tinch\movieimporter\services;

use Closure;
use tinch\movieimporter\tmdb\dto\MovieDetail;
use tinch\movieimporter\tmdb\TmdbClient;
use tinch\movieimporter\tmdb\TmdbTransientException;

/** One monotonic clock per delivery. Never serialize a deadline into the queue. */
final class ImportBudget
{
    public const TTR = 300;
    private const DETAIL_SECONDS = 35;
    private const SAVE_RESERVE = 60;
    private const MAX_ATTEMPTS = 3;
    private readonly int $started;

    public function __construct(
        private readonly ?Closure $clockMs = null,
        private readonly ?Closure $sleepMs = null,
    ) {
        $this->started = $this->now();
    }

    private function now(): int
    {
        return $this->clockMs ? ($this->clockMs)() : intdiv(hrtime(true), 1000000);
    }

    public function allowsArtwork(int $seconds): bool
    {
        return $this->now() - $this->started <= (self::TTR - self::SAVE_RESERVE - $seconds) * 1000;
    }

    /** Retry the read alone. A long cooldown must not tie up a worker or movie lock. */
    public function fetch(callable $read, ?callable $onRetry = null): MovieDetail
    {
        $latestStart = $this->started + (self::DETAIL_SECONDS - TmdbClient::TIMEOUT) * 1000;
        if ($this->now() > $latestStart) {
            throw new TmdbTransientException('Insufficient time for the movie request.');
        }
        for ($attempt = 1; ; $attempt++) {
            try {
                return $read();
            } catch (TmdbTransientException $error) {
                if ($attempt >= self::MAX_ATTEMPTS || $error->retryAfter > 2) {
                    throw $error;
                }
                $delay = max(250 * $attempt, ($error->retryAfter ?? 0) * 1000) + random_int(0, 100);
                $resumeAt = $this->now() + $delay;
                if ($resumeAt > $latestStart) {
                    throw $error;
                }
                if ($this->sleepMs) {
                    ($this->sleepMs)($delay);
                } else {
                    usleep($delay * 1000);
                }
                // A worker signal can interrupt sleep. Never retry early.
                $now = $this->now();
                if ($now < $resumeAt || $now > $latestStart) {
                    throw $error;
                }
                if ($onRetry) {
                    $onRetry($error, $attempt + 1, $delay);
                }
            }
        }
    }
}
