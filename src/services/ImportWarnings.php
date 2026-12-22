<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Entry;

/** Per import. Only local field names and known codes cross the worker/CP boundary. */
final class ImportWarnings
{
    private const MESSAGES = [
        'fields' => 'Ask an administrator to review skipped field mappings.',
        'images' => 'Check the artwork and upload settings before re-importing.',
        'genres' => 'Review genre links and settings before re-importing.',
        'people' => 'Review People links, permissions and settings before re-importing.',
        'collision' => 'A separate person was created with the same name. Check the linked credits. Re-importing will not merge them.',
        'full' => 'Review full fields before adding more entries. Existing selections were kept.',
        'title' => 'Ask an administrator to enable a title field or format.',
        'folder' => 'The upload folder needs an entry ID. Review the saved movie before re-importing to add the image.',
    ];

    /** @var array<string,list<string>> */
    private array $groups = [];

    public function add(string $code, ?FieldInterface $field = null): void
    {
        if (!isset(self::MESSAGES[$code])) {
            return;
        }
        $this->groups[$code] ??= [];
        $label = self::label($field->name ?? '');
        if ($label !== '' && count($this->groups[$code]) < 3 && !in_array($label, $this->groups[$code], true)) {
            $this->groups[$code][] = $label;
        }
    }

    /** @param list<string> $handles Movie fields affected by the same destination problem. */
    public function skippedRelations(string $code, Entry $entry, array $handles): void
    {
        $layout = $entry->getFieldLayout();
        foreach ($handles as $handle) {
            $this->add($code, $layout?->getFieldByHandle($handle));
        }
    }

    private static function label(string $name): string
    {
        $name = preg_replace('/[\p{Cc}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '', strip_tags($name));
        return mb_substr(trim($name ?? ''), 0, 64);
    }

    public function encode(): ?string
    {
        return $this->groups ? json_encode($this->groups, JSON_INVALID_UTF8_SUBSTITUTE) : null;
    }

    /**
     * Translate at read time, including for a different locale than the worker's.
     *
     * @return array{}|array{warningCodes: list<string>, warningSummary: string}
     */
    public static function outcome(?string $raw): array
    {
        $groups = json_decode($raw ?? '', true, 4);
        $messages = [];
        foreach (is_array($groups) ? $groups : [] as $code => $labels) {
            if (!isset(self::MESSAGES[$code]) || !is_array($labels)) {
                continue;
            }
            $message = Craft::t('movie-importer', self::MESSAGES[$code]);
            $names = [];
            foreach (array_slice($labels, 0, 3) as $label) {
                if (is_string($label) && ($label = self::label($label)) !== '') {
                    $names[] = "\u{2068}" . $label . "\u{2069}";
                }
            }
            if ($names) {
                $message .= ' ' . Craft::t('movie-importer', 'Affected fields: {fields}.', ['fields' => implode(', ', $names)]);
            }
            $messages[$code] = $message;
        }
        return $messages ? ['warningCodes' => array_keys($messages), 'warningSummary' => implode(' ', $messages)] : [];
    }
}
