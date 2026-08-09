<?php

namespace tinch\movieimporter\tests\Integration\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tmdb\TmdbClient;

/**
 * Points Plugin::$plugin->getTmdb() at a TmdbClient whose HTTP layer returns a
 * canned body, so ImportService::import() reads a fixture instead of the
 * network. The real TmdbClient is used (only the socket is faked), so DTO
 * decoding is genuinely exercised.
 */
final class FakeTmdb
{
    public static function inject(string $responseJson): void
    {
        $mock = new MockHandler([new Response(200, [], $responseJson)]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);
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
}
