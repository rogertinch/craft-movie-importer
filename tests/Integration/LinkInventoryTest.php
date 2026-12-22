<?php

use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use tinch\movieimporter\tests\pilot\LinkInventory;

it('pages local movie identities without changing the entry or following newer links', function () {
    $db = Craft::$app->getDb();
    $site = (int)Craft::$app->getSites()->getPrimarySite()->id;
    $movies = [];
    $links = [];
    foreach ([null, '2025-12-31 22:00:00', '2026-01-01 00:00:00', null] as $n => $when) {
        $entry = Seeder::movieEntry("Local movie $n");
        $link = Seeder::movieLink(991701 + $n, (int)$entry->id);
        $link->lastImported = $when;
        expect($link->save(false))->toBeTrue();
        $movies[] = $entry;
        $links[] = $link;
    }
    Craft::$app->getElements()->deleteElement($movies[3]);
    $before = LinkRecord::find()->where(['id' => array_column($links, 'id')])->orderBy('id')->asArray()->all();
    // A developer's disposable test database can already contain unrelated links.
    // Check the upper bound once, then restrict the scan to these four fixtures.
    $scan = LinkInventory::page($db, $site, '2026-01-01', 2, null);
    expect($scan['next'])->toEndWith(':' . $links[3]->id);
    $start = (int)$links[0]->id - 1;
    $cursor = $start ? "$site:2026-01-01:$start:{$links[3]->id}" : null;
    $first = LinkInventory::page($db, $site, '2026-01-01', 2, $cursor);
    expect($first['rows'])->toHaveCount(2);
    expect($first['counts'])->toBe(['unknown' => 1, 'older' => 1]);
    Seeder::movieLink(991705, (int)Seeder::movieEntry('Arrived later')->id);
    $last = LinkInventory::page($db, $site, '2026-01-01', 2, $first['next']);
    expect($last['rows'])->toHaveCount(2);
    expect($last['next'])->toBeNull();
    $found = array_column(array_merge($first['rows'], $last['rows']), 'state', 'movie');
    expect($found[991701])->toBe('unknown')
        ->and($found[991702])->toBe('older')
        ->and($found[991703])->toBe('recent')
        ->and($found[991704])->toBe('missing-target')
        ->and($found)->not->toHaveKey(991705);
    expect(LinkRecord::find()->where(['id' => array_column($links, 'id')])->orderBy('id')->asArray()->all())->toBe($before);
});

it('rejects invalid limits, calendar dates and mismatched inventory checkpoints', function () {
    $db = Craft::$app->getDb();
    foreach ([[0, '2026-01-01', 10, null], [1, '2026-02-30', 10, null], [1, '2026-01-01', 101, null],
        [1, '2026-01-01', 10, 'bad'], [1, '2026-01-01', 10, '2:2026-01-01:10:11'],
        [1, '2026-01-01', 10, '1:2025-01-01:10:11'], [1, '2026-01-01', 10, '1:2026-01-01:13:11']] as $args) {
        expect(fn() => LinkInventory::page($db, ...$args))->toThrow(InvalidArgumentException::class);
    }
});
