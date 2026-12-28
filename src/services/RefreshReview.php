<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\errors\FieldNotFoundException;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Number;
use craft\fields\PlainText;
use craft\models\FieldLayout;
use tinch\movieimporter\models\FieldMap;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tmdb\dto\MovieDetail;

/** A single comparison, never a record of which editor owns a field. */
final class RefreshReview
{
    /** @var array<string, mixed> Normalized, writable values only. */
    private array $values = [];
    private array $changes = [];
    private string $snapshot;

    public function __construct(Settings $settings, Entry $entry, MovieDetail $movie)
    {
        $source = [];
        $labels = [];
        $policy = new ImportMappingPolicy();
        foreach (self::fields($settings, $entry->getFieldLayout()) as [$field, $uid, $path]) {
            $handle = $field->handle;
            $label = $field->getUiLabel();
            $labels[$label] = ($labels[$label] ?? 0) + 1;
            $current = (string)$entry->getFieldValue($handle);
            $raw = $movie->get($path);
            $next = $raw === null ? null : $policy->scalarValue($field, $path, $raw, $entry);
            $source[$handle] = [$field->uid, $uid, $field::class, $path, $raw, $next];
            if ($next !== null && (string)$next === $current) {
                continue;
            }
            if ($next !== null) {
                $this->values[$handle] = $next;
            }
            $this->changes[] = [
                'handle' => $handle, 'label' => $label, 'current' => $current,
                'proposed' => $next === null ? null : (string)$next,
            ];
        }
        foreach ($this->changes as $i => $change) {
            if ($labels[$change['label']] > 1) {
                $this->changes[$i]['label'] .= ' (' . $change['handle'] . ')';
            }
        }
        $this->snapshot = hash('sha256', json_encode($source, JSON_THROW_ON_ERROR));
    }

    /** @return list<array{PlainText|Number, string|null, string}> */
    public static function fields(Settings $settings, FieldLayout $layout): array
    {
        $map = FieldMap::fromArray($settings->movieMap);
        $policy = new ImportMappingPolicy();
        $fields = [];
        foreach ($layout->getTabs() as $tab) {
            // Never expose conditional values or evaluate user conditions as the queue worker.
            if ($tab->hasConditions()) {
                continue;
            }
            foreach ($tab->getElements() as $element) {
                if (!$element instanceof CustomField || $element->hasConditions()) {
                    continue;
                }
                try {
                    $field = $element->getField();
                } catch (FieldNotFoundException) {
                    continue;
                }
                $handle = $field->handle;
                $path = $map->pathFor($handle);
                if (!$path || $path === 'id' || !in_array($field::class, [PlainText::class, Number::class], true)
                    || !in_array($path, $policy->scalarPaths($field), true)) {
                    continue;
                }
                $fields[] = [$field, $element->uid, $path];
            }
        }
        return $fields;
    }

    /** Craft generates titles on save when the title field is missing or blank. */
    public static function canKeepTitle(Entry $entry): bool
    {
        return $entry->getType()->hasTitleField && trim($entry->title ?? '') !== '';
    }

    /** A worker may still have an old mapping or field layout loaded. */
    public static function configIsCurrent(): bool
    {
        $version = (new Query())->select('configVersion')->from(Table::INFO)->where(['id' => 1])->noCache()->scalar();
        return $version === Craft::$app->getInfo()->configVersion;
    }

    public static function scope(int $actorId, LinkRecord $link, string $local): string
    {
        return hash('sha256', json_encode([
            'movie-refresh-v1', $actorId, $link->tmdbId, $link->uid, $local, Craft::$app->getInfo()->configVersion,
        ], JSON_THROW_ON_ERROR));
    }

    /** Send the browser a signed allowlist and aggregate digest, never a writable payload. */
    public function preview(string $scope): array
    {
        $data = [$scope, time() + 900, $this->snapshot, array_keys($this->values)];
        return [
            'changes' => $this->changes,
            'token' => Craft::$app->getSecurity()->hashData(json_encode($data, JSON_THROW_ON_ERROR)),
        ];
    }

    public static function approve(string $scope, mixed $token, mixed $fields): ?string
    {
        if (!is_string($token) || strlen($token) > 65536 || !is_array($fields)) {
            return null;
        }
        $payload = Craft::$app->getSecurity()->validateData($token);
        $data = $payload === false ? null : json_decode($payload, true);
        if (!is_array($data) || ($data[0] ?? null) !== $scope || ($data[1] ?? 0) <= time()) {
            return null;
        }
        return self::approval($scope, $data[2], $data[3], $fields);
    }

    /** Recompute under lock using fresh TMDB details and the current field layout. */
    public function selected(string $scope, array $fields, string $approval): ?array
    {
        $expected = self::approval($scope, $this->snapshot, array_keys($this->values), $fields);
        return $expected !== null && hash_equals($approval, $expected)
            ? array_intersect_key($this->values, array_flip($fields))
            : null;
    }

    private static function approval(string $scope, string $snapshot, array $allowed, array $fields): ?string
    {
        if (!$fields || !array_is_list($fields) || count($fields) > count($allowed)) {
            return null;
        }
        $seen = [];
        foreach ($fields as $handle) {
            if (!is_string($handle) || isset($seen[$handle]) || !in_array($handle, $allowed, true)) {
                return null;
            }
            $seen[$handle] = true;
        }
        return hash('sha256', json_encode([$scope, $snapshot, $fields], JSON_THROW_ON_ERROR));
    }
}
