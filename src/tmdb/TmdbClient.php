<?php

namespace tinch\movieimporter\tmdb;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use Psr\Http\Message\ResponseInterface;
use tinch\movieimporter\tmdb\dto\MovieDetail;
use tinch\movieimporter\tmdb\dto\MovieSearchResult;

final class TmdbClient
{
    public const TIMEOUT = 10;
    private const BASE_URI = 'https://api.themoviedb.org/3/';

    public function __construct(
        private readonly ClientInterface $http,
        private readonly string|\Closure $apiKey,
    ) {
    }

    /**
     * @return list<MovieSearchResult>
     */
    public function search(string $query, int $limit = 10, ?int $year = null): array
    {
        $params = ['query' => $query];

        if ($year !== null) {
            $params['primary_release_year'] = $year;
        }

        $data = $this->get('search/movie', $params);

        if (!is_array($data['results'] ?? null) || !array_is_list($data['results'])) {
            throw new TmdbException('TMDB returned an invalid result list.');
        }

        $results = [];
        foreach ($data['results'] as $row) {
            if (is_array($row) && self::hasIdentity($row)) {
                $results[] = MovieSearchResult::fromArray($row);
            }
        }
        if ($data['results'] && !$results) {
            throw new TmdbException('TMDB returned no usable results.');
        }

        return array_slice(array_values($results), 0, $limit);
    }

    public function getMoviePreview(int $tmdbId): MovieSearchResult
    {
        return MovieSearchResult::fromArray($this->movieData($tmdbId));
    }

    /** Existing PHP callers receive both expansions unless they opt out. */
    public function getMovie(int $tmdbId, bool $credits = true, bool $images = true): MovieDetail
    {
        $expand = array_keys(array_filter(['credits' => $credits, 'images' => $images]));
        $params = $expand ? ['append_to_response' => implode(',', $expand)] : [];
        return MovieDetail::fromArray($this->movieData($tmdbId, $params));
    }

    /**
     * Fetch TMDB's configuration payload. Cached by TmdbConfig, not here.
     */
    public function getConfiguration(): array
    {
        return $this->get('configuration');
    }

    private static function hasIdentity(array $row): bool
    {
        return is_int($row['id'] ?? null) && $row['id'] > 0 && $row['id'] <= 2147483647
            && is_string($row['title'] ?? null) && trim($row['title']) !== '';
    }

    private function movieData(int $id, array $params = []): array
    {
        $row = $this->get("movie/{$id}", $params);
        if (!self::hasIdentity($row) || $row['id'] !== $id) {
            throw new TmdbException('TMDB returned an invalid movie identity.');
        }

        foreach (['budget', 'revenue', 'vote_count', 'runtime'] as $key) {
            if (isset($row[$key]) && (!is_int($row[$key]) || $row[$key] < 0)) {
                throw new TmdbException('TMDB returned an invalid movie value.');
            }
        }
        if (isset($row['vote_average']) && (!is_numeric($row['vote_average'])
            || $row['vote_average'] < 0 || $row['vote_average'] > 10)) {
            throw new TmdbException('TMDB returned an invalid movie rating.');
        }

        return $row;
    }

    private function get(string $path, array $query = []): array
    {
        // A long-lived worker must not keep using the first key it observed.
        $key = $this->apiKey instanceof \Closure ? ($this->apiKey)() : $this->apiKey;
        if (!is_string($key) || trim($key) === '' || str_starts_with(trim($key), '$')) {
            throw new TmdbAuthException('TMDB API key is missing.');
        }
        $query['api_key'] = trim($key);

        try {
            $response = $this->http->request('GET', self::BASE_URI . $path, [
                'query' => $query,
                'timeout' => self::TIMEOUT,
                'connect_timeout' => 5,
                'http_errors' => true,
            ]);
        } catch (TransferException $e) {
            throw $this->translate($e);
        }

        return $this->decode($response);
    }

    /**
     * Catches TransferException, not RequestException: in Guzzle 7 a
     * ConnectException (DNS failure, refused connection, timeout) extends
     * TransferException directly and would otherwise escape this hierarchy
     * entirely.
     */
    private function translate(TransferException $e): TmdbException
    {
        $response = $e instanceof RequestException ? $e->getResponse() : null;
        $status = $response?->getStatusCode();
        if ($e instanceof ConnectException) {
            return new TmdbTransientException('TMDB connection failed.');
        }
        // Never propagate a response body, a URI with a key or the original exception.
        return match ($status) {
            401, 403 => new TmdbAuthException('TMDB rejected the API key.', $status),
            404 => new TmdbNotFoundException('TMDB has no record for this request.', $status),
            429 => new TmdbRateLimitException(
                'TMDB rate limit reached.',
                self::retryAfter($response) ?? 1,
            ),
            408, 500, 502, 503, 504 => new TmdbTransientException(
                'TMDB is temporarily unavailable.', self::retryAfter($response), $status,
            ),
            default => new TmdbException('TMDB request failed.', $status ?? 0),
        };
    }

    private static function retryAfter(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeaderLine('Retry-After'));
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return min(2147483647, max(1, (int)$value));
        }

        $date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));
        return $date ? min(2147483647, max(1, $date->getTimestamp() - time())) : null;
    }

    private function decode(ResponseInterface $response): array
    {
        $decoded = json_decode((string)$response->getBody(), true);

        if (!is_array($decoded)) {
            throw new TmdbException('TMDB returned a response that was not valid JSON.');
        }

        return $decoded;
    }
}
