<?php

namespace tinch\movieimporter\services;

use craft\elements\Entry;
use craft\fields\BaseRelationField;

/** One ordered union per field. Disabled hand-picked entries also consume space. */
final class RelationCapacity
{
    /** @var array<int, true> */
    private array $ids;
    private int $initialCount;
    private bool $skipped = false;

    public function __construct(Entry $entry, private readonly BaseRelationField $field)
    {
        $ids = $entry->id ? (clone $entry->getFieldValue($field->handle))->status(null)->limit(null)->ids() : [];
        $this->ids = array_fill_keys(array_map('intval', $ids), true);
        $this->initialCount = count($this->ids);
    }

    public function accepts(?int $knownId): bool
    {
        if (!$this->field->maxRelations || count($this->ids) < $this->field->maxRelations || ($knownId !== null && isset($this->ids[$knownId]))) {
            return true;
        }
        $this->skipped = true;
        return false;
    }

    public function add(int $id): void
    {
        if ($this->accepts($id)) {
            $this->ids[$id] = true;
        }
    }

    public function apply(Entry $entry, array &$warnings, ?ImportWarnings $notices = null): void
    {
        if ($this->skipped) {
            $notices?->add('full', $this->field);
            $warnings[] = "Skipped incoming entries for “{$this->field->handle}” because the field is full.";
        }
        if (count($this->ids) > $this->initialCount) {
            $entry->setFieldValue($this->field->handle, array_keys($this->ids));
        }
    }
}
