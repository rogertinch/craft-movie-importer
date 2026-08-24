<?php

namespace tinch\movieimporter\models;

final class BulkInputRow
{
    public const KIND_TMDB_ID = 'tmdb-id';
    public const KIND_TITLE = 'title';
    public const KIND_INVALID = 'invalid';

    public function __construct(
        public readonly string $key,
        public readonly int $line,
        public readonly string $original,
        public readonly string $kind,
        public readonly ?int $tmdbId = null,
        public readonly ?string $title = null,
        public readonly ?int $year = null,
        public readonly ?string $duplicateOf = null,
        public readonly ?string $error = null,
    ) {
    }

    /**
     * @return array{key:string,line:int,original:string,kind:string,tmdbId:?int,title:?string,year:?int,duplicateOf:?string,error:?string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'line' => $this->line,
            'original' => $this->original,
            'kind' => $this->kind,
            'tmdbId' => $this->tmdbId,
            'title' => $this->title,
            'year' => $this->year,
            'duplicateOf' => $this->duplicateOf,
            'error' => $this->error,
        ];
    }
}
