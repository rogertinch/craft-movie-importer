// @vitest-environment jsdom

import path from 'node:path';
import { beforeEach, describe, expect, it } from 'vitest';
import { loadScript } from './helpers/load-script.js';

const script = path.resolve('src/web/assets/settings/dist/settings.js');
const control = (name) => document.querySelector('select[name="settings[' + name + ']"]');

function choose(name, value) {
    const select = control(name);
    select.value = value;
    select.dispatchEvent(new Event('change', { bubbles: true }));
}

describe('settings cascades', () => {
    beforeEach(() => {
        document.body.innerHTML = `<form>
            <div data-mi-settings hidden></div>
            <select name="settings[defaultSectionUid]"><option value="a">Movies</option><option value="b">Other</option></select>
            <select name="settings[defaultEntryTypeUid]"><option value=""></option><option value="m" selected>Film</option></select>
            <div data-mi-stale-note role="status" hidden data-mi-stale-configured="1" data-mi-stale-message="Save changes"></div>
            <div data-mi-entry-type-region><input name="mapping" value="tagline"></div>
            <select name="settings[peopleSectionUid]"><option value="p">People</option><option value="q">Others</option></select>
            <select name="settings[peopleEntryTypeUid]"><option value=""></option><option value="actor" selected>Actor</option></select>
            <select name="settings[personImageFieldHandle]"><option value=""></option><option value="photo" selected>Photo</option></select>
        </form>`;
        document.querySelector('[data-mi-settings]').dataset.miSettings = JSON.stringify({
            typesBySection: {
                sa: [{ label: 'Film', value: 'm' }],
                sb: [{ label: '<b>Other</b>', value: 'other' }],
                sp: [{ label: 'Actor', value: 'actor' }],
                sq: [{ label: 'Writer', value: 'writer' }],
            },
            assetFieldsByType: {
                tactor: [{ label: 'Photo', value: 'photo' }],
                twriter: [{ label: 'Portrait', value: 'portrait' }],
            },
        });
    });

    it('restores the saved movie type and mapping after a reversible change', () => {
        loadScript(script);
        const note = document.querySelector('[role=status]');
        const observer = new MutationObserver(() => {});
        observer.observe(note, { childList: true });
        const region = document.querySelector('[data-mi-entry-type-region]');
        choose('defaultSectionUid', 'b');
        expect(note.hidden).toBe(false);
        expect(note.textContent).toBe('Save changes');
        expect(observer.takeRecords()).toHaveLength(1);
        expect(region.inert).toBe(true);
        expect(control('defaultEntryTypeUid').options[1].text).toBe('<b>Other</b>');
        expect(new FormData(document.querySelector('form')).get('mapping')).toBe('tagline');
        choose('defaultSectionUid', 'a');
        expect(control('defaultEntryTypeUid').value).toBe('m');
        expect(region.inert).toBe(false);
        expect(note.hidden).toBe(true);
        observer.disconnect();
    });

    it('refreshes headshots on both people changes and restores the saved field', () => {
        loadScript(script);
        choose('peopleSectionUid', 'q');
        expect(control('personImageFieldHandle').options).toHaveLength(1);
        choose('peopleEntryTypeUid', 'writer');
        expect(control('personImageFieldHandle').options[1].value).toBe('portrait');
        choose('peopleSectionUid', 'p');
        expect(control('personImageFieldHandle').value).toBe('photo');
        expect(document.querySelector('[role=status]').hidden).toBe(true);
    });

    it('never submits a second headshot value during first setup', () => {
        control('personImageFieldHandle').disabled = true;
        document.querySelector('form').insertAdjacentHTML('beforeend',
            '<input type="hidden" name="settings[personImageFieldHandle]" value="saved">');
        loadScript(script);
        choose('peopleSectionUid', 'q');
        choose('peopleEntryTypeUid', 'writer');
        expect(new FormData(document.querySelector('form')).getAll('settings[personImageFieldHandle]')).toEqual(['saved']);
    });
});
