// Compare two distinct records with the same title and year. No provider requests.
(function () {
    'use strict';

    const samples = {
        412: {
            date: '2026-02-04',
            languages: {
                'en-US': ['The Island Cinema', 'Two sisters reopen the last cinema on their island.'],
                'fr-CA': ['Le cinéma de l’île', 'Deux sœurs rouvrent le dernier cinéma de leur île.'],
            },
            logos: ['en', 'fr'],
            dates: [
                ['CA', 1, '2026-02-04'], ['CA', 2, '2026-03-27'],
                ['CA', 3, '2026-04-24'], ['CA', 3, '2026-04-10'],
                ['US', 2, '2026-03-06'], ['MX', 4, '2026-07-12'],
            ],
        },
        626: {
            date: '2026-05-02',
            languages: {
                'en-US': ['The Island Cinema', 'A projectionist documents the last summer of a seaside theatre.'],
                'es-MX': ['El cine de la isla', 'Un proyeccionista documenta el último verano de un cine junto al mar.'],
            },
            logos: [],
            dates: [['MX', 3, '2026-06-19']],
        },
    };
    const get = selector => document.querySelector(selector);
    const languages = { en: 'English', fr: 'French', es: 'Spanish' };

    function opening(movie, market) {
        if (!market) {
            return [movie.date, 'General release'];
        }
        // Compare calendar days, without conversion to a local instant.
        for (const kind of [3, 2]) {
            const days = movie.dates.filter(([country, type]) => country === market && type === kind)
                .map(([, , day]) => day).sort();
            if (days.length) {
                return [days[0], market + (kind === 3 ? ' · Theatrical' : ' · Theatrical (limited)')];
            }
        }
        return ['No theatrical date', market + ' · Keep the local date'];
    }

    function render() {
        const movie = samples[get('#movie').value];
        const language = get('#language').value || 'en-US';
        const wanted = language.split('-')[0];
        const translation = movie.languages[language];
        const [title, synopsis] = translation || movie.languages['en-US'];
        const [date, method] = opening(movie, get('#region').value);
        get('#title').textContent = title;
        get('#synopsis').textContent = synopsis;
        get('#fallback').textContent = translation
            ? 'Showing ' + languages[wanted] + ' text.'
            : 'No ' + languages[wanted] + ' translation. Showing English for comparison only.';
        get('#general').textContent = movie.date;
        get('#date').textContent = date;
        get('#method').textContent = method;
        const logo = movie.logos.includes(wanted) ? wanted : movie.logos[0];
        get('#logo').textContent = logo ? languages[logo] + (logo === wanted ? '' : ' (fallback)') : 'No logo';
    }

    const controls = document.querySelectorAll('select');
    controls.forEach(control => control.addEventListener('change', render));
    get('#reset').addEventListener('click', () => {
        controls.forEach(control => { control.selectedIndex = 0; });
        render();
    });
    render();
})();
