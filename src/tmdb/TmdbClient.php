<?php

namespace tinch\movieimporter\tmdb;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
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
    public function search(string $query, int $limit = 10): array
    {
        $data = $this->get('search/movie', ['query' => $query]);

        $results = array_map(
            static fn(array $row): MovieSearchResult => MovieSearchResult::fromArray($row),
            $data['results'] ?? [],
        );

        return array_slice(array_values($results), 0, $limit);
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
        } catch (RequestException $e) {
            throw $this->translate($e);
        }

        return $this->decode($response);
    }

    private function translate(RequestException $e): TmdbException
    {
        $response = $e->getResponse();
        $status = $response?->getStatusCode();
        $message = $response ? $this->messageFrom($response) : $e->getMessage();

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
