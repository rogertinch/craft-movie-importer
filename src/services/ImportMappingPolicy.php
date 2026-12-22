<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Asset;
use craft\elements\conditions\entries\SectionConditionRule;
use craft\elements\conditions\entries\TypeConditionRule;
use craft\elements\Entry;
use craft\fields\Assets;
use craft\fields\BaseRelationField;
use craft\fields\Date;
use craft\fields\Number;
use craft\fields\PlainText;
use craft\models\EntryType;
use craft\models\Section;
use tinch\movieimporter\tmdb\dto\MovieDetail;

/**
 * The single source of truth for what a TMDB movie may be written to on the
 * destination entry type. Both the settings UI (settings.twig) and the import
 * (ImportService) consult it, so the rules can never drift between the two —
 * a mapping or title that the UI presents as valid must behave identically at
 * write time, and vice versa.
 */
final class ImportMappingPolicy
{
    /** @return list<string> Only expose field contracts we know how to round-trip. */
    public function scalarPaths(FieldInterface $field): array
    {
        return match ($field::class) {
            PlainText::class => array_keys(MovieDetail::mappablePaths()),
            Number::class => ['runtime', 'budget', 'revenue', 'vote_average', 'vote_count', 'id'],
            Date::class => $field->showDate ? ['release_date'] : [],
            default => [],
        };
    }

    public function isScalarMappable(FieldInterface $field): bool
    {
        return $this->scalarPaths($field) !== [];
    }

    /** A missing or incompatible value must never clear an editorial value. */
    public function scalarValue(FieldInterface $field, string $path, string|int|float $value, Entry $entry): mixed
    {
        if (!in_array($path, $this->scalarPaths($field), true)) {
            return null;
        }

        if ($field instanceof Date) {
            // TMDB provides a calendar date, with no UTC offset or time of day.
            $value = \DateTime::createFromFormat('!Y-m-d', (string)$value, new \DateTimeZone(Craft::$app->getTimeZone()));
            if (!$value || ($field->min && $value->format('Y-m-d') < $field->min->format('Y-m-d'))
                || ($field->max && $value->format('Y-m-d') > $field->max->format('Y-m-d'))) {
                return null;
            }
        } elseif ($field instanceof Number) {
            $value = $field->serializeValue($value, $entry);
            if (($field->min !== null && $value < $field->min) || ($field->max !== null && $value > $field->max)) {
                return null;
            }
        } else {
            $value = (string)$value;
            if (($field->charLimit && mb_strlen($value) > $field->charLimit)
                || ($field->byteLimit && strlen($value) > $field->byteLimit)) {
                return null;
            }
        }
        return $field->normalizeValue($value, $entry);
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
        return $field instanceof Assets
            && (!$field->restrictFiles || in_array(Asset::KIND_IMAGE, $field->allowedKinds ?? [], true));
    }

    /**
     * Use the related element type to support Entries-compatible relation fields.
     */
    public function isEntriesRelation(FieldInterface $field): bool
    {
        return $field instanceof BaseRelationField
            && $field::elementType() === Entry::class;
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
        // Craft's Entries CP input additionally filters by the signed-in user.
        // Workers have no CP session. ImportAccess checks the queued actor separately.
        $sources = $field->allowMultipleSources ? $field->sources : [$field->source];

        // '*' means "all sources"; otherwise sources is a list of keys such as
        // "section:<uid>".
        if ($sources === '*') {
            return true;
        }

        return in_array("section:{$section->uid}", (array)$sources, true);
    }

    public function canRelate(BaseRelationField $field, Destination $destination): bool
    {
        if (!$destination->available() || !$this->canRelateToSection($field, $destination->section)) {
            return false;
        }
        if ($field->targetSiteId && Craft::$app->getIsMultiSite()
            && $field->targetSiteId !== Craft::$app->getSites()->getSiteById($destination->siteId)->uid) {
            return false;
        }
        // Only these rules depend exclusively on already-known attributes.
        foreach ($field->getSelectionCondition()?->getConditionRules() ?? [] as $rule) {
            if ($rule instanceof TypeConditionRule || $rule instanceof SectionConditionRule) {
                $candidate = new Entry([
                    'siteId' => $destination->siteId,
                    'sectionId' => $destination->section->id,
                    'typeId' => $destination->entryType->id,
                ]);
                if (!$rule->matchElement($candidate)) {
                    return false;
                }
            }
        }
        return true;
    }
}
