<?php

namespace tinch\movieimporter\tmdb\dto;

/**
 * One cast or crew credit from TMDB's credits payload.
 *
 * A role is a prefixed string rather than a pair of columns, so the settings
 * mapping stays a flat `handle => role` array exactly like ImageMap's — one
 * <select> per field, and a role that matches nothing is impossible to express.
 *
 * Both axes are offered because neither alone is sufficient, measured across
 * six films on 2026-08-17: `job:Writer` matches nothing on Fight Club, The
 * Godfather or Parasite (whose Writing departments are {Novel, Screenplay},
 * {Novel, Screenplay, Story Editor} and {Adaptation, Screenplay, Story}), while
 * `dept:Directing` on Fight Club pulls in five people including two assistant
 * directors and a script supervisor.
 */
final class Credit
{
    use NullifiesBlankStrings;

    public const ROLE_CAST = 'cast';
    public const JOB_PREFIX = 'job:';
    public const DEPT_PREFIX = 'dept:';

    public function __construct(
        public readonly int $personId,
        public readonly string $name,
        public readonly ?string $profilePath,
        public readonly ?int $order,
        public readonly ?string $job,
        public readonly ?string $department,
        public readonly bool $isCast,
    ) {
    }

    public static function cast(array $data): self
    {
        return new self(
            personId: (int)($data['id'] ?? 0),
            name: (string)($data['name'] ?? ''),
            profilePath: self::nullify($data['profile_path'] ?? null),
            order: isset($data['order']) ? (int)$data['order'] : null,
            job: null,
            department: null,
            isCast: true,
        );
    }

    public static function crew(array $data): self
    {
        return new self(
            personId: (int)($data['id'] ?? 0),
            name: (string)($data['name'] ?? ''),
            profilePath: self::nullify($data['profile_path'] ?? null),
            order: null,
            job: self::nullify($data['job'] ?? null),
            department: self::nullify($data['department'] ?? null),
            isCast: false,
        );
    }

    /**
     * Whether this credit belongs in the given role slot.
     *
     * `isCast` is an explicit flag rather than being inferred from the presence
     * of `order` or `job`: TMDB documents neither as guaranteed, and inferring
     * it would make a payload change silently reclassify every credit.
     *
     * Job and department comparisons are exact and case-sensitive. The settings
     * dropdown is a closed list emitting TMDB's own strings, so there is no
     * user-typed value to be lenient about.
     */
    public function matchesRole(string $role): bool
    {
        if ($role === self::ROLE_CAST) {
            return $this->isCast;
        }

        if ($this->isCast) {
            return false;
        }

        if (str_starts_with($role, self::JOB_PREFIX)) {
            $wanted = substr($role, strlen(self::JOB_PREFIX));

            return $wanted !== '' && $this->job === $wanted;
        }

        if (str_starts_with($role, self::DEPT_PREFIX)) {
            $wanted = substr($role, strlen(self::DEPT_PREFIX));

            return $wanted !== '' && $this->department === $wanted;
        }

        return false;
    }
}
