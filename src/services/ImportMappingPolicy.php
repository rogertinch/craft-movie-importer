<?php

namespace tinch\movieimporter\services;

use craft\base\ElementContainerFieldInterface;
use craft\base\FieldInterface;
use craft\base\RelationalFieldInterface;
use craft\elements\Entry;
use craft\fields\Assets;
use craft\fields\BaseRelationField;
use craft\models\EntryType;
use craft\models\Section;

/**
 * The single source of truth for what a TMDB movie may be written to on the
 * destination entry type. Both the settings UI (settings.twig) and the import
 * (ImportService) consult it, so the rules can never drift between the two —
 * a mapping or title that the UI presents as valid must behave identically at
 * write time, and vice versa.
 */
final class ImportMappingPolicy
{
    /**
     * Whether a TMDB scalar may be mapped onto the given field.
     *
     * Relational fields (Assets, Categories, Entries, Tags, Users, Link) and
     * element container fields (Matrix, Addresses) either throw or silently
     * drop a plain string handed to setFieldValue(), so they are never
     * eligible.
     */
    public function isScalarMappable(FieldInterface $field): bool
    {
        return !($field instanceof RelationalFieldInterface)
            && !($field instanceof ElementContainerFieldInterface);
    }

    /**
     * Whether the entry type will actually retain a title on save.
     *
     * Entry::updateTitle() nulls the title unless the type has a title field
     * (which keeps the assigned value) or a title format (which generates one);
     * with neither, the movie title assigned during import is silently
     * discarded. Mirrors that condition so the settings UI and the import warn
     * on exactly the same entry types.
     */
    public function storesTitle(EntryType $entryType): bool
    {
        return $entryType->hasTitleField || (bool)$entryType->titleFormat;
    }

    /**
     * Whether a TMDB image may be mapped onto the given field. Only an Assets
     * field can receive a downloaded poster, backdrop or logo; this is the
     * mirror of isScalarMappable() for the image-mapping UI and applyImages().
     * It is deliberately type-agnostic — every image type answers to the same
     * rule, which is why adding the logo needed no change here.
     */
    public function isImageMappable(FieldInterface $field): bool
    {
        return $field instanceof Assets;
    }

    /**
     * Whether the given field may hold a relation to entries — i.e. it is a
     * relational field whose related element type is Entry (the Entries field,
     * and any subclass). Consulted by settings.twig (to filter the genre and
     * people field dropdowns) and by ImportService::applyGenres()/applyPeople().
     *
     * Keyed on BaseRelationField + elementType() rather than `instanceof
     * Entries` so it survives Craft 6's rename of craft\fields\Entries to
     * CraftCms\Cms\Field\Entries.
     */
    public function isEntriesRelation(FieldInterface $field): bool
    {
        return $field instanceof BaseRelationField
            && $field::elementType() === Entry::class;
    }

    /**
     * The genre relation's field rule, which is exactly the entries-relation
     * rule. Kept as a named alias so the genre call sites and their tests read
     * in their own vocabulary and did not have to churn when people arrived.
     */
    public function isGenreMappable(FieldInterface $field): bool
    {
        return $this->isEntriesRelation($field);
    }

    /**
     * Whether the given genre field can actually relate entries from the given
     * section. An Entries field restricts its sources; if the genre section
     * isn't among them, the relation silently fails to save on import. The
     * settings UI calls this to warn at configuration time.
     */
    public function canRelateToSection(FieldInterface $field, Section $section): bool
    {
        if (!$this->isEntriesRelation($field)) {
            return false;
        }

        /** @var BaseRelationField $field */
        // Craft's own source resolution — reads $source vs $sources depending on
        // allowMultipleSources, so we don't reimplement (or drift from) that rule.
        $sources = $field->getInputSources();

        // '*' means "all sources"; otherwise sources is a list of keys such as
        // "section:<uid>".
        if ($sources === '*') {
            return true;
        }

        return in_array("section:{$section->uid}", (array)$sources, true);
    }
}
