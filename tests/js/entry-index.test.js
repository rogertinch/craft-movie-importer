// @vitest-environment jsdom

import path from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { loadScript } from './helpers/load-script.js';

const script = path.resolve('src/web/assets/entryindex/dist/entry-index.js');

describe('optional Entries integration', () => {
    let index;
    let attach;
    let update;
    let slideout;

    beforeEach(() => {
        document.body.innerHTML = '<template data-movie-importer-slideout data-mi-section-handle="movies" data-mi-primary-site="1" data-mi-heading="Import"><input data-mi-query></template>';
        window.Garnish = { on: (_target, _event, callback) => { attach = callback; } };
        window.Craft = {
            t: (_category, text) => text,
            BaseElementIndex: class {},
            MovieImporter: { boot: vi.fn() },
            ui: {
                createButton() {
                    const button = document.createElement('button');
                    return {
                        0: button,
                        addClass: (name) => button.classList.add(name),
                        remove: () => button.remove(),
                        on: (name, callback) => button.addEventListener(name, callback),
                    };
                },
            },
            Slideout: class {
                constructor(content, settings) {
                    slideout = this;
                    this.settings = settings;
                    this.$outerContainer = { attr: vi.fn() };
                    this.content = content;
                    document.body.append(content);
                }
                on(_name, callback) { this.reopen = callback; }
                close() { this.content.hidden = true; }
                open() {
                    this.content.hidden = false;
                    // With reduced motion Craft focuses the first button before emitting open.
                    this.content.querySelector('button').focus();
                    this.reopen();
                }
            },
        };
        index = {
            settings: { context: 'index' }, siteId: 1,
            $source: { data: () => 'movies' },
            on: (_event, callback) => { update = callback; },
            getButtonContainer: () => ({ addClass: vi.fn() }),
            addButton: (button) => document.body.append(button[0]),
            updateElements: vi.fn().mockResolvedValue(undefined),
        };
    });

    afterEach(() => {
        delete window.Craft;
        delete window.Garnish;
        document.body.innerHTML = '';
    });

    it('leaves the standalone search available without Garnish', () => {
        delete window.Garnish;
        expect(() => loadScript(script)).not.toThrow();
        window.Craft.MovieImporter.boot(document.body);
        expect(window.Craft.MovieImporter.boot).toHaveBeenCalledOnce();
    });

    it.each(['addButton', 'getButtonContainer', 'on', 'updateElements'])('skips an incompatible index without %s', (key) => {
        delete index[key];
        loadScript(script);
        expect(() => attach({ target: index })).not.toThrow();
        expect(document.querySelector('.mi-index-button')).toBeNull();
    });

    it('hides the shortcut on other sources and sites, then reopens the original search', () => {
        loadScript(script);
        attach({ target: index });
        const button = () => document.querySelector('.mi-index-button');
        button().click();
        slideout.content.querySelector('button').click();
        index.$source = { data: () => 'news' };
        update();
        expect(button()).toBeNull();
        index.$source = { data: () => 'movies' };
        index.siteId = 2;
        update();
        expect(button()).toBeNull();
        const resolve = () => slideout.content.dispatchEvent(new CustomEvent('movie-importer:resolved', {
            detail: { state: 'imported', fresh: true },
        }));
        resolve();
        expect(index.updateElements).not.toHaveBeenCalled();
        index.siteId = 1;
        update();
        button().click();
        expect(slideout.content.hidden).toBe(false);
        expect(document.activeElement).toBe(slideout.content.querySelector('input'));
        expect(window.Craft.MovieImporter.boot).toHaveBeenCalledOnce();
        resolve();
        expect(index.updateElements).toHaveBeenCalledOnce();
    });
});
