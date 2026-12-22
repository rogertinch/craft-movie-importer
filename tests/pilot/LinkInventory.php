<?php

namespace tinch\movieimporter\tests\pilot;

use InvalidArgumentException;
use yii\db\Connection;
use yii\db\Query;

/** Local diagnostic exercise on a fixed fixture. No writes or remote lookups. */
final class LinkInventory
{
    public static function page(Connection $db, int $site, string $before, int $limit, ?string $cursor): array
    {
        if ($site < 1 || $limit < 1 || $limit > 100
            || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $before, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            throw new InvalidArgumentException('Expected a site ID, a UTC date and a limit from 1 to 100.');
        }

        $query = (new Query())->from(['l' => '{{%movieimporter_links}}'])
            ->where(['l.type' => 'movie', 'l.siteId' => $site]);
        $after = 0;
        if ($cursor === null) {
            $through = (int)(clone $query)->max('l.id', $db);
        } else {
            if (!preg_match('/^(\d+):(\d{4}-\d{2}-\d{2}):(\d+):(\d+)$/D', $cursor, $match)
                || (int)$match[1] !== $site || $match[2] !== $before
                || (int)$match[3] < 1 || (int)$match[3] >= (int)$match[4]) {
                throw new InvalidArgumentException('Checkpoint does not match this scan.');
            }
            $after = (int)$match[3];
            $through = (int)$match[4];
        }

        // No title, field contents, user information or TMDB response is needed.
        $batch = $query->select(['l.id', 'l.tmdbId', 'l.lastImported', 'e.dateDeleted', 'e.draftId',
            'e.revisionId', 'entry' => 'm.id', 'variant' => 's.id'])
            ->leftJoin(['e' => '{{%elements}}'], '[[e.id]] = [[l.elementId]]')
            ->leftJoin(['m' => '{{%entries}}'], '[[m.id]] = [[e.id]]')
            ->leftJoin(['s' => '{{%elements_sites}}'], '[[s.elementId]] = [[e.id]] AND [[s.siteId]] = [[l.siteId]]')
            ->andWhere(['between', 'l.id', $after + 1, $through])
            ->orderBy(['l.id' => SORT_ASC])->limit($limit + 1)->all($db);
        $rows = [];
        $counts = [];
        foreach (array_slice($batch, 0, $limit) as $link) {
            $state = match (true) {
                !$link['entry'], !$link['variant'], $link['dateDeleted'] !== null,
                $link['draftId'] !== null, $link['revisionId'] !== null => 'missing-target',
                (int)$link['tmdbId'] < 1 => 'invalid-id',
                $link['lastImported'] === null => 'unknown',
                substr($link['lastImported'], 0, 10) < $before => 'older',
                default => 'recent',
            };
            $rows[] = ['movie' => (int)$link['tmdbId'], 'state' => $state];
            $counts[$state] = ($counts[$state] ?? 0) + 1;
            $after = (int)$link['id'];
        }
        return [
            'rows' => $rows,
            'counts' => $counts,
            'next' => count($batch) > $limit ? "$site:$before:$after:$through" : null,
        ];
    }
}
