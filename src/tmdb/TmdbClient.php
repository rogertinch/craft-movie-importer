<?php

namespace tinch\movieimporter\tmdb;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use Psr\Http\Message\ResponseInterface;
use tinch\movieimporter\tmdb\dto\MovieDetail;
use tinch\movieimporter\tmdb\dto\MovieSearchResult;

final class TmdbClient
{
    private const BASE_URI = 'https://api.themoviedb.org/3/';

    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $apiKey,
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

        $results = array_map(
            static fn(array $row): MovieSearchResult => MovieSearchResult::fromArray($row),
            $data['results'] ?? [],
        );

        return array_slice(array_values($results), 0, $limit);
    }

    public function getMoviePreview(int $tmdbId): MovieSearchResult
    {
        return MovieSearchResult::fromArray($this->get("movie/{$tmdbId}"));
    }

    public function getMovie(int $tmdbId): MovieDetail
    {
        return MovieDetail::fromArray(
            $this->get("movie/{$tmdbId}", ['append_to_response' => 'credits,images']),
        );
    }

    /**
     * Fetch TMDB's configuration payload. Cached by TmdbConfig, not here.
     */
    public function getConfiguration(): array
    {
        return $this->get('configuration');
    }

    private function get(string $path, array $query = []): array
    {
        $query['api_key'] = $this->apiKey;

        try {
            $response = $this->http->request('GET', self::BASE_URI . $path, [
                'query' => $query,
                'timeout' => 10,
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
        $message = $response ? $this->messageFrom($response) : self::redact($e->getMessage());

        return match ($status) {
            401, 403 => new TmdbAuthException("TMDB rejected the API key: {$message}"),
            404 => new TmdbNotFoundException("TMDB has no record for this request: {$message}"),
            429 => new TmdbRateLimitException(
                "TMDB rate limit reached: {$message}",
                max(1, (int)($response?->getHeaderLine('Retry-After') ?: 1)),
            ),
            default => new TmdbException("TMDB request failed ({$status}): {$message}"),
        };
    }

    /**
     * Guzzle embeds the full request URI — api_key query parameter included —
     * in connection-level error messages, and its own redaction strips only
     * basic-auth userinfo. Exception messages reach logs, so strip the key
     * while leaving the rest of the diagnostic intact.
     */
    private static function redact(string $message): string
    {
        return preg_replace('/([?&]api_key=)[^&\s]*/i', '$1[redacted]', $message) ?? $message;
    }

    private function messageFrom(ResponseInterface $response): string
    {
        $decoded = json_decode((string)$response->getBody(), true);

        return is_array($decoded) && isset($decoded['status_message'])
            ? (string)$decoded['status_message']
            : $response->getReasonPhrase();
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
