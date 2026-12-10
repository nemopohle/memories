<?php

declare(strict_types=1);

namespace OCA\Memories\Tests\Unit;

use OCA\Memories\Genealogy\Ansel;
use OCA\Memories\Genealogy\Normalize;
use OCA\Memories\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(Ansel::class)]
#[CoversClass(Normalize::class)]
final class GenealogyNormalizeTest extends TestCase
{
    public function testFoldsGermanSpelling(): void
    {
        self::assertSame('mueller', Normalize::text('Müller'));
        self::assertSame('mueller', Normalize::text('MUELLER'));
        self::assertSame('strasse', Normalize::text('Straße'));
        self::assertSame('loewe', Normalize::text('Löwe'));
    }

    public function testStripsAccentsAndPunctuation(): void
    {
        self::assertSame('jose maria', Normalize::text('José-María'));
        self::assertSame('o brien', Normalize::text("O'Brien"));
    }

    public function testDropsNamePrefixesThatCarryNoIdentity(): void
    {
        self::assertSame(['pohle'], Normalize::nameTokens('von Pohle'));
        self::assertSame(['schmidt'], Normalize::nameTokens('Dr. Schmidt'));

        // A name made only of noise words keeps them
        self::assertSame(['von'], Normalize::nameTokens('von'));
    }

    public function testPlacesIgnoreTheCountry(): void
    {
        self::assertSame('hamburg', Normalize::place('Hamburg, Deutschland'));
        self::assertSame('hamburg', Normalize::place('Hamburg, Germany'));
        self::assertSame('hamburg altona', Normalize::place('Hamburg, Altona, Deutschland'));
    }

    public function testCologneHashesGermanSpellingVariants(): void
    {
        $meier = Normalize::cologne('Meier');

        self::assertSame($meier, Normalize::cologne('Meyer'));
        self::assertSame($meier, Normalize::cologne('Maier'));
        self::assertSame($meier, Normalize::cologne('Mayr'));

        self::assertNotSame($meier, Normalize::cologne('Pohle'));
    }

    public function testAnAddedMiddleNameStaysAVeryGoodMatch(): void
    {
        // The case an updated Ancestry export produces all the time
        $score = Normalize::nameSimilarity('Karl', 'Pohle', 'Karl Friedrich', 'Pohle');

        self::assertGreaterThanOrEqual(0.9, $score);
    }

    public function testDifferentPeopleDoNotMatch(): void
    {
        self::assertLessThan(0.5, Normalize::nameSimilarity('Karl', 'Pohle', 'Anna', 'Schmidt'));
        self::assertLessThan(0.7, Normalize::nameSimilarity('Karl', 'Pohle', 'Karl', 'Schmidt'));
    }

    public function testSpellingVariantsOfASurnameStillMatch(): void
    {
        self::assertGreaterThanOrEqual(0.85, Normalize::nameSimilarity('Anna', 'Meier', 'Anna', 'Meyer'));
        self::assertSame(1.0, Normalize::nameSimilarity('Anna', 'Müller', 'Anna', 'Mueller'));
    }

    public function testAnInitialStandsInForAGivenName(): void
    {
        self::assertGreaterThanOrEqual(0.8, Normalize::nameSimilarity('K', 'Pohle', 'Karl', 'Pohle'));
    }

    public function testNameKeyIsStableAcrossSpellings(): void
    {
        self::assertSame(
            Normalize::nameKey('Karl', 'Müller'),
            Normalize::nameKey('KARL', 'Mueller'),
        );
    }
}
