<?php

namespace tinch\movieimporter\services;

use craft\base\ElementContainerFieldInterface;
use craft\base\FieldInterface;
use craft\base\RelationalFieldInterface;

/**
 * The single source of truth for which Craft fields a TMDB scalar may be
 * mapped onto. Both the settings UI (settings.twig, which hides ineligible
 * fields from the mapping form) and the import (ImportService::applyFields(),
 * which skips them at write time) consult this, so the rule can never drift
 * between the two — a mapping saved while a field was eligible must not be
 * silently written once that field's type has changed.
 *
 * Relational fields (Assets, Categories, Entries, Tags, Users, Link) and
 * element container fields (Matrix, Addresses) either throw or silently drop
 * a plain string handed to setFieldValue(), so they are never eligible.
 */
final class FieldMappingPolicy
{
    public function isScalarMappable(FieldInterface $field): bool
    {
        return !($field instanceof RelationalFieldInterface)
            && !($field instanceof ElementContainerFieldInterface);
    }
}
