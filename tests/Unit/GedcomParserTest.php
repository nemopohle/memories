<?php

declare(strict_types=1);

namespace OCA\Memories\Tests\Unit;

use OCA\Memories\Genealogy\GedcomDocument;
use OCA\Memories\Genealogy\GedcomFamily;
use OCA\Memories\Genealogy\GedcomIndividual;
use OCA\Memories\Genealogy\GedcomParser;
use OCA\Memories\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(GedcomDocument::class)]
#[CoversClass(GedcomFamily::class)]
#[CoversClass(GedcomIndividual::class)]
#[CoversClass(GedcomParser::class)]
final class GedcomParserTest extends TestCase
{
    public function testParsesPeopleAndFamilies(): void
    {
        $doc = GedcomParser::parseFile(self::asset('v1.ged'));

        self::assertCount(11, $doc->individuals);
        self::assertCount(5, $doc->families);
        self::assertSame([], $doc->warnings);

        $karl = $doc->individuals['I1'];
        self::assertSame('Karl', $karl->given);
        self::assertSame('Pohle', $karl->surname);
        self::assertSame('M', $karl->sex);
        self::assertSame(1924, $karl->birth->date->year);
        self::assertSame(3, $karl->birth->date->month);
        self::assertSame(12, $karl->birth->date->day);
        self::assertSame('hamburg', $karl->birth->placeNorm());
        self::assertSame(1998, $karl->death->date->year);
    }

    public function testReadsTheHeader(): void
    {
        $doc = GedcomParser::parseFile(self::asset('v1.ged'));

        self::assertSame('Ancestry.com Family Trees', $doc->header['source']);
        self::assertSame('Ancestry.com', $doc->header['source_corp']);
        self::assertSame('5.5.1', $doc->header['gedcom_version']);
        self::assertSame('UTF-8', $doc->header['charset']);
    }

    public function testResolvesRelationsFromBothDirections(): void
    {
        $doc = GedcomParser::parseFile(self::asset('v1.ged'));

        // Parents come from the family the person is a child of
        self::assertSame(['I9', 'I10'], $doc->parentsOf('I1'));

        // Multiple partnerships are simply several families
        self::assertSame(['I2', 'I6'], $doc->spousesOf('I1'));

        // Children across all of them, which makes I4/I5 and I7 half siblings
        self::assertSame(['I4', 'I5', 'I7'], $doc->childrenOf('I1'));
        self::assertSame(['I1', 'I2'], $doc->parentsOf('I4'));
        self::assertSame(['I1', 'I6'], $doc->parentsOf('I7'));
    }

    public function testHalfSiblingsShareOnlyOneParent(): void
    {
        $doc = GedcomParser::parseFile(self::asset('v1.ged'));

        $hans = $doc->parentsOf('I4');
        $peter = $doc->parentsOf('I7');

        self::assertSame(['I1'], array_values(array_intersect($hans, $peter)));
    }

    public function testDropsLinksToRecordsThatAreNotInTheFile(): void
    {
        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @I1@ INDI
            1 NAME Karl /Pohle/
            1 FAMS @F9@
            1 FAMC @F8@
            0 TRLR
            GED);

        self::assertSame([], $doc->individuals['I1']->fams);
        self::assertSame([], $doc->individuals['I1']->famc);
        self::assertSame([], $doc->parentsOf('I1'));
    }

    public function testAddsLinksThatOnlyTheFamilySideKnows(): void
    {
        // Exporters are not consistent about keeping FAMS/FAMC up to date
        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @I1@ INDI
            1 NAME Karl /Pohle/
            0 @I2@ INDI
            1 NAME Hans /Pohle/
            0 @F1@ FAM
            1 HUSB @I1@
            1 CHIL @I2@
            0 TRLR
            GED);

        self::assertSame(['F1'], $doc->individuals['I1']->fams);
        self::assertSame(['F1'], array_column($doc->individuals['I2']->famc, 'xref'));
        self::assertSame(['I1'], $doc->parentsOf('I2'));
    }

    public function testMergesConcAndCont(): void
    {
        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @I1@ INDI
            1 NAME Karl /Pohle/
            1 NOTE Er wurde in Hamburg
            2 CONT geboren und lebte
            2 CONC  dort sein Leben lang.
            0 TRLR
            GED);

        self::assertSame(
            "Er wurde in Hamburg\ngeboren und lebte dort sein Leben lang.",
            $doc->individuals['I1']->extra['note'],
        );
    }

    public function testUnknownAndVendorTagsDoNotStopTheImport(): void
    {
        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            1 SOUR Ancestry.com Family Trees
            0 @I1@ INDI
            1 NAME Karl /Pohle/
            1 _MTTAG @M1@
            1 _PHOTO @O7@
            1 _WEIRD something nobody documented
            1 SOUR @S1@
            2 _APID 1,60525::1234567
            1 BIRT
            2 DATE 12 MAR 1924
            2 _SOMETHING else
            0 @M1@ _MTTAG
            1 NAME Tag
            0 TRLR
            GED);

        self::assertCount(1, $doc->individuals);
        self::assertSame(1924, $doc->individuals['I1']->birth->date->year);
        self::assertSame('@O7@', $doc->individuals['I1']->extra['photo_ref']);
        self::assertArrayHasKey('INDI._WEIRD', $doc->tagStats);
        self::assertArrayHasKey('INDI.SOUR._APID', $doc->tagStats);
    }

    public function testApidIsNotTreatedAsAPersonIdentifier(): void
    {
        // Two people citing the same Ancestry record must not look like one
        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @I1@ INDI
            1 NAME Karl /Pohle/
            1 SOUR @S1@
            2 _APID 1,60525::1234567
            0 @I2@ INDI
            1 NAME Anna /Schmidt/
            1 SOUR @S1@
            2 _APID 1,60525::1234567
            0 TRLR
            GED);

        self::assertSame([], $doc->individuals['I1']->identifiers);
        self::assertSame([], $doc->individuals['I2']->identifiers);
    }

    public function testCollectsStableIdentifiers(): void
    {
        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @I1@ INDI
            1 NAME Karl /Pohle/
            1 _UID 8F3A1C2E45B6478BA1
            1 RIN 4711
            1 REFN 4711
            0 TRLR
            GED);

        self::assertSame([
            ['kind' => '_UID', 'value' => '8F3A1C2E45B6478BA1'],
            ['kind' => 'RIN', 'value' => '4711'],
            ['kind' => 'REFN', 'value' => '4711'],
        ], $doc->individuals['I1']->identifiers);
    }

    public function testSurvivesMalformedLines(): void
    {
        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            this line is nonsense
            0 @I1@ INDI
            1 NAME Karl /Pohle/
            3 BIRT
            4 DATE 12 MAR 1924
            0 @I2@ INDI
            1 NAME Anna /Schmidt/
            0 TRLR
            GED);

        self::assertCount(2, $doc->individuals);
        self::assertCount(1, $doc->warnings);

        // A level that jumps ahead is attached to the deepest node that does
        // exist, so the subtree stays in the file instead of being dropped
        // together with everything under it.
        self::assertArrayHasKey('INDI.NAME.BIRT.DATE', $doc->tagStats);
    }

    public function testHandlesCrlfAndBom(): void
    {
        $doc = GedcomParser::parse("\xEF\xBB\xBF0 HEAD\r\n0 @I1@ INDI\r\n1 NAME Karl /Pohle/\r\n0 TRLR\r\n");

        self::assertCount(1, $doc->individuals);
        self::assertSame('Pohle', $doc->individuals['I1']->surname);
    }

    public function testDecodesWindows1252WhenTheFileIsNotUtf8(): void
    {
        $content = "0 HEAD\n1 CHAR ANSI\n0 @I1@ INDI\n1 NAME Anna /M\xFCller/\n0 TRLR\n";
        $doc = GedcomParser::parse($content);

        self::assertSame('Müller', $doc->individuals['I1']->surname);
    }

    public function testSplitsNamesWithAndWithoutSlashes(): void
    {
        self::assertSame(['Karl Friedrich', 'Pohle'], GedcomIndividual::splitNameValue('Karl Friedrich /Pohle/'));
        self::assertSame(['Karl Friedrich', 'Pohle'], GedcomIndividual::splitNameValue('Karl Friedrich Pohle'));
        self::assertSame(['Karl', ''], GedcomIndividual::splitNameValue('Karl'));
        self::assertSame(['', 'Pohle'], GedcomIndividual::splitNameValue('/Pohle/'));
    }

    public function testSubordinateGivnAndSurnWin(): void
    {
        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @I1@ INDI
            1 NAME Karl Friedrich von /Pohle/ Jr
            2 GIVN Karl Friedrich
            2 SURN von Pohle
            2 NSFX Jr
            0 TRLR
            GED);

        self::assertSame('Karl Friedrich', $doc->individuals['I1']->given);
        self::assertSame('von Pohle', $doc->individuals['I1']->surname);
    }

    public function testFallsBackToChristeningAndBurial(): void
    {
        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @I1@ INDI
            1 NAME Otto /Pohle/
            1 CHR
            2 DATE 4 APR 1898
            2 PLAC Kiel
            1 BURI
            2 DATE 1961
            0 TRLR
            GED);

        $person = $doc->individuals['I1'];
        self::assertSame(1898, $person->birth->date->year);
        self::assertSame('Kiel', $person->birth->place);
        self::assertSame(1961, $person->death->date->year);
    }

    public function testAcceptsGedcom7PointerBeforeTheTag(): void
    {
        $doc = GedcomParser::parse("0 HEAD\n0 INDI @I1@\n1 NAME Karl /Pohle/\n0 TRLR\n");

        self::assertArrayHasKey('I1', $doc->individuals);
    }

    private static function asset(string $name): string
    {
        $path = __DIR__.'/../assets/genealogy/'.$name;

        // The GEDCOM fixtures hold family data and are kept out of the repo.
        if (!is_file($path)) {
            self::markTestSkipped("GEDCOM fixture {$name} is not available");
        }

        return $path;
    }
}
