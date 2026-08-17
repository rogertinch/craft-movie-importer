<?php

namespace tinch\movieimporter\models;

use tinch\movieimporter\tmdb\dto\Credit;

/**
 * Which credit role each Entries field on the movie entry type receives, keyed
 * Craft field handle => role. The people-side mirror of ImageMap: a pure,
 * Craft-free value object that filters a raw settings array down to valid
 * entries, so "is this a known role" lives in one tested place rather than
 * inline in the Craft-coupled ImportService.
 *
 * A field holds exactly one role. Two fields may share a role; that is
 * harmless and deliberately not guarded against.
 */
final class PeopleMap
{
    /**
     * Curated crew jobs, chosen editorially rather than by frequency — the most
     * frequent crew jobs across six sampled films are Stunts (108), Production
     * Assistant (42) and Stunt Double (25), none of which a film site credits.
     *
     * @var list<string>
     */
    public const JOBS = [
        'Director',
        'Screenplay',
        'Writer',
        'Story',
        'Novel',
        'Producer',
        'Executive Producer',
        'Director of Photography',
        'Editor',
        'Original Music Composer',
        'Production Designer',
        'Costume Designer',
        'Casting',
    ];

    /**
     * TMDB exposes no endpoint that enumerates departments, so this mirrors its
     * fixed set — and is the set observed across the six films sampled on
     * 2026-08-17.
     *
     * @var list<string>
     */
    public const DEPARTMENTS = [
        'Directing',
        'Writing',
        'Production',
        'Camera',
        'Editing',
        'Sound',
        'Art',
        'Costume & Make-Up',
        'Visual Effects',
        'Lighting',
        'Crew',
    ];

    /**
     * @param array<string, string> $map Craft field handle => role
     */
    private function __construct(private readonly array $map)
    {
    }

    public static function fromArray(array $config): self
    {
        $allowed = self::roles();
        $clean = [];

        foreach ($config as $handle => $role) {
            $handle = (string)$handle;
            $role = is_string($role) ? trim($role) : '';

            if ($handle === '' || !in_array($role, $allowed, true)) {
                continue;
            }

            $clean[$handle] = $role;
        }

        return new self($clean);
    }

    /**
     * Every role a field may be mapped to, in display order: cast first, then
     * the curated jobs, then the departments. The settings UI renders these as
     * three optgroups, and this is the single list both it and fromArray()
     * validate against.
     *
     * @return list<string>
     */
    public static function roles(): array
    {
        return [
            Credit::ROLE_CAST,
            ...array_map(static fn(string $job): string => Credit::JOB_PREFIX . $job, self::JOBS),
            ...array_map(static fn(string $dept): string => Credit::DEPT_PREFIX . $dept, self::DEPARTMENTS),
        ];
    }

    /**
     * @return array<string, string> Craft field handle => role
     */
    public function toArray(): array
    {
        return $this->map;
    }

    public function isEmpty(): bool
    {
        return $this->map === [];
    }
}
