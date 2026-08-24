<?php

namespace tinch\movieimporter\services;

use tinch\movieimporter\models\BulkInputRow;

final class BulkInputParser
{
    private const MAX_ROWS = 50;
    private const INVALID_ID = 'TMDB IDs must be positive integers.';
    private const INVALID_HOST = 'Only themoviedb.org movie URLs are supported.';
    private const INVALID_PATH = 'TMDB URL must reference a movie.';
    private const EMPTY_TITLE = 'Movie title cannot be empty.';

    /**
     * @return list<BulkInputRow>
     */
    public function parse(string $input): array
    {
        $lines = preg_split('/\R/u', str_replace(["\r\n", "\r"], "\n", $input)) ?: [];
        $values = [];

        foreach ($lines as $line) {
            $value = trim($line);
            if ($value !== '') {
                $values[] = $value;
            }
        }

        if (count($values) > self::MAX_ROWS) {
            throw new \LengthException('Paste no more than 50 movies at a time.');
        }

        $rows = [];
        $firstByTmdbId = [];

        foreach ($lines as $lineNumber => $line) {
            $value = trim($line);
            if ($value === '') {
                continue;
            }

            $lineNumber++;
            $row = $this->parseLine($value, $lineNumber);

            if ($row->tmdbId !== null) {
                $duplicateOf = $firstByTmdbId[$row->tmdbId] ?? null;
                if ($duplicateOf !== null) {
                    $row = new BulkInputRow(
                        key: $row->key,
                        line: $row->line,
                        original: $row->original,
                        kind: $row->kind,
                        tmdbId: $row->tmdbId,
                        title: $row->title,
                        year: $row->year,
                        duplicateOf: $duplicateOf,
                        error: $row->error,
                    );
                } else {
                    $firstByTmdbId[$row->tmdbId] = $row->key;
                }
            }

            $rows[] = $row;
        }

        return $rows;
    }

    private function parseLine(string $value, int $lineNumber): BulkInputRow
    {
        $key = "line-{$lineNumber}";

        if (preg_match('/^[+-]?[0-9]+$/', $value) === 1) {
            $tmdbId = $this->positiveInteger($value);

            if ($tmdbId === null || $value[0] === '+' || $value[0] === '-') {
                return $this->invalid($key, $lineNumber, $value, self::INVALID_ID);
            }

            return new BulkInputRow($key, $lineNumber, $value, BulkInputRow::KIND_TMDB_ID, tmdbId: $tmdbId);
        }

        $parts = parse_url($value);
        $hasHttpScheme = is_array($parts)
            && isset($parts['scheme'])
            && in_array(strtolower((string)$parts['scheme']), ['http', 'https'], true);
        $looksLikeUrl = preg_match('/^https?:\/\//i', $value) === 1;

        if ($hasHttpScheme || $looksLikeUrl) {
            return $this->parseUrl($key, $lineNumber, $value, is_array($parts) ? $parts : []);
        }

        if (preg_match('/^title:/i', $value) === 1) {
            $title = trim((string)preg_replace('/^title:/i', '', $value, 1));

            if ($title === '') {
                return $this->invalid($key, $lineNumber, $value, self::EMPTY_TITLE);
            }

            return new BulkInputRow($key, $lineNumber, $value, BulkInputRow::KIND_TITLE, title: $title);
        }

        if (preg_match('/^(.*?)\s*\(([0-9]{4})\)$/u', $value, $matches) === 1) {
            $title = trim($matches[1]);

            if ($title === '') {
                return $this->invalid($key, $lineNumber, $value, self::EMPTY_TITLE);
            }

            return new BulkInputRow(
                $key,
                $lineNumber,
                $value,
                BulkInputRow::KIND_TITLE,
                title: $title,
                year: (int)$matches[2],
            );
        }

        return new BulkInputRow($key, $lineNumber, $value, BulkInputRow::KIND_TITLE, title: $value);
    }

    /**
     * @param array<string, mixed> $parts
     */
    private function parseUrl(string $key, int $lineNumber, string $value, array $parts): BulkInputRow
    {
        $host = strtolower((string)($parts['host'] ?? ''));
        if (!in_array($host, ['themoviedb.org', 'www.themoviedb.org'], true)) {
            return $this->invalid($key, $lineNumber, $value, self::INVALID_HOST);
        }

        $path = (string)($parts['path'] ?? '');
        if (preg_match('~^/movie/([0-9]+)(?:-[^/]*)?/?$~i', $path, $matches) !== 1) {
            return $this->invalid($key, $lineNumber, $value, self::INVALID_PATH);
        }

        $tmdbId = $this->positiveInteger($matches[1]);
        if ($tmdbId === null) {
            return $this->invalid($key, $lineNumber, $value, self::INVALID_ID);
        }

        return new BulkInputRow($key, $lineNumber, $value, BulkInputRow::KIND_TMDB_ID, tmdbId: $tmdbId);
    }

    private function positiveInteger(string $value): ?int
    {
        $normalized = ltrim($value, '0');
        if ($normalized === '' || strlen($normalized) > strlen((string)PHP_INT_MAX)) {
            return null;
        }

        if (strlen($normalized) === strlen((string)PHP_INT_MAX) && strcmp($normalized, (string)PHP_INT_MAX) > 0) {
            return null;
        }

        return (int)$normalized;
    }

    private function invalid(string $key, int $lineNumber, string $value, string $error): BulkInputRow
    {
        return new BulkInputRow($key, $lineNumber, $value, BulkInputRow::KIND_INVALID, error: $error);
    }
}
