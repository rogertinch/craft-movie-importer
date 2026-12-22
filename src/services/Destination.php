<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\models\EntryType;
use craft\models\Section;

/** Retain partial selections for settings recovery, but require a valid pair for writes. */
final readonly class Destination
{
    private function __construct(
        public ?Section $section,
        public ?EntryType $entryType,
        public int $siteId,
    ) {
    }

    public static function resolve(?int $sectionId, ?string $handle, int $siteId, ?string $typeUid = null): self
    {
        $section = $sectionId ? Craft::$app->getEntries()->getSectionById($sectionId) : null;
        foreach ($section?->getEntryTypes() ?? [] as $type) {
            if ($typeUid !== null ? $type->uid === $typeUid : $type->handle === $handle) {
                return new self($section, $type, $siteId);
            }
        }
        return new self($section, null, $siteId);
    }

    public static function selectable(Section $section, int $siteId): bool
    {
        return $section->type !== Section::TYPE_SINGLE && in_array($siteId, $section->getSiteIds(), true);
    }

    public function supportsSite(): bool
    {
        return $this->section && in_array($this->siteId, $this->section->getSiteIds(), true);
    }

    public function available(): bool
    {
        return $this->entryType && self::selectable($this->section, $this->siteId);
    }
}
