<?php

namespace tinch\movieimporter\tests\Integration\Support;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets;
use craft\fields\Entries;
use craft\fields\PlainText;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;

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

    public const MOVIES_SECTION = 'mitest_movies';
    public const GENRES_SECTION = 'mitest_genres_section';
    public const MOVIES_TYPE = 'mitest_movie';
    public const GENRES_TYPE = 'mitest_genre';

    public static function run(): void
    {
        // Genres section first: the movies genre fields reference it by uid.
        $genresSection = self::ensureSection(self::GENRES_SECTION, 'Mitest Genres', self::GENRES_TYPE, 'Mitest Genre');
        $moviesSection = self::ensureSection(self::MOVIES_SECTION, 'Mitest Movies', self::MOVIES_TYPE, 'Mitest Movie');

        $genreUid = $genresSection->uid;
        $moviesUid = $moviesSection->uid;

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

        self::ensureFieldsOnType(self::MOVIES_TYPE, [$textField, $assetsField, $genresField, $genresStar, $genresOther]);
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

    public static function genresEntryTypeHandle(): string
    {
        return self::GENRES_TYPE;
    }

    public static function field(string $handle): FieldInterface
    {
        return Craft::$app->getFields()->getFieldByHandle($handle);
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

    private static function ensureSection(
        string $sectionHandle,
        string $sectionName,
        string $typeHandle,
        string $typeName,
    ): Section {
        $existing = Craft::$app->getEntries()->getSectionByHandle($sectionHandle);
        if ($existing !== null) {
            return $existing;
        }

        $entryType = Craft::$app->getEntries()->getEntryTypeByHandle($typeHandle);
        if ($entryType === null) {
            $entryType = new EntryType();
            $entryType->handle = $typeHandle;
            $entryType->name = $typeName;
            $entryType->hasTitleField = true;
            $entryType->setFieldLayout(new FieldLayout(['type' => Entry::class]));
            if (!Craft::$app->getEntries()->saveEntryType($entryType)) {
                throw new \RuntimeException("Seeder: could not save entry type {$typeHandle}: " . json_encode($entryType->getErrors()));
            }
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

        $tabs = $layout->getTabs();
        $tab = $tabs[0] ?? new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $elements = $tab->getElements();
        foreach ($missing as $f) {
            $elements[] = new CustomField($f);
        }
        $tab->setElements($elements);
        $layout->setTabs([$tab]);
        $entryType->setFieldLayout($layout);

        if (!Craft::$app->getEntries()->saveEntryType($entryType)) {
            throw new \RuntimeException("Seeder: could not attach fields to {$typeHandle}: " . json_encode($entryType->getErrors()));
        }
    }
}
