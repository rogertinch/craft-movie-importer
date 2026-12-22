(function () {
    'use strict';

    const data = document.querySelector('[data-mi-settings]');
    if (!data) {
        return;
    }
    const form = data.closest('form') || document;
    const { typesBySection, assetFieldsByType } = JSON.parse(data.dataset.miSettings);

    function select(base) {
        return form.querySelector('select[name="' + base + '"], select[name$="[' + base + ']"]');
    }

    // Keep the original prompt and disabled state. A saved headshot can be
    // carried by a hidden input until the first People destination is saved.
    function cascade(sourceName, targetName, choices, prefix) {
        const source = select(sourceName);
        const target = select(targetName);
        if (!source || !target) {
            return;
        }
        const savedSource = source.value;
        const savedTarget = target.value;
        source.addEventListener('change', function () {
            const selected = source.value === savedSource ? savedTarget : target.value;
            while (target.options.length > 1) {
                target.remove(1);
            }
            for (const item of choices[prefix + source.value] || []) {
                target.add(new Option(item.label, item.value, false, item.value === selected));
            }
            // A changed People section must also rebuild the headshot list.
            target.dispatchEvent(new Event('change'));
        });
    }

    cascade('defaultSectionUid', 'defaultEntryTypeUid', typesBySection, 's');
    cascade('genreSectionUid', 'genreEntryTypeUid', typesBySection, 's');
    cascade('peopleSectionUid', 'peopleEntryTypeUid', typesBySection, 's');
    cascade('peopleEntryTypeUid', 'personImageFieldHandle', assetFieldsByType, 't');

    const section = select('defaultSectionUid');
    const type = select('defaultEntryTypeUid');
    if (!section || !type) {
        return;
    }
    const savedSection = section.value;
    const savedType = type.value;
    const note = form.querySelector('[data-mi-stale-note]');
    let stale = false;
    function updateMappings() {
        const changed = section.value !== savedSection || type.value !== savedType;
        // Both selects can emit a change for one gesture. Announce it once.
        if (changed === stale) {
            return;
        }
        stale = changed;
        if (note && stale) {
            note.hidden = false;
            note.textContent = note.dataset.miStaleConfigured === '1'
                ? note.dataset.miStaleMessage
                : note.dataset.miStaleMessageFirst;
        } else if (note) {
            note.textContent = '';
            note.hidden = true;
        }
        form.querySelectorAll('[data-mi-entry-type-region]').forEach(function (region) {
            region.classList.toggle('mi-stale', stale);
            // Inert keeps existing values in form submissions.
            region.inert = stale;
        });
    }
    section.addEventListener('change', updateMappings);
    type.addEventListener('change', updateMappings);
})();
