<?php

namespace tinch\movieimporter\tmdb;

use DOMDocument;
use RuntimeException;

/** Check the downloaded file before passing the original bytes to Craft. */
final class ImageValidation
{
    public static function raster(string $path, string $type): void
    {
        if (filesize($path) < 14) {
            throw new RuntimeException('Incomplete image header.');
        }
        $info = @getimagesize($path);
        if (!$info || $info['mime'] !== $type || !self::dimensions($info[0], $info[1])) {
            throw new RuntimeException('Invalid image type or dimensions.');
        }

        // Some decoders accept partial input. Require the format's end marker too.
        $complete = match ($type) {
            'image/jpeg' => file_get_contents($path, false, null, -2) === "\xff\xd9",
            'image/png' => file_get_contents($path, false, null, -12) === "\0\0\0\0IEND\xaeB\x60\x82",
            'image/gif' => file_get_contents($path, false, null, -1) === ';',
            'image/webp' => unpack('V', file_get_contents($path, false, null, 4, 4))[1] + 8 === filesize($path),
            default => false,
        };
        if (!$complete) {
            throw new RuntimeException('Truncated image.');
        }
        $decoder = 'imagecreatefrom' . substr($type, 6);
        if (function_exists($decoder)) {
            if (!@$decoder($path)) {
                throw new RuntimeException('Unreadable image.');
            }
        } elseif (class_exists(\Imagick::class)) {
            $image = new \Imagick();
            $image->readImage($path . '[0]');
            $image->clear();
        } else {
            throw new RuntimeException('No image decoder available.');
        }
    }

    private static function dimensions(int $width, int $height): bool
    {
        return $width > 0 && $height > 0 && max($width, $height) <= 8192 && $width * $height <= 16_000_000;
    }

    /** Permit a small static vector subset, without CSS, links, entities or active content. */
    public static function staticLogo(string $path): void
    {
        $xml = file_get_contents($path);
        $doc = new DOMDocument();
        if (str_contains($xml, '<!') || !@$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype
            || $doc->documentElement->tagName !== 'svg' || (new \DOMXPath($doc))->query('//processing-instruction()')->length) {
            throw new RuntimeException('Unsupported logo document.');
        }
        $root = $doc->documentElement;
        $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox')));
        $width = $root->getAttribute('width') ?: ($box[2] ?? '');
        $height = $root->getAttribute('height') ?: ($box[3] ?? '');
        if (!is_numeric($width) || !is_numeric($height) || !self::dimensions((int)ceil((float)$width), (int)ceil((float)$height))) {
            throw new RuntimeException('Invalid logo dimensions.');
        }
        foreach ($doc->getElementsByTagName('*') as $node) {
            if ($node->namespaceURI !== 'http://www.w3.org/2000/svg'
                || !in_array($node->tagName, ['svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polygon', 'polyline', 'title', 'desc'], true)) {
                throw new RuntimeException('Unsupported logo element.');
            }
            foreach ($node->attributes as $attribute) {
                if (!in_array($attribute->name, [
                    'viewBox', 'width', 'height', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry',
                    'd', 'points', 'transform', 'opacity', 'fill', 'fill-rule', 'stroke', 'stroke-width', 'version', 'id',
                ], true) || !preg_match('/\A[a-zA-Z0-9 #.,()+%-]*\z/', $attribute->value)
                    || stripos($attribute->value, 'url') !== false) {
                    throw new RuntimeException('Unsupported logo attribute.');
                }
            }
        }
    }
}
