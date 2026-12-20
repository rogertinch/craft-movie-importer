<?php

namespace tinch\movieimporter\tests\Integration\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tmdb\TmdbClient;
use tinch\movieimporter\tmdb\TmdbConfig;

/**
 * Points Plugin::$plugin->getTmdb() at a TmdbClient whose HTTP layer returns a
 * canned body, so ImportService::import() reads a fixture instead of the
 * network. The real TmdbClient is used (only the socket is faked), so DTO
 * decoding is genuinely exercised.
 */
final class FakeTmdb
{
    public static function injectMovie(int $id, string $json): void
    {
        $movie = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $movie['id'] = $id;
        self::inject(json_encode($movie, JSON_THROW_ON_ERROR));
    }

    public static function inject(string $responseJson): void
    {
        self::injectResponses([new Response(200, [], $responseJson)]);
    }

    /**
     * @param list<Response|\Throwable> $responses
     * @param list<array<string,mixed>>|null $history
     */
    public static function injectResponses(array $responses, ?array &$history = null): void
    {
        $stack = HandlerStack::create(new MockHandler($responses));

        if ($history !== null) {
            $stack->push(\GuzzleHttp\Middleware::history($history));
        }

        $client = new Client(['handler' => $stack]);
        $tmdb = new TmdbClient($client, 'test-key');

        // Private since PHP 8.1 needs no setAccessible() — that call is itself
        // deprecated on 8.5.
        (new \ReflectionProperty(Plugin::class, 'tmdb'))->setValue(Plugin::$plugin, $tmdb);
    }

    public static function fixture(string $name): string
    {
        return file_get_contents(__DIR__ . '/../../fixtures/' . $name);
    }

    /**
     * The movie-550 fixture with its genres replaced by the given
     * id => name pairs. Real TMDB genre ids collide with the testsite's real
     * phase-4 links (outside the per-test transaction), so genre-path tests use
     * synthetic ids that resolve against the seeded mitest genres section.
     *
     * @param array<int,string> $genres
     */
    public static function movieWithGenres(array $genres): string
    {
        $movie = json_decode(self::fixture('movie-550.json'), true);
        $movie['genres'] = [];
        foreach ($genres as $id => $name) {
            $movie['genres'][] = ['id' => $id, 'name' => $name];
        }
        return json_encode($movie);
    }

    /**
     * The movie-550 fixture with its credits replaced by the given cast/crew
     * rows. The fixture carries no credits key at all, so a test that needs
     * cast or crew has to supply it, mirroring movieWithGenres()/movieWithLogos().
     *
     * @param list<array<string,mixed>> $cast raw TMDB cast rows
     * @param list<array<string,mixed>> $crew raw TMDB crew rows
     */
    public static function movieWithCredits(array $cast, array $crew): string
    {
        $movie = json_decode(self::fixture('movie-550.json'), true);
        $movie['credits'] = ['cast' => $cast, 'crew' => $crew];

        return json_encode($movie);
    }

    /**
     * Point getTmdb()->search() at a transport failure so it raises the client's
     * TmdbException (ConnectException extends Guzzle's TransferException, which
     * TmdbClient catches and translates).
     */
    public static function injectError(): void
    {
        $mock = new MockHandler([
            new ConnectException('Simulated TMDB transport failure', new GuzzleRequest('GET', 'search/movie')),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);
        (new \ReflectionProperty(Plugin::class, 'tmdb'))->setValue(Plugin::$plugin, new TmdbClient($client, 'test-key'));
    }

    /**
     * Swap the plugin's TmdbConfig for one whose cache callable returns a canned
     * configuration, so imageUrl() resolves to a deterministic URL without any
     * network call to /configuration.
     */
    public static function injectConfig(): void
    {
        $client = new TmdbClient(new Client(['handler' => HandlerStack::create(new MockHandler([]))]), 'test-key');
        $cache = static fn(string $key, callable $generate): array => [
            'images' => [
                'secure_base_url' => 'https://img.test/',
                'poster_sizes' => ['w92', 'w500', 'original'],
                'backdrop_sizes' => ['w300', 'original'],
                // imageUrl() falls back to 'original' for a missing group, so a
                // logo URL would resolve either way — but the test would then
                // agree with itself for the wrong reason.
                'logo_sizes' => ['w300', 'w500', 'original'],
                // Verified against TMDB's live /configuration, 2026-08-17.
                // Without this group, imageUrl() rewrites any requested
                // profile size to 'original' (missing group -> empty
                // $available), and a test asserting the configured
                // profileSize appears in the URL would fail for the wrong
                // reason.
                'profile_sizes' => ['w45', 'w185', 'h632', 'original'],
            ],
        ];
        (new \ReflectionProperty(Plugin::class, 'tmdbConfig'))->setValue(Plugin::$plugin, new TmdbConfig($client, $cache));
    }

    /**
     * The movie-550 fixture with an images.logos array attached. The fixture
     * carries no images key at all, which is exactly the no-logo case, so a
     * test that needs a logo has to supply one.
     *
     * @param list<array<string,mixed>> $logos raw TMDB logo rows
     */
    public static function movieWithLogos(array $logos): string
    {
        $movie = json_decode(self::fixture('movie-550.json'), true);
        $movie['images'] = ['logos' => $logos];

        return json_encode($movie);
    }

    /**
     * A TmdbConfig whose image base URL cannot be connected to, so a download
     * fails fast and deterministically. Port 1 is used rather than a .test
     * hostname: this machine resolves .test locally, and a local web server
     * answering the request would make the failure path untestable.
     */
    public static function injectUnreachableConfig(): void
    {
        $client = new TmdbClient(new Client(['handler' => HandlerStack::create(new MockHandler([]))]), 'test-key');
        $cache = static fn(string $key, callable $generate): array => [
            'images' => [
                'secure_base_url' => 'http://127.0.0.1:1/',
                'logo_sizes' => ['w500', 'original'],
            ],
        ];
        (new \ReflectionProperty(Plugin::class, 'tmdbConfig'))->setValue(Plugin::$plugin, new TmdbConfig($client, $cache));
    }
}
