/** global: Craft */
/**
 * Movie Importer — shared import submission, polling, and announcements.
 */
(function () {
    'use strict';

    const POLL_STEPS_MS = [1200, 1800, 2600, 3600, 5000, 6500, 8000, 10000];
    const POLL_TOTAL_MS = POLL_STEPS_MS.reduce(function (total, ms) {
        return total + ms;
    }, 0);
    const ANNOUNCE_STAGGER_MS = 800;

    const active = new Map();
    const pendingAnnouncements = new Set();
    let pollTimer = null;
    let nextAnnounceSlot = 0;

    function nowMs() {
        return window.performance && typeof window.performance.now === 'function'
            ? window.performance.now()
            : Date.now();
    }

    function isLive(subscriber) {
        return typeof subscriber.isConnected !== 'function' || subscriber.isConnected();
    }

    function pruneSubscribers(entry) {
        entry.subscribers.forEach(function (subscriber) {
            if (!isLive(subscriber)) {
                entry.subscribers.delete(subscriber);
            }
        });
    }

    function pruneDetached() {
        active.forEach(function (entry, tmdbId) {
            pruneSubscribers(entry);
            if (entry.subscribers.size === 0) {
                active.delete(tmdbId);
            }
        });

        pendingAnnouncements.forEach(function (announcement) {
            if (!announcement.isConnected()) {
                window.clearTimeout(announcement.timerId);
                pendingAnnouncements.delete(announcement);
            }
        });
    }

    function reschedule() {
        if (pollTimer !== null) {
            window.clearTimeout(pollTimer);
            pollTimer = null;
        }

        let soonest = Infinity;
        active.forEach(function (entry) {
            if (entry.dueAt !== null && entry.dueAt < soonest) {
                soonest = entry.dueAt;
            }
        });

        if (soonest !== Infinity) {
            pollTimer = window.setTimeout(tick, Math.max(0, soonest - nowMs()));
        }
    }

    function resolveEntry(entry, outcome) {
        active.delete(entry.tmdbId);
        pruneSubscribers(entry);
        entry.subscribers.forEach(function (subscriber) {
            if (typeof subscriber.onResolve === 'function') {
                subscriber.onResolve(outcome);
            }
        });
    }

    function advance(entry, now) {
        if (now - entry.startedAt >= POLL_TOTAL_MS) {
            resolveEntry(entry, {
                state: 'pending',
                error: null,
                editUrl: null,
                jobId: entry.jobId,
            });
            return;
        }

        entry.step = Math.min(entry.step + 1, POLL_STEPS_MS.length - 1);
        entry.dueAt = now + POLL_STEPS_MS[entry.step];
    }

    function tick() {
        pollTimer = null;
        pruneDetached();

        const items = [];
        const tickAt = nowMs();
        active.forEach(function (entry) {
            if (entry.dueAt !== null && entry.dueAt <= tickAt) {
                items.push({ tmdbId: entry.tmdbId, jobId: entry.jobId });
                entry.dueAt = null;
            }
        });

        if (items.length === 0) {
            return;
        }

        const onResponse = function (response) {
            const statuses = (response && response.data && response.data.statuses) || {};
            const now = nowMs();

            items.forEach(function (item) {
                const entry = active.get(item.tmdbId);
                if (!entry) {
                    return;
                }

                const status = statuses[String(item.tmdbId)];
                const state = status && status.state;

                if (!state || state === 'pending' || state === 'unknown') {
                    advance(entry, now);
                    return;
                }

                resolveEntry(entry, {
                    state: state,
                    error: status.error || null,
                    editUrl: status.editUrl || null,
                    jobId: entry.jobId,
                });
            });
        };

        const onFailure = function () {
            const now = nowMs();

            items.forEach(function (item) {
                const entry = active.get(item.tmdbId);
                if (entry) {
                    advance(entry, now);
                }
            });
        };

        Craft.sendActionRequest('POST', 'movie-importer/status', { data: { items: items } })
            .then(onResponse, onFailure)
            .then(reschedule, reschedule);
    }

    function start(entry) {
        const now = nowMs();
        entry.step = 0;
        entry.startedAt = now;
        entry.dueAt = now + POLL_STEPS_MS[0];
        reschedule();
    }

    function subscriberFrom(options) {
        return {
            isConnected: options.isConnected,
            onQueued: options.onQueued,
            onResolve: options.onResolve,
            onSubmitError: options.onSubmitError,
        };
    }

    function watch(options) {
        const subscriber = subscriberFrom(options);
        const existing = active.get(options.tmdbId);

        if (existing) {
            existing.subscribers.add(subscriber);
            return;
        }

        const entry = {
            tmdbId: options.tmdbId,
            jobId: options.jobId,
            subscribers: new Set([subscriber]),
            step: 0,
            startedAt: null,
            dueAt: null,
            submitPromise: null,
        };
        active.set(entry.tmdbId, entry);
        start(entry);
    }

    function submit(options) {
        const subscriber = subscriberFrom(options);
        const existing = active.get(options.tmdbId);

        if (existing) {
            existing.subscribers.add(subscriber);
            if (existing.jobId !== null && typeof subscriber.onQueued === 'function') {
                subscriber.onQueued(existing.jobId);
            }
            return existing.submitPromise || Promise.resolve();
        }

        const entry = {
            tmdbId: options.tmdbId,
            jobId: null,
            subscribers: new Set([subscriber]),
            step: 0,
            startedAt: null,
            dueAt: null,
            submitPromise: null,
        };
        active.set(entry.tmdbId, entry);

        entry.submitPromise = Craft.sendActionRequest('POST', 'movie-importer/import', {
            data: {
                reimport: options.reimport === true,
                tmdbId: options.tmdbId,
                title: options.title,
            },
        }).then(function (response) {
            if (!response || !response.data
                || !Object.prototype.hasOwnProperty.call(response.data, 'jobId')) {
                throw new Error('Movie Importer received an invalid import response.');
            }

            entry.jobId = response.data.jobId;
            entry.subscribers.forEach(function (current) {
                if (typeof current.onQueued === 'function') {
                    current.onQueued(entry.jobId);
                }
            });
            if (Craft.cp && typeof Craft.cp.runQueue === 'function') {
                Craft.cp.runQueue();
            }
            start(entry);
        }).catch(function (error) {
            active.delete(entry.tmdbId);
            pruneSubscribers(entry);
            entry.subscribers.forEach(function (current) {
                if (typeof current.onSubmitError === 'function') {
                    current.onSubmitError(error);
                }
            });
            reschedule();
            throw error;
        });

        return entry.submitPromise;
    }

    function announce(options) {
        const now = nowMs();
        const slot = Math.max(now, nextAnnounceSlot);
        const delay = Math.max(0, slot - now);
        nextAnnounceSlot = slot + ANNOUNCE_STAGGER_MS;

        if (delay === 0) {
            if (options.isConnected()) {
                Craft.cp.announce(options.message);
            }
            return;
        }

        const announcement = {
            isConnected: options.isConnected,
            timerId: null,
        };
        announcement.timerId = window.setTimeout(function () {
            pendingAnnouncements.delete(announcement);
            if (announcement.isConnected()) {
                Craft.cp.announce(options.message);
            }
        }, delay);
        pendingAnnouncements.add(announcement);
    }

    window.MovieImporterImportTracker = {
        submit: submit,
        watch: watch,
        announce: announce,
    };
})();
