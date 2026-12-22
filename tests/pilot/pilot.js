(function () {
    'use strict';

    const { sample, compare, apply } = window.MovieReview;
    const get = selector => document.querySelector(selector);
    const choices = get('#changes');
    const submit = get('#apply');
    const result = get('#result');
    const reload = get('#reload');
    const example = get('#example');
    const labels = {
        new: ['New value', 'Update'],
        edited: ['Edited locally', 'Replace edit'],
        cleared: ['Cleared locally', 'Fill empty field'],
        unknown: ['No history', 'Replace value'],
        missing: ['No source value', 'Keep'],
        same: ['Up to date', 'Keep'],
    };
    let movie;
    let review;
    let stale;

    function format(key, value) {
        if (value === null || value === undefined) {
            return 'Unavailable';
        }
        if (value === '') {
            return 'Empty';
        }
        if (key === 'runtime') {
            return value + ' min';
        }
        if (key === 'revenue') {
            return '$' + value.toLocaleString('en-US');
        }
        return String(value);
    }

    function selected() {
        return Array.from(choices.querySelectorAll('input:checked'), control => control.value);
    }

    function updateButton() {
        const count = selected().length;
        submit.disabled = stale || !count || movie.draft;
        submit.textContent = count ? 'Apply ' + count + (count === 1 ? ' change' : ' changes') : 'Apply changes';
    }

    function render(message = '') {
        review = compare(movie);
        stale = false;
        get('#status').textContent = movie.draft ? 'Draft' : 'Published';
        get('#status').classList.toggle('draft', movie.draft);
        get('#year').textContent = movie.id === 413 ? '1994' : '2026';
        get('#entry').textContent = 'Entry ' + movie.id;
        get('#notice').textContent = movie.draft
            ? 'Drafts are read-only here. Review the published entry separately.'
            : 'Changes to a published entry would be visible immediately. Unchecked fields stay as they are.';
        get('#poster-note').textContent = 'Keep “' + movie.current.poster + '” even though the source now lists “' + movie.source.poster + '”.';
        const missing = movie.current.credits.filter(credit => !movie.source.credits.includes(credit));
        get('#credit-note').textContent = 'Keep “' + missing.join(', ') + '” even though it is absent from the new credits.';
        choices.replaceChildren();
        for (const row of review.rows) {
            const el = get('#field').content.firstElementChild.cloneNode(true);
            el.dataset.field = row.key;
            el.querySelector('.name').textContent = row.label;
            el.querySelector('.current').textContent = format(row.key, row.current);
            el.querySelector('.incoming').textContent = format(row.key, row.proposed);
            const [state, action] = labels[row.state];
            const note = el.querySelector('.reason');
            note.textContent = state;
            note.id = 'reason-' + row.key;
            note.classList.toggle('local', ['edited', 'cleared', 'unknown'].includes(row.state));
            const input = el.querySelector('input');
            input.disabled = !row.allowed;
            input.value = row.key;
            const verb = movie.draft ? 'Keep' : action;
            input.setAttribute('aria-label', verb + ' · ' + row.label);
            input.setAttribute('aria-describedby', note.id);
            el.querySelector('.action').textContent = verb;
            choices.append(el);
        }
        get('#simulation').textContent = '';
        result.textContent = message;
        updateButton();
    }

    function reset() {
        movie = sample(example.value);
        render();
    }

    choices.addEventListener('change', () => {
        if (!stale) {
            result.textContent = '';
        }
        updateButton();
    });
    example.addEventListener('change', reset);
    get('#reset').addEventListener('click', reset);
    reload.addEventListener('click', () => {
        render('Review refreshed. Check your choices again.');
        get('#review-heading').focus();
    });

    submit.addEventListener('click', () => {
        const keys = selected();
        const updated = apply(movie, review, keys);
        if (updated) {
            movie = updated;
            render('Updated ' + keys.length + (keys.length === 1 ? ' field' : ' fields') + ' in this example. All other values stayed the same.');
        } else {
            stale = true;
            result.textContent = 'The entry or source changed. Nothing was applied. Review again before selecting fields.';
            updateButton();
        }
        result.focus();
    });

    get('#other-editor').addEventListener('click', () => {
        movie.current.runtime += 3;
        get('#simulation').textContent = 'Another editor changed the runtime after this review opened.';
    });
    get('#next-source').addEventListener('click', () => {
        movie.source.runtime += 2;
        get('#simulation').textContent = 'The source has a newer runtime. Apply or review again to check for changes.';
    });
    reset();
})();
