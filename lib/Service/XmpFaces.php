<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2024 Varun Patil <radialapps@gmail.com>
 * @license AGPL-3.0-or-later
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace OCA\Memories\Service;

/**
 * Parser for face regions embedded in image metadata.
 *
 * Photo managers such as digiKam, Lightroom and Picasa store the people they
 * know about directly inside the file as XMP. This class turns that metadata
 * into a normalized list of faces so that Memories can index people without
 * running any face detection of its own.
 *
 * Two region formats are understood:
 *
 *  1. MWG regions (`XMP-mwg-rs:RegionInfo`) - written by digiKam and Lightroom.
 *     This is the primary format and the one digiKam uses by default.
 *  2. Microsoft "People" regions (`XMP-MP:RegionInfoMP`) - written by Picasa and
 *     Windows Live Photo Gallery. digiKam can be configured to write these too.
 *
 * The two formats disagree about what the coordinates mean, which is the main
 * reason this parsing lives in one well-tested place:
 *
 *  - MWG `stArea` gives the *center* of the region plus its width and height.
 *  - Microsoft `Rectangle` gives the *top left* corner plus width and height.
 *
 * Memories (like Recognize) stores the top left corner, so MWG coordinates are
 * translated by half the region size. All output is normalized to the range
 * [0, 1] relative to the full image.
 *
 * This class is deliberately free of any Nextcloud dependency so that it can be
 * unit tested against raw ExifTool output.
 */
final class XmpFaces
{
    /**
     * Region types that are considered to be a person's face.
     *
     * MWG also allows "Pet", "Focus" and "BarCode" regions, which must not end
     * up in the people view. A missing type is treated as a face, since some
     * writers omit it for face regions.
     */
    private const FACE_TYPES = ['face', ''];

    /**
     * Parse all face regions out of an ExifTool metadata array.
     *
     * @param array<string, mixed> $exif ExifTool output for a single file
     *
     * @return list<array{name: string, x: float, y: float, w: float, h: float}>
     *                                                                           Faces with normalized top-left coordinates, deduplicated by name
     */
    public static function parse(array $exif): array
    {
        $faces = [
            ...self::parseMwg($exif),
            ...self::parseMicrosoft($exif),
        ];

        // The same person may be listed by both writers (digiKam can emit MWG
        // and MP regions side by side). Keep the first region for each name so
        // that a photo never contributes the same person twice.
        $unique = [];
        foreach ($faces as $face) {
            $unique[$face['name']] ??= $face;
        }

        return array_values($unique);
    }

    /**
     * People named in a video (`XMP-iptcExt:PersonInImage`).
     *
     * A video has no face regions, only the list of who can be seen in it.
     * Each person gets the whole frame as their "face", so the video shows up
     * under the person; the cluster previews leave videos out, so such a
     * frame never becomes a portrait.
     *
     * @param array<string, mixed> $exif ExifTool output for a single file
     *
     * @return list<array{name: string, x: float, y: float, w: float, h: float}>
     */
    public static function parsePeople(array $exif): array
    {
        $unique = [];
        foreach (self::toList($exif['PersonInImage'] ?? null) as $name) {
            if (null !== ($name = self::cleanName($name))) {
                $unique[$name] ??= ['name' => $name, 'x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0];
            }
        }

        return array_values($unique);
    }

    /**
     * Parse MWG regions (`XMP-mwg-rs:RegionInfo`).
     *
     * ExifTool must be running with `-api struct=2` for the structured form to
     * be present. The flattened form is used as a fallback, but only when it is
     * provably unambiguous; see below.
     *
     * @param array<string, mixed> $exif
     *
     * @return list<array{name: string, x: float, y: float, w: float, h: float}>
     */
    private static function parseMwg(array $exif): array
    {
        $regions = $exif['RegionInfo']['RegionList'] ?? null;
        if (!\is_array($regions)) {
            return self::parseMwgFlat($exif);
        }

        // Dimensions are only needed to convert regions stored in pixels
        $dims = $exif['RegionInfo']['AppliedToDimensions'] ?? [];
        $imgW = (float) ($dims['W'] ?? 0);
        $imgH = (float) ($dims['H'] ?? 0);

        $faces = [];
        foreach ($regions as $region) {
            if (!\is_array($region)) {
                continue;
            }

            $name = self::cleanName($region['Name'] ?? null);
            if (null === $name || !self::isFaceType($region['Type'] ?? null)) {
                continue;
            }

            // A region without an area still identifies a person, it just
            // cannot be cropped. Such faces are indexed covering the whole
            // image so the person is not silently dropped from the album.
            $area = \is_array($region['Area'] ?? null) ? $region['Area'] : [];

            $face = self::makeFace(
                name: $name,
                x: $area['X'] ?? null,
                y: $area['Y'] ?? null,
                w: $area['W'] ?? null,
                h: $area['H'] ?? null,
                unit: $area['Unit'] ?? null,
                imgW: $imgW,
                imgH: $imgH,
            );

            if (null !== $face) {
                $faces[] = $face;
            }
        }

        return $faces;
    }

    /**
     * Parse MWG regions from ExifTool's flattened output.
     *
     * When structures are flattened, ExifTool emits parallel lists such as
     * `RegionName` and `RegionAreaX`. Regions that carry no area are simply
     * omitted from the area lists, so the lists silently fall out of step and
     * a name can end up paired with a different person's rectangle.
     *
     * There is no way to repair that from the flattened data alone, so the
     * coordinates are only trusted when every list has the same length.
     * Otherwise the names are still imported, without face rectangles.
     *
     * @param array<string, mixed> $exif
     *
     * @return list<array{name: string, x: float, y: float, w: float, h: float}>
     */
    private static function parseMwgFlat(array $exif): array
    {
        $names = self::toList($exif['RegionName'] ?? null);
        if (!$names) {
            return [];
        }

        $types = self::toList($exif['RegionType'] ?? null);
        $xs = self::toList($exif['RegionAreaX'] ?? null);
        $ys = self::toList($exif['RegionAreaY'] ?? null);
        $ws = self::toList($exif['RegionAreaW'] ?? null);
        $hs = self::toList($exif['RegionAreaH'] ?? null);

        // Only trust the geometry if every region has exactly one of each value
        $count = \count($names);
        $aligned = \count($xs) === $count
            && \count($ys) === $count
            && \count($ws) === $count
            && \count($hs) === $count;

        $imgW = (float) ($exif['RegionAppliedToDimensionsW'] ?? 0);
        $imgH = (float) ($exif['RegionAppliedToDimensionsH'] ?? 0);
        $units = self::toList($exif['RegionAreaUnit'] ?? null);

        $faces = [];
        foreach ($names as $i => $rawName) {
            $name = self::cleanName($rawName);

            // Types are emitted for every region, so they stay aligned
            if (null === $name || !self::isFaceType($types[$i] ?? null)) {
                continue;
            }

            $face = self::makeFace(
                name: $name,
                x: $aligned ? $xs[$i] : null,
                y: $aligned ? $ys[$i] : null,
                w: $aligned ? $ws[$i] : null,
                h: $aligned ? $hs[$i] : null,
                unit: $aligned ? ($units[$i] ?? null) : null,
                imgW: $imgW,
                imgH: $imgH,
            );

            if (null !== $face) {
                $faces[] = $face;
            }
        }

        return $faces;
    }

    /**
     * Parse Microsoft People regions (`XMP-MP:RegionInfoMP`).
     *
     * Each region carries a `Rectangle` of four normalized values giving the
     * top left corner and the size, e.g. "0.3, 0.2, 0.1, 0.1".
     *
     * @param array<string, mixed> $exif
     *
     * @return list<array{name: string, x: float, y: float, w: float, h: float}>
     */
    private static function parseMicrosoft(array $exif): array
    {
        $regions = $exif['RegionInfoMP']['Regions'] ?? null;

        // Fall back to the flattened form, which is safe here because the
        // person name and the rectangle are both required for every region
        if (!\is_array($regions)) {
            $names = self::toList($exif['RegionPersonDisplayName'] ?? null);
            $rects = self::toList($exif['RegionRectangle'] ?? null);
            if (!$names || \count($rects) !== \count($names)) {
                return [];
            }

            $regions = [];
            foreach ($names as $i => $name) {
                $regions[] = ['PersonDisplayName' => $name, 'Rectangle' => $rects[$i]];
            }
        }

        $faces = [];
        foreach ($regions as $region) {
            if (!\is_array($region)) {
                continue;
            }

            $name = self::cleanName($region['PersonDisplayName'] ?? null);
            if (null === $name) {
                continue;
            }

            // Rectangle is a comma separated list of x, y, w, h
            $rect = array_map('trim', explode(',', (string) ($region['Rectangle'] ?? '')));
            if (4 !== \count($rect) || !array_product(array_map('is_numeric', $rect))) {
                continue;
            }

            $faces[] = self::clamp($name, (float) $rect[0], (float) $rect[1], (float) $rect[2], (float) $rect[3]);
        }

        // Drop regions that got clamped away entirely
        return array_values(array_filter($faces, static fn (?array $f) => null !== $f));
    }

    /**
     * Build a face from MWG style coordinates.
     *
     * MWG stores the center of the region, so the origin is shifted by half the
     * region size to get the top left corner Memories expects. Regions given in
     * pixels are divided by the dimensions the regions were applied to.
     *
     * @return null|array{name: string, x: float, y: float, w: float, h: float}
     */
    private static function makeFace(
        string $name,
        mixed $x,
        mixed $y,
        mixed $w,
        mixed $h,
        mixed $unit,
        float $imgW,
        float $imgH,
    ): ?array {
        // A person without usable geometry still belongs in the people view,
        // so index them against the full image rather than dropping them
        if (!is_numeric($x) || !is_numeric($y) || !is_numeric($w) || !is_numeric($h)) {
            return ['name' => $name, 'x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0];
        }

        [$cx, $cy, $rw, $rh] = [(float) $x, (float) $y, (float) $w, (float) $h];

        // Convert pixel regions to normalized coordinates
        if ('pixel' === strtolower((string) ($unit ?? 'normalized'))) {
            if ($imgW <= 0.0 || $imgH <= 0.0) {
                return ['name' => $name, 'x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0];
            }

            [$cx, $rw] = [$cx / $imgW, $rw / $imgW];
            [$cy, $rh] = [$cy / $imgH, $rh / $imgH];
        }

        // MWG gives the center of the region; Memories stores the top left
        return self::clamp($name, $cx - $rw / 2.0, $cy - $rh / 2.0, $rw, $rh)
            ?? ['name' => $name, 'x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0];
    }

    /**
     * Clamp a face rectangle into the image.
     *
     * Faces at the edge of a frame are routinely tagged with rectangles that
     * extend past the border, so they are trimmed rather than rejected.
     *
     * @return null|array{name: string, x: float, y: float, w: float, h: float}
     *                                                                          Null if nothing of the region is left inside the image
     */
    private static function clamp(string $name, float $x, float $y, float $w, float $h): ?array
    {
        if ($w <= 0.0 || $h <= 0.0) {
            return null;
        }

        // Trim the rectangle against each edge, keeping the opposite edge fixed
        $x2 = min($x + $w, 1.0);
        $y2 = min($y + $h, 1.0);
        $x = max($x, 0.0);
        $y = max($y, 0.0);

        if ($x2 <= $x || $y2 <= $y) {
            return null;
        }

        return [
            'name' => $name,
            'x' => round($x, 6),
            'y' => round($y, 6),
            'w' => round($x2 - $x, 6),
            'h' => round($y2 - $y, 6),
        ];
    }

    /**
     * Check whether a region type denotes a face.
     */
    private static function isFaceType(mixed $type): bool
    {
        return \in_array(strtolower(trim((string) ($type ?? ''))), self::FACE_TYPES, true);
    }

    /**
     * Normalize a person name, or null if it is unusable.
     *
     * Names are the identity of a cluster, so they are trimmed to keep stray
     * whitespace from splitting one person into two.
     */
    private static function cleanName(mixed $name): ?string
    {
        // Numeric names arrive from ExifTool as numbers
        if (!\is_string($name) && !is_numeric($name)) {
            return null;
        }

        // Collapse internal whitespace so "Anna  Meyer" matches "Anna Meyer"
        $name = trim(preg_replace('/\s+/u', ' ', (string) $name) ?? '');

        // Guard against absurd values and against the database column limit,
        // cutting on character boundaries so UTF-8 names stay valid
        if ('' === $name) {
            return null;
        }

        return mb_substr($name, 0, 255);
    }

    /**
     * Coerce an ExifTool value into a list.
     *
     * ExifTool emits a bare value for a single entry and an array for several,
     * so both shapes have to be accepted for every list valued tag.
     *
     * @return list<mixed>
     */
    private static function toList(mixed $value): array
    {
        if (null === $value || '' === $value) {
            return [];
        }

        return array_values(\is_array($value) ? $value : [$value]);
    }
}
