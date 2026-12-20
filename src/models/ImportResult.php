<?php

namespace tinch\movieimporter\models;

final class ImportResult
{
    public const STATUS_CREATED = 'created';
    public const STATUS_UPDATED = 'updated';
    public const STATUS_NOT_FOUND = 'notFound';
    public const STATUS_FAILED = 'failed';

    /**
     * @param list<string> $warnings
     */
    private function __construct(
        public readonly string $status,
        public readonly ?int $elementId = null,
        public readonly array $warnings = [],
        public readonly ?string $error = null,
        public readonly ?string $reason = null,
        public readonly ?int $retryAfter = null,
    ) {
    }

    public static function created(int $elementId, array $warnings = []): self
    {
        return new self(self::STATUS_CREATED, $elementId, $warnings);
    }

    public static function updated(int $elementId, array $warnings = []): self
    {
        return new self(self::STATUS_UPDATED, $elementId, $warnings);
    }

    public static function notFound(int $tmdbId): self
    {
        return new self(self::STATUS_NOT_FOUND, null, [], "TMDB has no movie with ID {$tmdbId}.", 'not-found');
    }

    public static function failed(string $error, ?string $reason = null, ?int $retryAfter = null): self
    {
        return new self(self::STATUS_FAILED, null, [], $error, $reason, $retryAfter);
    }

    public function isSuccess(): bool
    {
        return in_array($this->status, [self::STATUS_CREATED, self::STATUS_UPDATED], true);
    }
}
