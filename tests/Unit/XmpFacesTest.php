<?php

declare(strict_types=1);

namespace OCA\Memories\Tests\Unit;

use OCA\Memories\Service\XmpFaces;
use OCA\Memories\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(XmpFaces::class)]
final class XmpFacesTest extends TestCase
{
    public function testPeopleInVideo(): void
    {
        self::assertSame([], XmpFaces::parsePeople([]));

        $faces = XmpFaces::parsePeople(['PersonInImage' => ['Thomas Pohle', ' Marc  Lowitz ', 'Thomas Pohle', '']]);
        self::assertSame(['Thomas Pohle', 'Marc Lowitz'], array_column($faces, 'name'));
        self::assertSame([0.0, 0.0, 1.0, 1.0], [$faces[0]['x'], $faces[0]['y'], $faces[0]['w'], $faces[0]['h']]);

        // A single person comes as a bare string
        self::assertSame(['Chilaili'], array_column(XmpFaces::parsePeople(['PersonInImage' => 'Chilaili']), 'name'));
    }

    public function testNoMetadataAtAll(): void
    {
        self::assertSame([], XmpFaces::parse([]));
        self::assertSame([], XmpFaces::parse(['Make' => 'Canon', 'ImageWidth' => 4000]));
    }

    public function testSinglePerson(): void
    {
        $faces = XmpFaces::parse(self::mwg([
            self::region('Anna', 0.25, 0.30, 0.12, 0.16),
        ]));

        self::assertCount(1, $faces);
        self::assertSame('Anna', $faces[0]['name']);

        // MWG gives the center, Memories stores the top left corner
        self::assertEqualsWithDelta(0.19, $faces[0]['x'], 1e-6);
        self::assertEqualsWithDelta(0.22, $faces[0]['y'], 1e-6);
        self::assertEqualsWithDelta(0.12, $faces[0]['w'], 1e-6);
        self::assertEqualsWithDelta(0.16, $faces[0]['h'], 1e-6);
    }

    public function testMultiplePeopleKeepTheirOwnRegions(): void
    {
        $faces = XmpFaces::parse(self::mwg([
            self::region('Anna', 0.25, 0.30, 0.12, 0.16),
            self::region('Max', 0.70, 0.35, 0.10, 0.14),
        ]));

        self::assertSame(['Anna', 'Max'], array_column($faces, 'name'));
        self::assertEqualsWithDelta(0.19, $faces[0]['x'], 1e-6);
        self::assertEqualsWithDelta(0.65, $faces[1]['x'], 1e-6);
    }

    public function testPersonWithoutRegionIsStillImported(): void
    {
        $faces = XmpFaces::parse(self::mwg([
            ['Name' => 'Oma', 'Type' => 'Face'],
        ]));

        // The person must not be dropped, but there is nothing to crop to
        self::assertCount(1, $faces);
        self::assertSame(
            ['name' => 'Oma', 'x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0],
            $faces[0],
        );
    }

    public function testRegionlessPersonDoesNotStealAnotherPersonsRegion(): void
    {
        // This is the case that makes ExifTool's flattened output unusable:
        // only one region carries an area, so the flat lists fall out of step
        $faces = XmpFaces::parse(self::mwg([
            ['Name' => 'NoArea', 'Type' => 'Face'],
            self::region('WithArea', 0.5, 0.5, 0.1, 0.1),
        ]));

        self::assertSame(['NoArea', 'WithArea'], array_column($faces, 'name'));
        self::assertSame(1.0, $faces[0]['w']);
        self::assertEqualsWithDelta(0.45, $faces[1]['x'], 1e-6);
        self::assertEqualsWithDelta(0.10, $faces[1]['w'], 1e-6);
    }

    public function testUnicodeNames(): void
    {
        $faces = XmpFaces::parse(self::mwg([
            self::region('Ärger Öz', 0.25, 0.30, 0.12, 0.16),
            self::region('José Müller', 0.60, 0.20, 0.10, 0.10),
            self::region('北京 人', 0.10, 0.10, 0.05, 0.05),
        ]));

        self::assertSame(['Ärger Öz', 'José Müller', '北京 人'], array_column($faces, 'name'));
    }

    public function testNameIsTrimmedAndWhitespaceCollapsed(): void
    {
        // Otherwise one person splits into several clusters
        $faces = XmpFaces::parse(self::mwg([
            self::region("  Anna\tMeyer  ", 0.25, 0.30, 0.12, 0.16),
        ]));

        self::assertSame('Anna Meyer', $faces[0]['name']);
    }

    public function testRenamingAPersonChangesTheCluster(): void
    {
        $before = XmpFaces::parse(self::mwg([self::region('Anna', 0.25, 0.3, 0.12, 0.16)]));
        $after = XmpFaces::parse(self::mwg([self::region('Anna Meyer', 0.25, 0.3, 0.12, 0.16)]));

        self::assertSame('Anna', $before[0]['name']);
        self::assertSame('Anna Meyer', $after[0]['name']);
    }

    public function testRemovingAPersonRemovesTheFace(): void
    {
        $before = XmpFaces::parse(self::mwg([
            self::region('Anna', 0.25, 0.30, 0.12, 0.16),
            self::region('Max', 0.70, 0.35, 0.10, 0.14),
        ]));
        $after = XmpFaces::parse(self::mwg([
            self::region('Anna', 0.25, 0.30, 0.12, 0.16),
        ]));

        self::assertSame(['Anna', 'Max'], array_column($before, 'name'));
        self::assertSame(['Anna'], array_column($after, 'name'));
    }

    public function testSamePersonListedTwiceYieldsOneFace(): void
    {
        // Reindexing must not create duplicates, and neither must bad metadata
        $faces = XmpFaces::parse(self::mwg([
            self::region('Anna', 0.25, 0.30, 0.12, 0.16),
            self::region('Anna', 0.70, 0.35, 0.10, 0.14),
        ]));

        self::assertCount(1, $faces);
        self::assertSame('Anna', $faces[0]['name']);
    }

    public function testNonFaceRegionsAreIgnored(): void
    {
        $faces = XmpFaces::parse(self::mwg([
            self::region('Rex', 0.25, 0.30, 0.12, 0.16, 'Pet'),
            self::region('Focus point', 0.5, 0.5, 0.1, 0.1, 'Focus'),
            self::region('Anna', 0.70, 0.35, 0.10, 0.14),
        ]));

        self::assertSame(['Anna'], array_column($faces, 'name'));
    }

    public function testEmptyNamesAreIgnored(): void
    {
        $faces = XmpFaces::parse(self::mwg([
            self::region('', 0.25, 0.30, 0.12, 0.16),
            self::region('   ', 0.30, 0.30, 0.12, 0.16),
            self::region('Anna', 0.70, 0.35, 0.10, 0.14),
        ]));

        self::assertSame(['Anna'], array_column($faces, 'name'));
    }

    public function testPixelRegionsAreNormalized(): void
    {
        $faces = XmpFaces::parse([
            'RegionInfo' => [
                'AppliedToDimensions' => ['W' => 1000, 'H' => 500, 'Unit' => 'pixel'],
                'RegionList' => [[
                    'Name' => 'Anna',
                    'Type' => 'Face',
                    'Area' => ['X' => 500, 'Y' => 250, 'W' => 100, 'H' => 50, 'Unit' => 'pixel'],
                ]],
            ],
        ]);

        // Centered face covering a tenth of each axis
        self::assertEqualsWithDelta(0.45, $faces[0]['x'], 1e-6);
        self::assertEqualsWithDelta(0.45, $faces[0]['y'], 1e-6);
        self::assertEqualsWithDelta(0.10, $faces[0]['w'], 1e-6);
        self::assertEqualsWithDelta(0.10, $faces[0]['h'], 1e-6);
    }

    public function testRegionsAreClampedToTheImage(): void
    {
        // Faces at the edge of the frame routinely overhang the border
        $faces = XmpFaces::parse(self::mwg([
            self::region('Edge', 0.02, 0.02, 0.20, 0.20),
        ]));

        self::assertSame(0.0, $faces[0]['x']);
        self::assertSame(0.0, $faces[0]['y']);
        self::assertEqualsWithDelta(0.12, $faces[0]['w'], 1e-6);
    }

    public function testRegionsFullyOutsideTheImageFallBackToWholeImage(): void
    {
        $faces = XmpFaces::parse(self::mwg([
            self::region('Ghost', 5.0, 5.0, 0.1, 0.1),
        ]));

        // The person is real even if the rectangle is not
        self::assertCount(1, $faces);
        self::assertSame(['name' => 'Ghost', 'x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0], $faces[0]);
    }

    public function testFlattenedOutputWithAlignedLists(): void
    {
        // What ExifTool returns without `-api struct=2`
        $faces = XmpFaces::parse([
            'RegionName' => ['Anna', 'Max'],
            'RegionType' => ['Face', 'Face'],
            'RegionAreaX' => [0.25, 0.70],
            'RegionAreaY' => [0.30, 0.35],
            'RegionAreaW' => [0.12, 0.10],
            'RegionAreaH' => [0.16, 0.14],
            'RegionAreaUnit' => ['normalized', 'normalized'],
        ]);

        self::assertSame(['Anna', 'Max'], array_column($faces, 'name'));
        self::assertEqualsWithDelta(0.19, $faces[0]['x'], 1e-6);
        self::assertEqualsWithDelta(0.65, $faces[1]['x'], 1e-6);
    }

    public function testFlattenedOutputWithASingleRegion(): void
    {
        // ExifTool emits bare values rather than lists for a single region
        $faces = XmpFaces::parse([
            'RegionName' => 'Anna',
            'RegionType' => 'Face',
            'RegionAreaX' => 0.25,
            'RegionAreaY' => 0.30,
            'RegionAreaW' => 0.12,
            'RegionAreaH' => 0.16,
        ]);

        self::assertCount(1, $faces);
        self::assertEqualsWithDelta(0.19, $faces[0]['x'], 1e-6);
    }

    public function testFlattenedOutputWithMisalignedListsDropsGeometry(): void
    {
        // Two names but one area: the pairing is unknowable, so the names are
        // imported without rectangles rather than against the wrong face
        $faces = XmpFaces::parse([
            'RegionName' => ['NoArea', 'WithArea'],
            'RegionType' => ['Face', 'Face'],
            'RegionAreaX' => 0.5,
            'RegionAreaY' => 0.5,
            'RegionAreaW' => 0.1,
            'RegionAreaH' => 0.1,
        ]);

        self::assertSame(['NoArea', 'WithArea'], array_column($faces, 'name'));
        foreach ($faces as $face) {
            self::assertSame(1.0, $face['w']);
            self::assertSame(1.0, $face['h']);
        }
    }

    public function testMicrosoftRegions(): void
    {
        // Picasa and Windows write these; the rectangle is already top left
        $faces = XmpFaces::parse([
            'RegionInfoMP' => [
                'Regions' => [
                    ['PersonDisplayName' => 'Anna', 'Rectangle' => '0.19, 0.22, 0.12, 0.16'],
                    ['PersonDisplayName' => 'Max', 'Rectangle' => '0.65, 0.28, 0.10, 0.14'],
                ],
            ],
        ]);

        self::assertSame(['Anna', 'Max'], array_column($faces, 'name'));
        self::assertEqualsWithDelta(0.19, $faces[0]['x'], 1e-6);
        self::assertEqualsWithDelta(0.22, $faces[0]['y'], 1e-6);
    }

    public function testMicrosoftFlattenedRegions(): void
    {
        $faces = XmpFaces::parse([
            'RegionPersonDisplayName' => ['Anna', 'Max'],
            'RegionRectangle' => ['0.19, 0.22, 0.12, 0.16', '0.65, 0.28, 0.10, 0.14'],
        ]);

        self::assertSame(['Anna', 'Max'], array_column($faces, 'name'));
        self::assertEqualsWithDelta(0.65, $faces[1]['x'], 1e-6);
    }

    public function testMwgWinsOverDuplicateMicrosoftRegions(): void
    {
        // digiKam can write both; a person must be counted only once
        $faces = XmpFaces::parse(array_merge(
            self::mwg([self::region('Anna', 0.25, 0.30, 0.12, 0.16)]),
            [
                'RegionInfoMP' => [
                    'Regions' => [['PersonDisplayName' => 'Anna', 'Rectangle' => '0, 0, 1, 1']],
                ],
            ],
        ));

        self::assertCount(1, $faces);
        self::assertEqualsWithDelta(0.19, $faces[0]['x'], 1e-6);
    }

    public function testNumericNamesAreKept(): void
    {
        // ExifTool returns these as numbers, not strings
        $faces = XmpFaces::parse(self::mwg([
            ['Name' => 2024, 'Type' => 'Face', 'Area' => ['X' => 0.5, 'Y' => 0.5, 'W' => 0.1, 'H' => 0.1]],
        ]));

        self::assertSame('2024', $faces[0]['name']);
    }

    public function testMalformedInputIsIgnored(): void
    {
        self::assertSame([], XmpFaces::parse(['RegionInfo' => 'garbage']));
        self::assertSame([], XmpFaces::parse(['RegionInfo' => ['RegionList' => 'garbage']]));
        self::assertSame([], XmpFaces::parse(['RegionInfo' => ['RegionList' => ['garbage']]]));
        self::assertSame([], XmpFaces::parse(['RegionInfoMP' => ['Regions' => [['PersonDisplayName' => 'A', 'Rectangle' => 'x,y,z,w']]]]));
    }

    /**
     * Build the structured MWG metadata ExifTool returns with `-api struct=2`.
     *
     * @param list<array<string, mixed>> $regions
     *
     * @return array<string, mixed>
     */
    private static function mwg(array $regions, int $w = 4000, int $h = 3000): array
    {
        return [
            'RegionInfo' => [
                'AppliedToDimensions' => ['W' => $w, 'H' => $h, 'Unit' => 'pixel'],
                'RegionList' => $regions,
            ],
        ];
    }

    /**
     * Build a single MWG face region.
     *
     * Coordinates are MWG style: X and Y are the center of the region.
     *
     * @return array<string, mixed>
     */
    private static function region(string $name, float $x, float $y, float $w, float $h, string $type = 'Face'): array
    {
        return [
            'Name' => $name,
            'Type' => $type,
            'Area' => ['X' => $x, 'Y' => $y, 'W' => $w, 'H' => $h, 'Unit' => 'normalized'],
        ];
    }
}
