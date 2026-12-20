<?php

use tinch\movieimporter\models\BulkInputRow;
use tinch\movieimporter\services\BulkInputParser;

it('normalizes newlines, ignores blanks, and preserves source line numbers', function () {
    $rows = (new BulkInputParser())->parse("550\r\n\rAlien\r603");

    expect(array_map(fn(BulkInputRow $row) => $row->line, $rows))->toBe([1, 3, 4]);
    expect(array_map(fn(BulkInputRow $row) => $row->kind, $rows))
        ->toBe([BulkInputRow::KIND_TMDB_ID, BulkInputRow::KIND_TITLE, BulkInputRow::KIND_TMDB_ID]);
});

it('accepts exactly fifty rows and rejects fifty-one', function () {
    expect((new BulkInputParser())->parse(implode("\n", range(1, 50))))->toHaveCount(50);

    (new BulkInputParser())->parse(implode("\n", range(1, 51)));
})->throws(LengthException::class, 'Paste no more than 50 movies at a time.');

it('parses the supported mixed formats', function () {
    $rows = (new BulkInputParser())->parse(implode("\n", [
        'https://www.themoviedb.org/movie/550-fight-club?language=en#top',
        'Alien (1979)',
        'title: 1917',
        'Amélie',
    ]));

    expect($rows[0]->tmdbId)->toBe(550);
    expect([$rows[1]->title, $rows[1]->year])->toBe(['Alien', 1979]);
    expect([$rows[2]->title, $rows[2]->year])->toBe(['1917', null]);
    expect($rows[3]->title)->toBe('Amélie');
});

it('marks later normalized ids as duplicates', function () {
    $rows = (new BulkInputParser())->parse("550\nhttps://themoviedb.org/movie/550-fight-club");

    expect($rows[1]->duplicateOf)->toBe('line-1');
});

it('marks malformed numeric references as invalid', function (string $input, string $error) {
    $row = (new BulkInputParser())->parse($input)[0];

    expect($row->kind)->toBe(BulkInputRow::KIND_INVALID);
    expect($row->error)->toBe($error);
})->with([
    ['0', 'TMDB IDs must be positive integers.'],
    ['-5', 'TMDB IDs must be positive integers.'],
    ['+5', 'TMDB IDs must be positive integers.'],
]);

it('marks unsupported URLs as invalid without treating them as titles', function (string $input, string $error) {
    $row = (new BulkInputParser())->parse($input)[0];

    expect($row->kind)->toBe(BulkInputRow::KIND_INVALID);
    expect($row->title)->toBeNull();
    expect($row->error)->toBe($error);
})->with([
    ['https://example.com/movie/550', 'Only themoviedb.org movie URLs are supported.'],
    ['https://themoviedb.org/tv/550', 'TMDB URL must reference a movie.'],
    ['https://themoviedb.org/person/550', 'TMDB URL must reference a movie.'],
]);

it('returns the complete row payload', function () {
    $row = (new BulkInputParser())->parse('550')[0];

    expect($row->toArray())->toBe([
        'key' => 'line-1',
        'line' => 1,
        'original' => '550',
        'kind' => BulkInputRow::KIND_TMDB_ID,
        'tmdbId' => 550,
        'title' => null,
        'year' => null,
        'duplicateOf' => null,
        'error' => null,
    ]);
});

it('normalizes pasted leading zeros within the storage range and rejects overflow', function () {
    $rows = (new BulkInputParser())->parse("0002147483647\nhttps://themoviedb.org/movie/002147483647\n2147483648\nhttps://themoviedb.org/movie/2147483648");
    expect($rows[0]->tmdbId)->toBe(2147483647)
        ->and($rows[1]->duplicateOf)->toBe('line-1')
        ->and($rows[2]->kind)->toBe('invalid')
        ->and($rows[3]->kind)->toBe('invalid');
});

it('limits titles after removing the optional prefix or year', function () {
    $title = str_repeat('映', 150);
    $rows = (new BulkInputParser())->parse("$title (1989)\ntitle: $title!\n$title! (1990)\n$title!");
    expect($rows[0]->title)->toBe($title)
        ->and(array_column($rows, 'kind'))->toBe(['title', 'invalid', 'invalid', 'invalid']);
});

it('bounds the entire paste including blank lines', function () {
    $parser = new BulkInputParser();
    expect($parser->parse(str_repeat("\n", 9999) . '1')[0]->tmdbId)->toBe(1);
    $parser->parse(str_repeat("\n", 10000) . '1');
})->throws(LengthException::class);
