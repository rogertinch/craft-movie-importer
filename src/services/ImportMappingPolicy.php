<?php

namespace tinch\movieimporter\services;

use craft\base\ElementContainerFieldInterface;
use craft\base\FieldInterface;
use craft\base\RelationalFieldInterface;
use craft\fields\Assets;
use craft\models\EntryType;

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
     * field can receive a downloaded poster/backdrop; this is the mirror of
     * isScalarMappable() for the image-mapping UI and applyImages().
     */
    public function isImageMappable(FieldInterface $field): bool
    {
        return $field instanceof Assets;
    }
}
