<?php

namespace tinch\movieimporter\models;

/**
 * Which entry field each TMDB image is written to, keyed Craft field handle =>
 * image type ('poster'|'backdrop'|'logo'). The mirror of FieldMap for the image
 * side: a pure, Craft-free value object that filters a raw settings array down to
 * valid entries, so the "is this a known image type" rule lives in one tested
 * place rather than inline in the Craft-coupled ImportService.
 *
 * The type constants intentionally match LinkRecord::TYPE_POSTER/TYPE_BACKDROP/
 * TYPE_LOGO by value; this class stays Craft-free (LinkRecord is an
 * ActiveRecord) so it cannot reference them directly.
 */
final class ImageMap
{
    public const TYPE_POSTER = 'poster';
    public const TYPE_BACKDROP = 'backdrop';
    public const TYPE_LOGO = 'logo';

    /**
     * @param array<string, string> $map Craft field handle => image type
     */
    private function __construct(private readonly array $map)
    {
    }

    public static function fromArray(array $config): self
    {
        $allowed = self::types();
        $clean = [];

        foreach ($config as $handle => $type) {
            $handle = (string)$handle;
            $type = is_string($type) ? trim($type) : '';

            if ($handle === '' || !in_array($type, $allowed, true)) {
                continue;
            }

            $clean[$handle] = $type;
        }

        return new self($clean);
    }

    /**
     * The image types an entry field may be mapped to.
     *
     * @return list<string>
     */
    public static function types(): array
    {
        return [self::TYPE_POSTER, self::TYPE_BACKDROP, self::TYPE_LOGO];
    }

    /**
     * @return array<string, string> Craft field handle => image type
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
