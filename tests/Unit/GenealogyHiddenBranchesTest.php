<?php

declare(strict_types=1);

namespace OCA\Memories\Tests\Unit;

use OCA\Memories\Genealogy\HiddenBranches;
use OCA\Memories\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(HiddenBranches::class)]
final class GenealogyHiddenBranchesTest extends TestCase
{
    // People
    private const ALBERT = 1;    // Gustav's father
    private const BERTA = 2;     // Gustav's mother
    private const GUSTAV = 3;    // the person hidden
    private const HANNELORE = 4; // Gustav's wife
    private const KARL = 5;      // their son
    private const ERIKA = 6;     // Karl's wife
    private const NEMO = 7;      // Karl's son
    private const OTTO = 8;      // Gustav's brother
    private const PAUL = 9;      // Otto's son
    private const HERTA = 10;    // Hannelore's mother
    private const LISA = 11;     // Erika's mother
    private const FRITZ = 12;    // Hannelore's son from another marriage
    private const WILLI = 13;    // Hannelore's other husband

    public function testHidesThePersonTheirPartnersAndEverythingAbove(): void
    {
        self::assertSame([
            self::ALBERT,
            self::BERTA,
            self::GUSTAV,
            self::HANNELORE,
            self::OTTO,
            self::PAUL,
            self::HERTA,
            self::FRITZ,
            self::WILLI,
        ], self::hide([self::GUSTAV], self::families()));
    }

    public function testKeepsTheDescendantsAndTheirOtherFamily(): void
    {
        $hidden = self::hide([self::GUSTAV], self::families());

        foreach ([self::KARL, self::ERIKA, self::NEMO, self::LISA] as $id) {
            self::assertNotContains($id, $hidden);
        }
    }

    public function testNeverHidesADescendantReachedThroughACousinMarriage(): void
    {
        // Paul, Gustav's nephew, marries Gustav's grandson Nemo's sister
        $families = self::families();
        $families[] = [102, [self::KARL, self::ERIKA], [self::NEMO, 20]];
        $families[] = [107, [self::PAUL, 20], [21]];
        unset($families[2]);

        $hidden = self::hide([self::GUSTAV], array_values($families));

        self::assertNotContains(20, $hidden);
        self::assertNotContains(self::NEMO, $hidden);
        self::assertContains(self::PAUL, $hidden);
    }

    public function testNothingHiddenWithoutAnchors(): void
    {
        self::assertSame([], self::hide([], self::families()));
    }

    public function testAPersonWithoutRelationsHidesOnlyThemselves(): void
    {
        self::assertSame([99], self::hide([99], self::families()));
    }

    /**
     * The example from the screenshot, with a few more relatives around it.
     *
     * @return list<array{0: int, 1: list<int>, 2: list<int>}> family id, partners, children
     */
    private static function families(): array
    {
        return [
            [100, [self::ALBERT, self::BERTA], [self::GUSTAV, self::OTTO]],
            [101, [self::GUSTAV, self::HANNELORE], [self::KARL]],
            [102, [self::KARL, self::ERIKA], [self::NEMO]],
            [103, [self::OTTO], [self::PAUL]],
            [104, [self::HERTA], [self::HANNELORE]],
            [105, [self::LISA], [self::ERIKA]],
            [106, [self::WILLI, self::HANNELORE], [self::FRITZ]],
        ];
    }

    /**
     * @param list<array{0: int, 1: list<int>, 2: list<int>}> $families
     *
     * @return list<int>
     */
    private static function hide(array $anchors, array $families): array
    {
        $byFamily = [];
        $byPerson = [];
        foreach ($families as [$famId, $partners, $children]) {
            foreach ($partners as $i => $id) {
                $m = ['family_id' => $famId, 'person_id' => $id, 'role' => 0 === $i ? 'HUSB' : 'WIFE'];
                $byFamily[$famId][] = $m;
                $byPerson[$id][] = $m;
            }
            foreach ($children as $id) {
                $m = ['family_id' => $famId, 'person_id' => $id, 'role' => 'CHIL'];
                $byFamily[$famId][] = $m;
                $byPerson[$id][] = $m;
            }
        }

        $ids = array_keys(HiddenBranches::compute($anchors, $byFamily, $byPerson));
        sort($ids);

        return $ids;
    }
}
