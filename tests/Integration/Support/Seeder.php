<?php

namespace tinch\movieimporter\tests\Integration\Support;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Addresses;
use craft\fields\Assets;
use craft\fields\Entries;
use craft\fields\PlainText;
use craft\fs\Local;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Volume;
use tinch\movieimporter\records\LinkRecord;

/**
 * One-time, idempotent creation of the mitest_* schema the Integration suite
 * asserts against. Runs outside any test transaction (from the bootstrap), so
 * the project-config it writes persists across tests; per-test entries roll
 * back around it. Every object is create-if-absent, so re-running on each boot
 * is a no-op once seeded.
 */
final class Seeder
{
    public const TEXT_FIELD = 'mitest_tagline';
    public const ASSETS_FIELD = 'mitest_poster';
    public const GENRES_FIELD = 'mitest_genres';
    public const GENRES_FIELD_STAR = 'mitest_genres_star';
    public const GENRES_FIELD_OTHER = 'mitest_genres_other';
    public const GENRES_FIELD_ALT = 'mitest_genres_alt';

    public const IMG_POSTER_FIELD = 'mitest_img_poster';
    public const IMG_BACKDROP_FIELD = 'mitest_img_backdrop';
    public const IMG_LOGO_FIELD = 'mitest_img_logo';

    public const UPLOADS_FS = 'mitest_uploads';
    public const UPLOADS_VOLUME = 'mitest_uploads';

    public const PEOPLE_CAST_FIELD = 'mitest_people_cast';
    public const PEOPLE_DIRECTOR_FIELD = 'mitest_people_director';
    public const PEOPLE_WRITERS_FIELD = 'mitest_people_writers';
    public const HEADSHOT_FIELD = 'mitest_headshot';

    /**
     * An Addresses field: relational-ish but not an Entries relation, and not
     * scalar-mappable (it's an ElementContainerFieldInterface, same as
     * Matrix). Exists purely as a fixture for the "carries a reason and no
     * options on an unmappable row" case — the seeded schema otherwise has no
     * field that is neither scalar-mappable, Assets, nor an Entries relation.
     * Addresses over Matrix: it needs no nested entry type configured to save.
     */
    public const UNMAPPABLE_FIELD = 'mitest_unmappable';

    public const MOVIES_SECTION = 'mitest_movies';
    public const GENRES_SECTION = 'mitest_genres_section';
    public const PEOPLE_SECTION = 'mitest_people_section';
    public const MOVIES_TYPE = 'mitest_movie';
    public const GENRES_TYPE = 'mitest_genre';
    public const PEOPLE_TYPE = 'mitest_person';

    /**
     * An entry type with no title field and no title format — the fixture for
     * ImportMappingPolicy::storesTitle() returning false. Deliberately NOT
     * built through ensureEntryType(), which exists specifically to REPAIR a
     * title-less type by adding a title element; that would defeat the point
     * of this fixture on every run after the first. Attached as a SECOND
     * entry type on the movies section (alongside MOVIES_TYPE, never as the
     * section's only or default type) so a settings render test can select it
     * via defaultSectionId/defaultEntryTypeHandle and exercise the full
     * settings.twig pipeline, not just the builder in isolation.
     */
    public const TITLELESS_TYPE = 'mitest_titleless';

    /**
     * An entry type with TWO field-layout tabs.
     *
     * Every other seeded type has exactly one, which meant the settings
     * screen's "one table per tab" behaviour was only ever exercised in its
     * one-tab form — at both levels, because MappingOptionsBuilderTest's tab
     * test loops over whatever tabs the seeded type happens to have. That blind
     * spot let a real defect ship: _map-table.twig built its heading/table ids
     * from an `index` settings.twig never passed, so EVERY table rendered
     * id="mi-map-0-heading" — duplicate ids, with every table's
     * aria-labelledby pointing at the first tab's heading. Invisible on one
     * tab; wrong on two.
     *
     * Deliberately mixed: tab 1 carries the title plus a scalar-mappable field,
     * tab 2 carries an Assets field plus the unmappable Addresses field, so the
     * per-tab <details> disclosure is covered on a non-first tab too.
     */
    public const TWO_TAB_TYPE = 'mitest_twotab';

    /**
     * Craft 5.10 can violate elements.revisionId when PostgreSQL cascades both
     * revisions and canonicalId on a single hard delete, even without a link.
     * Isolate the plugin FK tests by removing these synthetic revisions first.
     */
    public static function prepareHardDelete(int $id): void
    {
        if (Craft::$app->getDb()->getIsPgsql()) {
            foreach (Entry::find()->revisionOf($id)->status(null)->all() as $revision) {
                if (!Craft::$app->getElements()->deleteElement($revision, true)) {
                    throw new \RuntimeException('Could not remove the test revision.');
                }
            }
        }
    }

    public static function run(): void
    {
        // Genres section first: the movies genre fields reference it by uid.
        $genresSection = self::ensureSection(self::GENRES_SECTION, 'Mitest Genres', self::GENRES_TYPE, 'Mitest Genre');
        $moviesSection = self::ensureSection(self::MOVIES_SECTION, 'Mitest Movies', self::MOVIES_TYPE, 'Mitest Movie');
        $peopleSection = self::ensureSection(self::PEOPLE_SECTION, 'Mitest People', self::PEOPLE_TYPE, 'Mitest Person');

        $genreUid = $genresSection->uid;
        $moviesUid = $moviesSection->uid;
        $peopleUid = $peopleSection->uid;

        $textField = self::ensureField(PlainText::class, self::TEXT_FIELD, 'Mitest Tagline');
        $assetsField = self::ensureField(Assets::class, self::ASSETS_FIELD, 'Mitest Poster', [
            'maxRelations' => 1,
        ]);
        $genresField = self::ensureField(Entries::class, self::GENRES_FIELD, 'Mitest Genres Rel', [
            'sources' => ["section:{$genreUid}"],
        ]);
        $genresStar = self::ensureField(Entries::class, self::GENRES_FIELD_STAR, 'Mitest Genres Star', [
            'sources' => '*',
        ]);
        // Points at the movies section only, so it excludes the genres section.
        $genresOther = self::ensureField(Entries::class, self::GENRES_FIELD_OTHER, 'Mitest Genres Other', [
            'sources' => ["section:{$moviesUid}"],
        ]);
        // A SECOND field scoped to the genre section, mirroring GENRES_FIELD.
        // Exists so relationMap can map more than one field to the genre role
        // in one test — GENRES_FIELD alone can't prove "every mapped field",
        // and GENRES_FIELD_OTHER's sources deliberately exclude the genre
        // section so it can't stand in for this.
        $genresAlt = self::ensureField(Entries::class, self::GENRES_FIELD_ALT, 'Mitest Genres Alt', [
            'sources' => ["section:{$genreUid}"],
        ]);

        $uploadsVolume = self::ensureUploadsVolume();
        self::ensureUploadsVolume('mitest_second');
        $uploadSource = "volume:{$uploadsVolume->uid}";

        // Three separate fields because ImageMap is keyed field handle => type,
        // so one import mapping all three types needs three distinct fields.
        $imgPoster = self::ensureField(Assets::class, self::IMG_POSTER_FIELD, 'Mitest Image Poster', [
            'maxRelations' => 1,
            'defaultUploadLocationSource' => $uploadSource,
        ]);
        $imgBackdrop = self::ensureField(Assets::class, self::IMG_BACKDROP_FIELD, 'Mitest Image Backdrop', [
            'maxRelations' => 1,
            'defaultUploadLocationSource' => $uploadSource,
        ]);
        $imgLogo = self::ensureField(Assets::class, self::IMG_LOGO_FIELD, 'Mitest Image Logo', [
            'maxRelations' => 1,
            'defaultUploadLocationSource' => $uploadSource,
        ]);

        $unmappable = self::ensureField(Addresses::class, self::UNMAPPABLE_FIELD, 'Mitest Unmappable');

        self::ensureFieldsOnType(self::MOVIES_TYPE, [
            $textField, $assetsField, $genresField, $genresStar, $genresOther, $genresAlt,
            $imgPoster, $imgBackdrop, $imgLogo, $unmappable,
        ]);

        // Headshot: an Assets field on the PERSON type, sharing the same
        // resolvable upload location as the image fields above (unlike
        // ASSETS_FIELD/mitest_poster, which deliberately has none).
        $headshot = self::ensureField(Assets::class, self::HEADSHOT_FIELD, 'Mitest Headshot', [
            'maxRelations' => 1,
            'defaultUploadLocationSource' => $uploadSource,
        ]);
        self::ensureFieldsOnType(self::PEOPLE_TYPE, [$headshot]);

        // Cast/director/writers: three Entries fields on the MOVIE type,
        // each scoped to the people section, mirroring GENRES_FIELD.
        $peopleCast = self::ensureField(Entries::class, self::PEOPLE_CAST_FIELD, 'Mitest People Cast', [
            'sources' => ["section:{$peopleUid}"],
        ]);
        $peopleDirector = self::ensureField(Entries::class, self::PEOPLE_DIRECTOR_FIELD, 'Mitest People Director', [
            'sources' => ["section:{$peopleUid}"],
        ]);
        $peopleWriters = self::ensureField(Entries::class, self::PEOPLE_WRITERS_FIELD, 'Mitest People Writers', [
            'sources' => ["section:{$peopleUid}"],
        ]);
        self::ensureFieldsOnType(self::MOVIES_TYPE, [$peopleCast, $peopleDirector, $peopleWriters]);

        $typed = self::ensureEntryType('mitest_typed', 'Mitest Typed');
        self::ensureEntryTypeOnSection($moviesSection, 'mitest_typed');
        self::ensureFieldsOnType($typed->handle, [
            self::ensureField(Entries::class, 'mitest_one', 'One relation', ['sources' => '*', 'maxRelations' => 1]),
            self::ensureField(\craft\fields\Number::class, 'mitest_score', 'Score', ['decimals' => 1, 'max' => 10]),
            self::ensureField(\craft\fields\Number::class, 'mitest_minutes', 'Minutes', ['max' => 300]),
            self::ensureField(\craft\fields\Date::class, 'mitest_date', 'Release'),
            self::ensureField(\craft\fields\Lightswitch::class, 'mitest_toggle', 'Toggle'),
            self::ensureField(\craft\fields\Table::class, 'mitest_table', 'Table'),
            self::ensureField(\craft\fields\Dropdown::class, 'mitest_options', 'Options', [
                'options' => [['label' => 'Manual', 'value' => 'manual']],
            ]),
            $textField, $imgPoster,
            self::ensureField(PlainText::class, 'mitest_synopsis', 'Synopsis', ['multiline' => true]),
        ]);

        self::ensureTitlelessEntryType();
        self::ensureEntryTypeOnSection($moviesSection, self::TITLELESS_TYPE);

        self::ensureTwoTabEntryType();
        self::ensureEntryTypeOnSection($moviesSection, self::TWO_TAB_TYPE);
    }

    public static function moviesSectionId(): int
    {
        return (int)Craft::$app->getEntries()->getSectionByHandle(self::MOVIES_SECTION)->id;
    }

    public static function genresSectionId(): int
    {
        return (int)Craft::$app->getEntries()->getSectionByHandle(self::GENRES_SECTION)->id;
    }

    public static function moviesEntryTypeHandle(): string
    {
        return self::MOVIES_TYPE;
    }

    public static function movieEntryType(): EntryType
    {
        return Craft::$app->getEntries()->getEntryTypeByHandle(self::MOVIES_TYPE);
    }

    public static function genresEntryTypeHandle(): string
    {
        return self::GENRES_TYPE;
    }

    public static function peopleSectionId(): int
    {
        return (int)Craft::$app->getEntries()->getSectionByHandle(self::PEOPLE_SECTION)->id;
    }

    public static function titlelessEntryType(): EntryType
    {
        return Craft::$app->getEntries()->getEntryTypeByHandle(self::TITLELESS_TYPE);
    }

    /** The two-tab fixture — see TWO_TAB_TYPE for why it exists. */
    public static function twoTabEntryType(): EntryType
    {
        return Craft::$app->getEntries()->getEntryTypeByHandle(self::TWO_TAB_TYPE);
    }

    public static function peopleEntryTypeHandle(): string
    {
        return self::PEOPLE_TYPE;
    }

    public static function field(string $handle): FieldInterface
    {
        return Craft::$app->getFields()->getFieldByHandle($handle);
    }

    /**
     * A Local filesystem + volume for image-import tests. Storage rather than
     * web/ because nothing here needs a public URL, and it keeps the directory
     * out of the testsite's document root. Saving the volume creates its root
     * VolumeFolder record (craft\services\Volumes ~line 371), outside any test
     * transaction — so folder resolution inside a test writes no new rows.
     *
     * The filesystem is checked/created BEFORE the volume, and independently
     * of whether the volume already exists — deliberately, not just for
     * creation order. craft\services\Fs has no dedicated DB table
     * (Fs::getAllFilesystems() reads straight off the project-config tree),
     * while Volumes/Fields/Sections do, mutated synchronously via their own
     * project-config change-events. The project-config tree itself is only
     * written to the `projectconfig` DB table at end-of-request
     * (ProjectConfig::init() hooks Application::EVENT_AFTER_REQUEST) — which
     * this console-bootstrap test harness never reaches, since it never calls
     * $app->run(). So a bare saveFilesystem() "exists" only for the rest of
     * this one process and is gone on the next boot, while a volume created
     * in the same run survives — leaving every subsequent boot with a volume
     * pointing at a filesystem that was never actually saved, and no way to
     * detect that from the volume's own existence. Guarding on the volume
     * alone (as an early return) would permanently hide that. The explicit
     * saveModifiedConfigData() call forces the same durability sections/
     * fields/volumes get for free from their own tables.
     */
    private static function ensureUploadsVolume(string $handle = self::UPLOADS_VOLUME): Volume
    {
        if (Craft::$app->getFs()->getFilesystemByHandle($handle) === null) {
            $fs = new Local();
            $fs->handle = $handle;
            $fs->name = ($handle === self::UPLOADS_VOLUME ? 'Mitest Uploads' : 'Mitest Second');
            $fs->path = '@storage/' . str_replace('_', '-', $handle);
            $fs->hasUrls = false;

            if (!Craft::$app->getFs()->saveFilesystem($fs)) {
                throw new \RuntimeException('Seeder: could not save filesystem ' .
                    $handle . ': ' . json_encode($fs->getErrors()));
            }

            Craft::$app->getProjectConfig()->saveModifiedConfigData();
        }

        $existing = Craft::$app->getVolumes()->getVolumeByHandle($handle);
        if ($existing !== null) {
            return $existing;
        }

        $volume = new Volume();
        $volume->handle = $handle;
        $volume->name = ($handle === self::UPLOADS_VOLUME ? 'Mitest Uploads' : 'Mitest Second');
        $volume->setFsHandle($handle);

        if (!Craft::$app->getVolumes()->saveVolume($volume)) {
            throw new \RuntimeException('Seeder: could not save volume ' .
                $handle . ': ' . json_encode($volume->getErrors()));
        }

        return Craft::$app->getVolumes()->getVolumeByHandle($handle);
    }

    public static function uploadsVolumeId(): int
    {
        return (int)Craft::$app->getVolumes()->getVolumeByHandle(self::UPLOADS_VOLUME)->id;
    }

    /**
     * The filesystem's own path, resolved — derived from the saved filesystem
     * rather than re-writing the alias, so it cannot drift from what Craft
     * actually writes to.
     */
    public static function uploadsPath(): string
    {
        /** @var Local $fs */
        $fs = Craft::$app->getFs()->getFilesystemByHandle(self::UPLOADS_FS);

        return rtrim(Craft::getAlias($fs->path), '/');
    }

    /**
     * Config for a title layout element. The uid is required — without it the
     * element is dropped during layout hydration and the entry type saves with
     * hasTitleField=false (so assigned titles are silently discarded).
     *
     * @return array<string,mixed>
     */
    private static function titleElement(): array
    {
        return ['type' => EntryTitleField::class, 'uid' => StringHelper::UUID()];
    }

    /**
     * @param array<string,mixed> $settings extra field properties (e.g. sources)
     */
    private static function ensureField(string $class, string $handle, string $name, array $settings = []): FieldInterface
    {
        $existing = Craft::$app->getFields()->getFieldByHandle($handle);
        if ($existing !== null) {
            return $existing;
        }

        /** @var FieldInterface $field */
        $field = new $class();
        $field->handle = $handle;
        $field->name = $name;
        foreach ($settings as $k => $v) {
            $field->$k = $v;
        }

        if (!Craft::$app->getFields()->saveField($field)) {
            throw new \RuntimeException("Seeder: could not save field {$handle}: " . json_encode($field->getErrors()));
        }

        return Craft::$app->getFields()->getFieldByHandle($handle);
    }

    /**
     * Get-or-create an entry type, and guarantee its field layout carries a
     * title element. Craft 5 entry types outlive the sections that reference
     * them and can't be assumed absent, so this repairs an existing title-less
     * type in place rather than only creating a fresh one — keeping the seeder
     * genuinely idempotent.
     */
    private static function ensureEntryType(string $typeHandle, string $typeName): EntryType
    {
        $entryType = Craft::$app->getEntries()->getEntryTypeByHandle($typeHandle);

        if ($entryType === null) {
            $entryType = new EntryType();
            $entryType->handle = $typeHandle;
            $entryType->name = $typeName;
            $entryType->setFieldLayout(new FieldLayout(['type' => Entry::class]));
        }

        $layout = $entryType->getFieldLayout();
        if ($layout->isFieldIncluded('title')) {
            return $entryType;
        }

        // hasTitleField is DERIVED on save from whether the layout includes a
        // title element (craft\services\Entries::save() ~line 1632), so the flag
        // alone is ignored — the layout must actually carry an EntryTitleField.
        // Prepend it to a Content tab, preserving any custom fields already
        // attached. Config-array form is what setTabs hydrates reliably.
        $elements = [self::titleElement()];
        foreach ($layout->getCustomFields() as $f) {
            $elements[] = ['type' => CustomField::class, 'fieldUid' => $f->uid];
        }
        $layout->setTabs([['name' => 'Content', 'elements' => $elements]]);
        $entryType->setFieldLayout($layout);

        if (!Craft::$app->getEntries()->saveEntryType($entryType)) {
            throw new \RuntimeException("Seeder: could not save entry type {$typeHandle}: " . json_encode($entryType->getErrors()));
        }

        return Craft::$app->getEntries()->getEntryTypeByHandle($typeHandle);
    }

    /**
     * Create-if-absent, and deliberately WITHOUT ensureEntryType()'s title-field
     * repair — that repair exists so a section's entry type can't be left
     * title-less by accident, which is exactly the state this fixture needs to
     * hold permanently. An empty field layout is enough: hasTitleField is
     * derived on save from whether the layout carries a title element
     * (craft\services\Entries::save() ~line 1632), and titleFormat defaults to
     * null, so ImportMappingPolicy::storesTitle() reads false without any
     * further setup.
     */
    private static function ensureTitlelessEntryType(): EntryType
    {
        $existing = Craft::$app->getEntries()->getEntryTypeByHandle(self::TITLELESS_TYPE);
        if ($existing !== null) {
            return $existing;
        }

        $entryType = new EntryType();
        $entryType->handle = self::TITLELESS_TYPE;
        $entryType->name = 'Mitest Titleless';
        $entryType->setFieldLayout(new FieldLayout(['type' => Entry::class]));

        if (!Craft::$app->getEntries()->saveEntryType($entryType)) {
            throw new \RuntimeException('Seeder: could not save entry type ' .
                self::TITLELESS_TYPE . ': ' . json_encode($entryType->getErrors()));
        }

        return Craft::$app->getEntries()->getEntryTypeByHandle(self::TITLELESS_TYPE);
    }

    /**
     * Create-if-absent, with two named tabs.
     *
     * Field layouts are set in config-array form for the same reason
     * ensureEntryType() gives: it is what setTabs() hydrates reliably. Tab
     * names are deliberately NOT "Content", so a test can tell these tables
     * apart from every other seeded type's single Content tab.
     *
     * Idempotent by early return, like ensureTitlelessEntryType(): the testsite
     * is long-lived and this must not rewrite a layout on every run.
     */
    private static function ensureTwoTabEntryType(): EntryType
    {
        $existing = Craft::$app->getEntries()->getEntryTypeByHandle(self::TWO_TAB_TYPE);
        if ($existing !== null) {
            return $existing;
        }

        $field = static fn(string $handle): array => [
            'type' => CustomField::class,
            'fieldUid' => self::field($handle)->uid,
        ];

        $layout = new FieldLayout(['type' => Entry::class]);
        $layout->setTabs([
            [
                'name' => 'Details',
                'elements' => [self::titleElement(), $field(self::TEXT_FIELD)],
            ],
            [
                // An unmappable field on a NON-FIRST tab, so the per-tab
                // <details> disclosure is covered somewhere other than tab one.
                'name' => 'Media',
                'elements' => [$field(self::IMG_POSTER_FIELD), $field(self::UNMAPPABLE_FIELD)],
            ],
        ]);

        $entryType = new EntryType();
        $entryType->handle = self::TWO_TAB_TYPE;
        $entryType->name = 'Mitest Two Tab';
        $entryType->setFieldLayout($layout);

        if (!Craft::$app->getEntries()->saveEntryType($entryType)) {
            throw new \RuntimeException('Seeder: could not save entry type ' .
                self::TWO_TAB_TYPE . ': ' . json_encode($entryType->getErrors()));
        }

        return Craft::$app->getEntries()->getEntryTypeByHandle(self::TWO_TAB_TYPE);
    }

    /**
     * Adds an entry type to a section's list of entry types, if it isn't
     * already there. Additive and idempotent — existing entry types on the
     * section are preserved and never reordered, so this can't disturb any
     * test that indexes a section's entry types by position.
     */
    private static function ensureEntryTypeOnSection(Section $section, string $typeHandle): void
    {
        $current = $section->getEntryTypes();

        foreach ($current as $existing) {
            if ($existing->handle === $typeHandle) {
                return;
            }
        }

        $entryType = Craft::$app->getEntries()->getEntryTypeByHandle($typeHandle);
        $section->setEntryTypes([...$current, $entryType]);

        if (!Craft::$app->getEntries()->saveSection($section)) {
            throw new \RuntimeException("Seeder: could not attach entry type {$typeHandle} to section {$section->handle}: " . json_encode($section->getErrors()));
        }
    }

    private static function ensureSection(
        string $sectionHandle,
        string $sectionName,
        string $typeHandle,
        string $typeName,
    ): Section {
        // Ensure/repair the entry type first, even when the section already
        // exists — an existing section may reference a title-less type.
        $entryType = self::ensureEntryType($typeHandle, $typeName);

        $existing = Craft::$app->getEntries()->getSectionByHandle($sectionHandle);
        if ($existing !== null) {
            return $existing;
        }

        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;

        $section = new Section();
        $section->handle = $sectionHandle;
        $section->name = $sectionName;
        $section->type = Section::TYPE_CHANNEL;
        $section->propagationMethod = PropagationMethod::All;
        $section->setSiteSettings([
            $primarySiteId => new Section_SiteSettings([
                'siteId' => $primarySiteId,
                'hasUrls' => false,
                'enabledByDefault' => true,
            ]),
        ]);
        $section->setEntryTypes([$entryType]);

        if (!Craft::$app->getEntries()->saveSection($section)) {
            throw new \RuntimeException("Seeder: could not save section {$sectionHandle}: " . json_encode($section->getErrors()));
        }

        return Craft::$app->getEntries()->getSectionByHandle($sectionHandle);
    }

    /**
     * @param FieldInterface[] $fields
     */
    private static function ensureFieldsOnType(string $typeHandle, array $fields): void
    {
        $entryType = Craft::$app->getEntries()->getEntryTypeByHandle($typeHandle);
        $layout = $entryType->getFieldLayout();

        $have = [];
        foreach ($layout->getCustomFields() as $f) {
            $have[$f->handle] = true;
        }

        $missing = array_values(array_filter($fields, static fn($f) => !isset($have[$f->handle])));
        if ($missing === []) {
            return;
        }

        // Rebuild the single Content tab from config: the title element plus a
        // CustomField config (keyed by field uid) for every mapped field.
        // Config-array form is what setTabs hydrates reliably.
        $elements = [self::titleElement()];
        foreach ($layout->getCustomFields() as $f) {
            $elements[] = ['type' => CustomField::class, 'fieldUid' => $f->uid];
        }
        foreach ($missing as $f) {
            $elements[] = ['type' => CustomField::class, 'fieldUid' => $f->uid];
        }

        $layout->setTabs([['name' => 'Content', 'elements' => $elements]]);
        $entryType->setFieldLayout($layout);

        if (!Craft::$app->getEntries()->saveEntryType($entryType)) {
            throw new \RuntimeException("Seeder: could not attach fields to {$typeHandle}: " . json_encode($entryType->getErrors()));
        }
    }

    /**
     * A saved throwaway entry in the seeded movies section, plus the matching
     * movie link. Both encode conventions the suite must not drift on — the
     * Seeder lookups and saveElement($e, false) for the entry; the
     * TYPE_MOVIE/primary-site/DateTime triple for the link (CLAUDE.md calls the
     * links table load-bearing) — so they live here rather than being copied
     * into each test file. Per-test writes roll back with the transaction.
     */
    public static function movieEntry(string $title): Entry
    {
        $entry = new Entry();
        $entry->sectionId = self::moviesSectionId();
        $entry->typeId = Craft::$app->getEntries()->getEntryTypeByHandle(self::moviesEntryTypeHandle())->id;
        $entry->title = $title;

        if (!Craft::$app->getElements()->saveElement($entry, false)) {
            throw new \RuntimeException('Could not save fixture entry: ' . implode(', ', $entry->getErrorSummary(true)));
        }

        return $entry;
    }

    public static function movieLink(int $tmdbId, int $elementId): LinkRecord
    {
        $link = new LinkRecord();
        $link->tmdbId = $tmdbId;
        $link->elementId = $elementId;
        $link->type = LinkRecord::TYPE_MOVIE;
        $link->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $link->lastImported = new \DateTime();
        $link->save(false);

        return $link;
    }
}
