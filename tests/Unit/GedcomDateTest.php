<?php

declare(strict_types=1);

namespace OCA\Memories\Tests\Unit;

use OCA\Memories\Genealogy\GedcomDate;
use OCA\Memories\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(GedcomDate::class)]
final class GedcomDateTest extends TestCase
{
    public function testFullDate(): void
    {
        $date = GedcomDate::parse('12 MAR 1924');

        self::assertSame(1924, $date->year);
        self::assertSame(3, $date->month);
        self::assertSame(12, $date->day);
        self::assertSame('', $date->modifier);
        self::assertFalse($date->isApproximate());
        self::assertSame(19240312, $date->sortKey());
    }

    public function testPartialDates(): void
    {
        self::assertSame([1931, 3, null], self::parts('MAR 1931'));
        self::assertSame([1931, null, null], self::parts('1931'));
        self::assertSame([null, null, null], self::parts(''));
        self::assertSame([null, null, null], self::parts(null));
    }

    public function testQualifiers(): void
    {
        foreach (['ABT 1931' => 'ABT', 'EST 1931' => 'EST', 'CAL 1931' => 'CAL',
            'BEF 1931' => 'BEF', 'AFT 1931' => 'AFT'] as $value => $modifier) {
            $date = GedcomDate::parse($value);
            self::assertSame(1931, $date->year, $value);
            self::assertSame($modifier, $date->modifier, $value);
            self::assertTrue($date->isApproximate(), $value);
        }
    }

    public function testRangesTakeTheStartAndRememberTheEnd(): void
    {
        $between = GedcomDate::parse('BET 1930 AND 1935');
        self::assertSame(1930, $between->year);
        self::assertSame(1935, $between->yearEnd);
        self::assertSame('BET', $between->modifier);

        $period = GedcomDate::parse('FROM 1940 TO 1945');
        self::assertSame(1940, $period->year);
        self::assertSame(1945, $period->yearEnd);
    }

    public function testInterpretedAndTextualDates(): void
    {
        self::assertSame(1931, GedcomDate::parse('INT 1931 (aus dem Kirchenbuch)')->year);
        self::assertSame('TEXT', GedcomDate::parse('(vor dem Krieg)')->modifier);
    }

    public function testCalendarEscapesAndDualYears(): void
    {
        self::assertSame(1924, GedcomDate::parse('@#DGREGORIAN@ 12 MAR 1924')->year);
        self::assertSame(1731, GedcomDate::parse('12 MAR 1731/32')->year);
    }

    public function testGermanMonthNames(): void
    {
        self::assertSame([1931, 3, 12], self::parts('12 März 1931'));
        self::assertSame([1931, 12, 24], self::parts('24 Dezember 1931'));
    }

    public function testKeepsTheRawValueForDisplay(): void
    {
        self::assertSame('ABT 1931', GedcomDate::parse('ABT 1931')->raw);
        self::assertSame('1931', GedcomDate::parse('ABT 1931')->yearString());
    }

    public function testSimilarityIsNullWithoutAYearOnBothSides(): void
    {
        self::assertNull(GedcomDate::similarity(GedcomDate::parse('1924'), GedcomDate::parse('')));
        self::assertNull(GedcomDate::similarity(GedcomDate::parse(''), GedcomDate::parse('1924')));
    }

    public function testASmallCorrectionStaysAGoodMatch(): void
    {
        // This is the case the reconciler depends on: 1923 corrected to 1924
        // must not turn a known person into a stranger.
        $score = GedcomDate::similarity(GedcomDate::parse('1923'), GedcomDate::parse('1924'));
        self::assertNotNull($score);
        self::assertGreaterThanOrEqual(0.8, $score);
    }

    public function testAWideGapIsNoMatch(): void
    {
        self::assertSame(0.0, GedcomDate::similarity(GedcomDate::parse('1924'), GedcomDate::parse('1957')));
    }

    public function testIdenticalFullDatesScorePerfectly(): void
    {
        self::assertSame(1.0, GedcomDate::similarity(
            GedcomDate::parse('12 MAR 1924'),
            GedcomDate::parse('12 MAR 1924'),
        ));
    }

    public function testSameYearButADifferentDayIsWeaker(): void
    {
        $score = GedcomDate::similarity(
            GedcomDate::parse('12 MAR 1924'),
            GedcomDate::parse('3 MAR 1924'),
        );

        self::assertNotNull($score);
        self::assertLessThan(1.0, $score);
        self::assertGreaterThan(0.5, $score);
    }

    /**
     * @return array{0: null|int, 1: null|int, 2: null|int}
     */
    private static function parts(?string $value): array
    {
        $date = GedcomDate::parse($value);

        return [$date->year, $date->month, $date->day];
    }
}
