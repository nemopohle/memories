<?php

declare(strict_types=1);

namespace OCA\Memories\Tests\Unit;

use OCA\Memories\Genealogy\MappingMatcher;
use OCA\Memories\Service\Genealogy;
use OCA\Memories\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;

/**
 * Suggestions for connecting a genealogical person to a Memories person, and
 * the rule that decides which trees a user gets to see at all.
 *
 * @internal
 */
#[CoversClass(MappingMatcher::class)]
#[CoversMethod(Genealogy::class, 'filterByArchives')]
final class GenealogyMappingTest extends TestCase
{
    // ------------------------------------------------------- suggestions

    public function testExactAndUniqueOnBothSidesIsHighConfidence(): void
    {
        $suggestions = MappingMatcher::suggest(
            ['given' => 'Karl', 'surname' => 'Pohle'],
            self::clusters(),
            ['pohle|karl' => 1],
        );

        self::assertSame('Karl Pohle', $suggestions[0]['name']);
        self::assertSame(MappingMatcher::HIGH, $suggestions[0]['confidence']);
        self::assertTrue(MappingMatcher::isAutoApplicable($suggestions));
    }

    public function testTwoPeopleOfThatNameInTheTreeIsNeverAutomatic(): void
    {
        // The tree has two Karl Pohles, so a single photo cluster of that
        // name cannot say which of them it is.
        $suggestions = MappingMatcher::suggest(
            ['given' => 'Karl', 'surname' => 'Pohle'],
            self::clusters(),
            ['pohle|karl' => 2],
        );

        self::assertNotSame(MappingMatcher::HIGH, $suggestions[0]['confidence']);
        self::assertFalse(MappingMatcher::isAutoApplicable($suggestions));
    }

    public function testTwoClustersOfThatNameIsNeverAutomatic(): void
    {
        $clusters = [...self::clusters(), [
            'backend' => 'xmpfaces', 'id' => 55, 'name' => 'Karl Pohle', 'count' => 4,
        ]];

        $suggestions = MappingMatcher::suggest(
            ['given' => 'Karl', 'surname' => 'Pohle'],
            $clusters,
            ['pohle|karl' => 1],
        );

        self::assertFalse(MappingMatcher::isAutoApplicable($suggestions));
    }

    public function testAnAddedMiddleNameStillSuggestsTheRightPerson(): void
    {
        $suggestions = MappingMatcher::suggest(
            ['given' => 'Karl Friedrich', 'surname' => 'Pohle'],
            self::clusters(),
            ['pohle|karl friedrich' => 1],
        );

        self::assertSame('Karl Pohle', $suggestions[0]['name']);

        // Good, but not exact, so it stays a proposal
        self::assertNotSame(MappingMatcher::HIGH, $suggestions[0]['confidence']);
        self::assertFalse(MappingMatcher::isAutoApplicable($suggestions));
    }

    public function testSpellingVariantsAreProposed(): void
    {
        $suggestions = MappingMatcher::suggest(
            ['given' => 'Anna', 'surname' => 'Meyer'],
            [['backend' => 'xmpfaces', 'id' => 9, 'name' => 'Anna Meier', 'count' => 12]],
        );

        self::assertCount(1, $suggestions);
        self::assertSame('Anna Meier', $suggestions[0]['name']);
    }

    public function testUnrelatedNamesAreNotProposedAtAll(): void
    {
        self::assertSame([], MappingMatcher::suggest(
            ['given' => 'Ingrid', 'surname' => 'Vogel'],
            self::clusters(),
        ));
    }

    public function testAPersonWithoutANameGetsNoSuggestions(): void
    {
        self::assertSame([], MappingMatcher::suggest(
            ['given' => '', 'surname' => ''],
            self::clusters(),
        ));
    }

    public function testNameCountsGroupSpellingVariants(): void
    {
        $counts = MappingMatcher::nameCounts([
            ['given' => 'Karl', 'surname' => 'Müller'],
            ['given' => 'KARL', 'surname' => 'Mueller'],
            ['given' => 'Anna', 'surname' => 'Schmidt'],
        ]);

        self::assertSame(2, $counts['mueller|karl']);
        self::assertSame(1, $counts['schmidt|anna']);
    }

    // ------------------------------------------------------- access control

    public function testOnlyTreesInReachableArchivesAreReturned(): void
    {
        $trees = [
            ['id' => 1, 'name' => 'Stammbaum Kernfamilie', 'folder_id' => 100],
            ['id' => 2, 'name' => 'Stammbaum mütterlicherseits', 'folder_id' => 200],
            ['id' => 3, 'name' => 'Stammbaum väterlicherseits', 'folder_id' => 300],
        ];

        // A user who can only reach the maternal archive
        $archives = [[
            'folder_id' => 200,
            'name' => 'Familie - mütterlicherseits',
            'path' => 'Familie - mütterlicherseits',
            'writable' => true,
        ]];

        $visible = Genealogy::filterByArchives($trees, $archives);

        self::assertCount(1, $visible);
        self::assertSame(2, $visible[0]['id']);
        self::assertSame('Familie - mütterlicherseits', $visible[0]['archive']);
        self::assertTrue($visible[0]['writable']);
    }

    public function testAReadOnlyArchiveYieldsAReadOnlyTree(): void
    {
        $trees = [['id' => 1, 'name' => 'Stammbaum Kernfamilie', 'folder_id' => 100]];
        $archives = [[
            'folder_id' => 100,
            'name' => 'Kernfamilie',
            'path' => 'Kernfamilie',
            'writable' => false,
        ]];

        $visible = Genealogy::filterByArchives($trees, $archives);

        self::assertCount(1, $visible);
        self::assertFalse($visible[0]['writable']);
    }

    public function testNoArchivesMeansNoTrees(): void
    {
        $trees = [['id' => 1, 'name' => 'Stammbaum Kernfamilie', 'folder_id' => 100]];

        self::assertSame([], Genealogy::filterByArchives($trees, []));
    }

    /**
     * @return list<array{backend: string, id: int, name: string, count: int}>
     */
    private static function clusters(): array
    {
        return [
            ['backend' => 'xmpfaces', 'id' => 17, 'name' => 'Karl Pohle', 'count' => 143],
            ['backend' => 'xmpfaces', 'id' => 23, 'name' => 'Elfriede Pohle', 'count' => 87],
            ['backend' => 'xmpfaces', 'id' => 31, 'name' => 'Anna Schmidt', 'count' => 12],
        ];
    }
}
