<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\base\FieldInterface;
use craft\models\EntryType;
use tinch\movieimporter\models\ImageMap;
use tinch\movieimporter\models\PeopleMap;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\tmdb\dto\Credit;
use tinch\movieimporter\tmdb\dto\MovieDetail;

/**
 * The mapping vocabulary the settings screen offers, in Craft's options shape.
 *
 * ImportMappingPolicy answers "may this field receive a TMDB value"; this class
 * answers "which values, and under what labels". Keeping them apart means the
 * predicate stays a pure rule shared with the import, while the vocabulary —
 * which is UI — lives somewhere it can be tested without rendering a template.
 *
 * The three predicates are mutually exclusive by construction:
 * isScalarMappable() excludes everything relational and every element
 * container; isImageMappable() is Assets, which is relational; and
 * isEntriesRelation() is a relation field whose element type is Entry, which
 * Assets never is. Every field therefore matches exactly one, or none — which
 * is what lets a row carry a single select.
 */
final class MappingOptionsBuilder
{
    public const MAP_MOVIE = 'movieMap';
    public const MAP_IMAGE = 'imageMap';
    public const MAP_RELATION = 'relationMap';

    public function __construct(
        private readonly ImportMappingPolicy $policy = new ImportMappingPolicy(),
    ) {
    }

    /**
     * Which settings map a value chosen for this field posts to, or null when
     * the field can receive nothing.
     *
     * The checks are mutually exclusive (see the class docblock), so their
     * order is presentational rather than load-bearing.
     */
    public function mapKeyForField(FieldInterface $field): ?string
    {
        if ($this->policy->isImageMappable($field)) {
            return self::MAP_IMAGE;
        }

        if ($this->policy->isEntriesRelation($field)) {
            return self::MAP_RELATION;
        }

        if ($this->policy->isScalarMappable($field)) {
            return self::MAP_MOVIE;
        }

        return null;
    }

    /**
     * The whole mapping screen as data: one table per field-layout tab,
     * preceded by a table for the entry's native attributes.
     *
     * Built here rather than in Twig so the loop, the per-field routing and the
     * saved-value lookup are testable without rendering a template — the layer
     * that has no static analysis at all.
     *
     * @return list<array{heading: ?string, rows: list<array<string, mixed>>}>
     */
    public function tablesForEntryType(EntryType $entryType, Settings $settings): array
    {
        $tables = [[
            'heading' => null,
            'rows' => [$this->titleRow()],
        ]];

        foreach ($entryType->getFieldLayout()->getTabs() as $tab) {
            $rows = [];

            foreach ($tab->getElements() as $element) {
                if (!$element instanceof \craft\fieldlayoutelements\CustomField) {
                    continue;
                }

                $field = $element->getField();

                if ($field !== null) {
                    $rows[] = $this->fieldRow($field, $settings);
                }
            }

            if ($rows !== []) {
                $tables[] = ['heading' => $tab->name, 'rows' => $rows];
            }
        }

        return $tables;
    }

    /**
     * The entry's own title, which the import always assigns and which has
     * never been configurable. Rendered rather than omitted because an
     * invisible behaviour is one nobody can reason about — and it gives the
     * "this entry type stores no title" warning a row to attach to.
     *
     * @return array<string, mixed>
     */
    private function titleRow(): array
    {
        return [
            'name' => Craft::t('movie-importer', 'Title'),
            'handle' => '',
            'mapKey' => null,
            'options' => [],
            'value' => '',
            'reason' => null,
            'locked' => true,
            'lockedLabel' => Craft::t('movie-importer', 'Movie title (always)'),
            'warning' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function fieldRow(FieldInterface $field, Settings $settings): array
    {
        $mapKey = $this->mapKeyForField($field);

        return [
            'name' => $field->name,
            'handle' => $field->handle,
            'mapKey' => $mapKey,
            'options' => $mapKey === null ? [] : $this->optionsForField($field),
            'value' => $this->savedValue($field->handle, $mapKey, $settings),
            'reason' => $mapKey === null ? $this->unmappableReason($field) : null,
            'locked' => false,
            'lockedLabel' => null,
            'warning' => null,
        ];
    }

    /**
     * The saved value for a handle, read from whichever map its field type
     * posts to. relationMap is read through genreFields()/peopleRoles() rather
     * than raw, so a legacy install's folded mapping renders as the current
     * selection instead of an empty select.
     */
    private function savedValue(string $handle, ?string $mapKey, Settings $settings): string
    {
        return match ($mapKey) {
            self::MAP_MOVIE => (string)($settings->movieMap[$handle] ?? ''),
            self::MAP_IMAGE => (string)($settings->imageMap[$handle] ?? ''),
            self::MAP_RELATION => in_array($handle, $settings->genreFields(), true)
                ? Settings::ROLE_GENRE
                : (string)($settings->peopleRoles()[$handle] ?? ''),
            default => '',
        };
    }

    /**
     * The full option list for one row, blank first, with optgroups where the
     * vocabulary is grouped. Empty when the field can receive nothing.
     *
     * @return list<array<string, string>>
     */
    public function optionsForField(FieldInterface $field): array
    {
        return match ($this->mapKeyForField($field)) {
            self::MAP_MOVIE => $this->scalarOptions(),
            self::MAP_IMAGE => $this->imageOptions(),
            self::MAP_RELATION => $this->relationOptions(),
            default => [],
        };
    }

    /**
     * The greyed sentence an unmappable row shows.
     *
     * Built from the field's own displayName() rather than a match over
     * concrete classes: it is automatically correct for third-party field types,
     * and it survives Craft 6's field-class renames — the same reasoning that
     * keeps ImportMappingPolicy::isEntriesRelation() off `instanceof Entries`.
     */
    public function unmappableReason(FieldInterface $field): string
    {
        return Craft::t('movie-importer', '{type} fields can’t receive TMDB values.', [
            'type' => $field::displayName(),
        ]);
    }

    /** @return list<array<string, string>> */
    private function blank(): array
    {
        return [['label' => '—', 'value' => '']];
    }

    /** @return list<array<string, string>> */
    private function scalarOptions(): array
    {
        $options = $this->blank();

        foreach (MovieDetail::mappablePaths() as $path => $label) {
            $options[] = [
                'label' => Craft::t('movie-importer', $label),
                'value' => $path,
            ];
        }

        return $options;
    }

    /**
     * Values come from ImageMap — the single source shared with the import and
     * LinkRecord; only the labels live here.
     *
     * @return list<array<string, string>>
     */
    private function imageOptions(): array
    {
        return [
            ...$this->blank(),
            ['label' => Craft::t('movie-importer', 'Poster'), 'value' => ImageMap::TYPE_POSTER],
            ['label' => Craft::t('movie-importer', 'Backdrop'), 'value' => ImageMap::TYPE_BACKDROP],
            ['label' => Craft::t('movie-importer', 'Logo'), 'value' => ImageMap::TYPE_LOGO],
        ];
    }

    /**
     * Genres and credit roles in one vocabulary, because one Entries field
     * holds exactly one of them.
     *
     * @return list<array<string, string>>
     */
    private function relationOptions(): array
    {
        return [
            ...$this->blank(),
            ['optgroup' => Craft::t('movie-importer', 'Genres')],
            ['label' => Craft::t('movie-importer', 'Genres'), 'value' => Settings::ROLE_GENRE],
            ...$this->creditRoleOptions(),
        ];
    }

    /**
     * Moved here from Plugin::roleOptions(), unchanged in behaviour.
     *
     * Built by walking PeopleMap::roles() rather than PeopleMap::JOBS and
     * ::DEPARTMENTS directly: roles() is the list PeopleMap::fromArray()
     * validates against, so deriving the UI from it makes "offered" and
     * "accepted" the same set by construction. A role offered here but rejected
     * there would be silently dropped on save; a role accepted there but never
     * offered would be unreachable.
     *
     * Only the labels live here. The values stay Credit's own prefixed strings,
     * because those are compared verbatim against TMDB's job and department
     * names by Credit::matchesRole().
     *
     * Private: relationOptions() is the only caller now that Task 4 rewrote
     * settings.twig onto tablesForEntryType() — the interim `roleOptions`
     * bridge Task 3 wired through Plugin::settingsHtml() is gone.
     *
     * @return list<array<string, string>>
     */
    private function creditRoleOptions(): array
    {
        $cast = [];
        $jobs = [];
        $departments = [];

        foreach (PeopleMap::roles() as $role) {
            if ($role === Credit::ROLE_CAST) {
                $cast[] = ['label' => Craft::t('movie-importer', 'Cast'), 'value' => $role];
            } elseif (str_starts_with($role, Credit::JOB_PREFIX)) {
                $jobs[] = [
                    'label' => Craft::t('movie-importer', substr($role, strlen(Credit::JOB_PREFIX))),
                    'value' => $role,
                ];
            } elseif (str_starts_with($role, Credit::DEPT_PREFIX)) {
                $departments[] = [
                    'label' => Craft::t('movie-importer', substr($role, strlen(Credit::DEPT_PREFIX))),
                    'value' => $role,
                ];
            }
        }

        return [
            ['optgroup' => Craft::t('movie-importer', 'Cast')],
            ...$cast,
            ['optgroup' => Craft::t('movie-importer', 'By job')],
            ...$jobs,
            ['optgroup' => Craft::t('movie-importer', 'By department')],
            ...$departments,
        ];
    }
}
