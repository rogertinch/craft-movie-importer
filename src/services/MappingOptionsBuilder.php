<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\base\FieldInterface;
use craft\errors\FieldNotFoundException;
use craft\models\EntryType;
use craft\models\Section;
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

    /**
     * The three option vocabularies, built at most once per instance.
     *
     * optionsForField() runs per row, so on a 16-field entry type the 27-option
     * relation list was rebuilt for every Entries field and the scalar list for
     * every mappable one — re-walking PeopleMap::roles() and
     * MovieDetail::mappablePaths() each time. They cannot vary within a render:
     * nothing here depends on the field, only on the map key.
     *
     * @var array<string, list<array<string, string>>>
     */
    private array $optionCache = [];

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
        // Resolved once. A per-row lookup would issue one query per Entries
        // field on the entry type for two values that cannot change mid-render.
        $genreSection = $settings->genreSectionId !== null
            ? Craft::$app->getEntries()->getSectionById($settings->genreSectionId)
            : null;

        $peopleSection = $settings->peopleSectionId !== null
            ? Craft::$app->getEntries()->getSectionById($settings->peopleSectionId)
            : null;

        $tables = [[
            'heading' => null,
            'rows' => [$this->titleRow($entryType)],
            'unmappableRows' => [],
        ]];

        foreach ($entryType->getFieldLayout()->getTabs() as $tab) {
            $rows = [];

            foreach ($tab->getElements() as $element) {
                if (!$element instanceof \craft\fieldlayoutelements\CustomField) {
                    continue;
                }

                // CustomField::getField() is non-nullable but not total: it throws
                // FieldNotFoundException when the layout's field UID no longer
                // resolves (a field row deleted while the layout still names it,
                // or a partial project-config sync). FieldLayout::getCustomFields()
                // — what the old four regions rendered from — catches exactly this
                // and skips the element, so this mirrors that rather than 500ing
                // the one screen an admin uses to fix a broken destination.
                try {
                    $field = $element->getField();
                } catch (FieldNotFoundException) {
                    continue;
                }

                $rows[] = $this->fieldRow($field, $settings, $genreSection, $peopleSection);
            }

            if ($rows === []) {
                continue;
            }

            // Split, so the template can put the unmappable set behind a
            // <details>. On a real 30-field entry type roughly two thirds of
            // the rows say some variant of "X fields can't receive TMDB
            // values", and the screen's answer to "what CAN I map?" ends up
            // buried in its answer to "what can't I?". The rows stay in the
            // DOM and stay reachable — this is disclosure, not removal, which
            // is why they are not simply filtered out.
            $tables[] = [
                'heading' => $tab->name,
                'rows' => array_values(array_filter($rows, static fn(array $r): bool => $r['mapKey'] !== null || $r['locked'])),
                'unmappableRows' => array_values(array_filter($rows, static fn(array $r): bool => $r['mapKey'] === null && !$r['locked'])),
            ];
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
    private function titleRow(EntryType $entryType): array
    {
        $warning = $this->policy->storesTitle($entryType)
            ? null
            : Craft::t('movie-importer', 'The “{name}” entry type has no title field or title format, so imported movies will have no title. Add a Title field to this entry type (or set a title format) so the movie title can be saved.', [
                'name' => $this->isolate($entryType->name),
            ]);

        return [
            'name' => Craft::t('movie-importer', 'Title'),
            'handle' => '',
            'mapKey' => null,
            'options' => [],
            'value' => '',
            'reason' => null,
            'locked' => true,
            'lockedLabel' => Craft::t('movie-importer', 'Movie title (always)'),
            'warning' => $warning,
        ];
    }

    /** @return array<string, mixed> */
    private function fieldRow(
        FieldInterface $field,
        Settings $settings,
        ?Section $genreSection,
        ?Section $peopleSection,
    ): array {
        $mapKey = $this->mapKeyForField($field);
        $value = $this->savedValue($field->handle, $mapKey, $settings);

        return [
            'name' => $field->name,
            'handle' => $field->handle,
            'mapKey' => $mapKey,
            'options' => $mapKey === null ? [] : $this->optionsForField($field),
            'value' => $value,
            'reason' => $mapKey === null ? $this->unmappableReason($field) : null,
            'locked' => false,
            'lockedLabel' => null,
            'warning' => $mapKey === self::MAP_RELATION
                ? $this->relationWarning($field, $value, $settings, $genreSection, $peopleSection)
                : null,
        ];
    }

    /**
     * The warning a relation row carries, or null.
     *
     * Guarded on the row's ROLE, not merely on its field: a row left on "—"
     * can never receive anybody, so warning that its sources are mis-scoped is
     * noise. That guard is the phase-7 defect — five warnings rendered for two
     * genuinely-mapped fields — and it is why $value is tested first here.
     *
     * A row carries AT MOST ONE warning, and the two checks below are an
     * ordered precedence, not independent conditions: the shim-collision
     * check returns first, so a field that both lost a role to the legacy
     * collision AND is mis-scoped for the section it now points at only ever
     * shows the collision message — canRelateToSection() is never reached for
     * it. Deliberate: the collision message is the more actionable of the two
     * (it says which role to re-map and to where), and a field in that state
     * needs re-pointing regardless, at which point the row's warning re-runs
     * against the new mapping. Not enforced by a test; recorded here because
     * this ordering was previously known only from an offline report.
     */
    private function relationWarning(
        FieldInterface $field,
        string $value,
        Settings $settings,
        ?Section $genreSection,
        ?Section $peopleSection,
    ): ?string {
        if ($value === '') {
            return null;
        }

        // A field that won the legacy collision kept its genre role and lost a
        // credit role. Say which, so the admin can re-point it.
        $dropped = $settings->getShimDroppedRoles()[$field->handle] ?? null;

        if ($dropped !== null) {
            return Craft::t('movie-importer', 'The “{field}” field was mapped to both genres and the “{role}” credit role. A field can now hold only one, so it kept genres and the credit role was dropped. Map that role to a different field if you still want it.', [
                'field' => $this->isolate($field->name),
                'role' => $this->isolate($dropped),
            ]);
        }

        $isGenre = $value === Settings::ROLE_GENRE;
        $section = $isGenre ? $genreSection : $peopleSection;

        // A destination that isn't configured is the ONE state this screen used
        // to stay silent about, and it is silent at the other end too:
        // ImportService::applyGenres()/applyPeople() return an empty warnings
        // array when the section id is null, so the queue log carries nothing
        // either. The row looks healthy, the import reports success, and the
        // field is empty forever. Warn here, and warn there.
        if ($section === null) {
            return $isGenre
                ? Craft::t('movie-importer', 'The “{field}” field is mapped to genres, but no Genre section is set — nothing will be imported into it. Choose one under Related entry destinations.', [
                    'field' => $this->isolate($field->name),
                ])
                : Craft::t('movie-importer', 'The “{field}” field is mapped to a credit role, but no People section is set — nothing will be imported into it. Choose one under Related entry destinations.', [
                    'field' => $this->isolate($field->name),
                ]);
        }

        // The section alone isn't enough: both apply methods also require the
        // entry type, and bail just as quietly without it.
        $entryTypeHandle = $isGenre
            ? $settings->genreEntryTypeHandle
            : $settings->peopleEntryTypeHandle;

        if (!$entryTypeHandle) {
            return $isGenre
                ? Craft::t('movie-importer', 'The “{field}” field is mapped to genres, but no Genre entry type is set — nothing will be imported into it. Choose one under Related entry destinations.', [
                    'field' => $this->isolate($field->name),
                ])
                : Craft::t('movie-importer', 'The “{field}” field is mapped to a credit role, but no Person entry type is set — nothing will be imported into it. Choose one under Related entry destinations.', [
                    'field' => $this->isolate($field->name),
                ]);
        }

        if ($this->policy->canRelateToSection($field, $section)) {
            return null;
        }

        return Craft::t('movie-importer', 'The “{field}” field can’t relate entries from the “{section}” section, so what it receives won’t be saved on import. Add that section to the field’s sources, or choose a different field or section.', [
            'field' => $this->isolate($field->name),
            'section' => $this->isolate($section->name),
        ]);
    }

    /**
     * The saved value for a handle, read from whichever map its field type
     * posts to. relationMap is read through relationRoles() rather than raw,
     * so a legacy install's folded mapping renders as the current selection
     * instead of an empty select. relationRoles() already carries both the
     * genre role and every credit role in one array — genreFields()'s
     * membership check plus a peopleRoles() fold (two separate calls, each
     * re-resolving relationMap) was equivalent but did the work twice.
     */
    private function savedValue(string $handle, ?string $mapKey, Settings $settings): string
    {
        return match ($mapKey) {
            self::MAP_MOVIE => (string)($settings->movieMap[$handle] ?? ''),
            self::MAP_IMAGE => (string)($settings->imageMap[$handle] ?? ''),
            self::MAP_RELATION => (string)($settings->relationRoles()[$handle] ?? ''),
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
        $mapKey = $this->mapKeyForField($field);

        if ($mapKey === null) {
            return [];
        }

        return $this->optionCache[$mapKey] ??= match ($mapKey) {
            self::MAP_MOVIE => $this->scalarOptions(),
            self::MAP_IMAGE => $this->imageOptions(),
            self::MAP_RELATION => $this->relationOptions(),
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
            'type' => $this->isolate($field::displayName()),
        ]);
    }

    /**
     * Wrap a value in U+2068 FIRST STRONG ISOLATE … U+2069 POP DIRECTIONAL
     * ISOLATE before it is interpolated into a translated sentence.
     *
     * The same job <bdi> does for a rendered node, for a value that has no
     * element to wrap it. Every warning below quotes an admin-authored name
     * inside curly quotes — `The “{field}” field can’t relate…` — and those
     * quotation marks are neutral characters. On a Hebrew or Arabic control
     * panel, or for a field simply named in one of those scripts, the bidi
     * algorithm drags them to the wrong end of the run and the sentence reads
     * with its punctuation transposed. Isolating the substitution pins them.
     *
     * MEASURED (2026-08-18, Playwright over Craft's real cp.css), because the
     * first two probes suggested this was a no-op and stopping there would have
     * discarded a correct fix. Isolation changes nothing when the name is a
     * single directional run bounded by the sentence's own strong text — the
     * common case. It changes the rendering materially when the name is itself
     * MIXED direction:
     *
     *   RTL control panel, field named "Poster תמונה"
     *     without: .fieldcan’trelateentries”הנומתThe“Poster
     *     with:    .The“Posterהנומת”fieldcan’trelateentries
     *
     * i.e. without it the entire sentence tail relocates to the left of the
     * quoted name and the sentence is shattered. A field named "תיאור (short)"
     * on an LTR panel differs too; "תיאור 2" does not, because digits are
     * weak-LTR and resolve the same either way.
     *
     * Invisible, and safe in escaped text. This mirrors search.js's isolate()
     * exactly, including building the characters from code points rather than
     * writing invisible literals into the source, where they would be
     * indistinguishable from a typo or an accidental paste.
     *
     * NOT applied where a value feeds an accessible name only: _map-row.twig's
     * aria-label carries the raw field name, because it is never rendered as
     * glyphs and salting it with control characters is a cost with no matching
     * benefit. That asymmetry is the same decision search.js records.
     */
    private function isolate(string $value): string
    {
        return "\u{2068}" . $value . "\u{2069}";
    }

    /** @return list<array<string, string>> */
    private function blank(): array
    {
        return [['label' => '—', 'value' => '']];
    }

    /** @return list<array<string, string>> */
    /**
     * Which group each TMDB scalar path belongs to on the settings screen.
     *
     * Presentation only — it changes nothing about what may be mapped where.
     * ImportMappingPolicy::isScalarMappable() is a purely NEGATIVE test (not
     * relational, not a container), so Date, Time, Money, Lightswitch, Color,
     * Table and friends all pass it and are each offered all fifteen paths.
     * Grouping does not fix that, but it makes the mismatch visible at the
     * moment of choosing: a developer mapping a Date field sees "Dates" with
     * one member in it. Narrowing the vocabulary per field type is the real
     * fix and is deliberately NOT done here — it would have to default
     * permissive for unknown third-party field types, which is a behaviour
     * change with its own risk, and this screen shipping a visible signal is
     * worth more than it shipping a guess.
     *
     * @var array<string, list<string>>
     */
    private const SCALAR_GROUPS = [
        'Text' => ['title', 'original_title', 'tagline', 'overview', 'status', 'original_language'],
        'Numbers' => ['runtime', 'budget', 'revenue', 'vote_average', 'vote_count'],
        'Dates' => ['release_date'],
        'Links and IDs' => ['homepage', 'imdb_id', 'id'],
    ];

    /** @return list<array<string, string>> */
    private function scalarOptions(): array
    {
        $paths = MovieDetail::mappablePaths();
        $options = $this->blank();

        foreach (self::SCALAR_GROUPS as $group => $groupPaths) {
            // A group whose every path has been removed from mappablePaths()
            // must not emit an empty optgroup.
            $members = array_values(array_filter(
                $groupPaths,
                static fn(string $path): bool => isset($paths[$path]),
            ));

            if ($members === []) {
                continue;
            }

            $options[] = ['optgroup' => Craft::t('movie-importer', $group)];

            foreach ($members as $path) {
                $options[] = [
                    'label' => Craft::t('movie-importer', $paths[$path]),
                    'value' => $path,
                ];
            }
        }

        // Anything mappablePaths() advertises that this class hasn't grouped
        // still has to be reachable. Silently dropping a newly added path would
        // be far worse than showing it ungrouped, and the test suite pins that
        // every advertised path appears.
        $grouped = array_merge(...array_values(self::SCALAR_GROUPS));
        $ungrouped = array_diff(array_keys($paths), $grouped);

        if ($ungrouped !== []) {
            $options[] = ['optgroup' => Craft::t('movie-importer', 'Other')];

            foreach ($ungrouped as $path) {
                $options[] = [
                    'label' => Craft::t('movie-importer', $paths[$path]),
                    'value' => $path,
                ];
            }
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
