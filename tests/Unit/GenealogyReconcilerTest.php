<?php

declare(strict_types=1);

namespace OCA\Memories\Tests\Unit;

use OCA\Memories\Genealogy\ExistingPerson;
use OCA\Memories\Genealogy\GedcomDocument;
use OCA\Memories\Genealogy\GedcomParser;
use OCA\Memories\Genealogy\ReconcileConflict;
use OCA\Memories\Genealogy\ReconcilePlan;
use OCA\Memories\Genealogy\Reconciler;
use OCA\Memories\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The behaviour the whole feature stands or falls on: importing a GEDCOM a
 * second time must recognise the people it already knows, so that the photo
 * mappings somebody built by hand survive.
 *
 * @internal
 */
#[CoversClass(ExistingPerson::class)]
#[CoversClass(ReconcileConflict::class)]
#[CoversClass(ReconcilePlan::class)]
#[CoversClass(Reconciler::class)]
final class GenealogyReconcilerTest extends TestCase
{
    // ---------------------------------------------------------- first import

    public function testFirstImportAddsEverybody(): void
    {
        $tree = new TreeState();
        $plan = $tree->import(self::doc('v1.ged'));

        self::assertSame([
            'added' => 11,
            'changed' => 0,
            'unchanged' => 0,
            'removed' => 0,
            'restored' => 0,
            'conflicts' => 0,
        ], $plan->summary());

        self::assertCount(11, $tree->people);
    }

    public function testImportingTheSameFileAgainChangesNothing(): void
    {
        $tree = new TreeState();
        $tree->import(self::doc('v1.ged'));

        $plan = $tree->import(self::doc('v1.ged'));

        self::assertSame(0, $plan->summary()['added']);
        self::assertSame(0, $plan->summary()['changed']);
        self::assertSame(0, $plan->summary()['removed']);
        self::assertSame(11, $plan->summary()['unchanged']);
        self::assertCount(11, $tree->people);
    }

    // -------------------------------------------------- the central promise

    public function testMappingSurvivesRenumberedXrefsAndEditedFacts(): void
    {
        $tree = new TreeState();
        $tree->import(self::doc('v1.ged'));

        // The Karl of the Hamburg line, mapped to a Memories person by hand
        $karl = $tree->find('Karl Pohle', 'Hamburg');
        self::assertNotNull($karl);
        $tree->mappings[$karl] = 17;

        // The second export renumbers every cross reference, gives Karl a
        // middle name and corrects a birth year.
        $plan = $tree->import(self::doc('v2.ged'));

        // Same internal person, so the mapping is untouched
        self::assertSame($karl, $plan->matched['P900']);
        self::assertSame(17, $tree->mappingOf($karl));
        self::assertTrue($tree->isActive($karl));
        self::assertSame('Karl Friedrich Pohle', $tree->nameOf($karl));

        // And it was recognised by its identity, not by a cross reference
        self::assertSame('identity', $plan->matchedBy['P900']);
    }

    public function testEveryCrossReferenceChangedAndNobodyWasLost(): void
    {
        $tree = new TreeState();
        $tree->import(self::doc('v1.ged'));
        $before = array_keys($tree->people);

        $plan = $tree->import(self::doc('v2.ged'));

        // Ten of the eleven are re-identified; only Greta left the file
        self::assertCount(10, $plan->matched);
        self::assertSame(['xref'], array_values(array_unique(array_merge(
            ...array_values(array_map(
                static fn (array $fields) => array_intersect($fields, ['xref']),
                $plan->changes,
            )),
        ))));

        // No id was ever reused or dropped
        self::assertSame($before, \array_slice(array_keys($tree->people), 0, \count($before)));
    }

    public function testCorrectedBirthYearKeepsThePerson(): void
    {
        $tree = new TreeState();
        $tree->import(self::doc('v1.ged'));

        $anna = $tree->find('Anna Schmidt');
        self::assertNotNull($anna);
        $tree->mappings[$anna] = 88;

        // 1927 becomes 1928 in the new export
        $plan = $tree->import(self::doc('v2.ged'));

        self::assertSame($anna, $plan->matched['P902']);
        self::assertSame(88, $tree->mappingOf($anna));
        self::assertContains('birth_date', $plan->changes['P902']);
    }

    // ---------------------------------------------------- add, remove, return

    public function testANewPersonIsAdded(): void
    {
        $tree = new TreeState();
        $tree->import(self::doc('v1.ged'));

        $plan = $tree->import(self::doc('v2.ged'));

        self::assertSame(['P911'], $plan->added);
        self::assertNotNull($tree->find('Lena Pohle'));
    }

    public function testARemovedPersonIsSwitchedOffAndKeepsItsMapping(): void
    {
        $tree = new TreeState();
        $tree->import(self::doc('v1.ged'));

        $greta = $tree->find('Greta Pohle');
        self::assertNotNull($greta);
        $tree->mappings[$greta] = 41;

        $plan = $tree->import(self::doc('v2.ged'));

        self::assertSame([$greta], $plan->deactivated);
        self::assertFalse($tree->isActive($greta));

        // The row is still there, and so is the mapping
        self::assertArrayHasKey($greta, $tree->people);
        self::assertSame(41, $tree->mappingOf($greta));

        // And the user is told, because a mapped person disappearing matters
        self::assertSame(
            [ReconcileConflict::REMOVED_MAPPED],
            array_map(static fn (ReconcileConflict $c) => $c->kind, $plan->conflicts),
        );
    }

    public function testAPersonThatComesBackIsTheSamePersonAgain(): void
    {
        $tree = new TreeState();
        $tree->import(self::doc('v1.ged'));

        $greta = $tree->find('Greta Pohle');
        self::assertNotNull($greta);
        $tree->mappings[$greta] = 41;

        $tree->import(self::doc('v2.ged'));      // Greta is gone
        self::assertFalse($tree->isActive($greta));

        $plan = $tree->import(self::doc('v1.ged')); // and comes back

        self::assertContains($greta, $plan->reactivated);
        self::assertTrue($tree->isActive($greta));
        self::assertSame(41, $tree->mappingOf($greta));

        // No second row was created for her
        self::assertSame([$greta], $tree->findAll('Greta Pohle'));
    }

    // --------------------------------------------------------- hard cases

    public function testTwoPeopleOfTheSameNameStayTwoPeople(): void
    {
        $tree = new TreeState();
        $tree->import(self::doc('v1.ged'));

        $hamburg = $tree->find('Karl Pohle', 'Hamburg');
        $bremen = $tree->find('Karl Pohle', 'Bremen');

        self::assertNotNull($hamburg);
        self::assertNotNull($bremen);
        self::assertNotSame($hamburg, $bremen);

        $tree->mappings[$hamburg] = 17;
        $tree->mappings[$bremen] = 99;

        $plan = $tree->import(self::doc('v2.ged'));

        // Each is matched to the right one of the two, despite identical
        // names and identical birth dates
        self::assertSame($hamburg, $plan->matched['P900']);
        self::assertSame($bremen, $plan->matched['P907']);
        self::assertSame(17, $tree->mappingOf($hamburg));
        self::assertSame(99, $tree->mappingOf($bremen));
    }

    public function testTheNameAloneIsNeverEnoughToMerge(): void
    {
        // Someone known only by name, and a record known only by the same
        // name. Nothing corroborates it, so nothing is merged.
        $existing = [self::person(1, 'Karl', 'Pohle')];

        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @X1@ INDI
            1 NAME Karl /Pohle/
            0 TRLR
            GED);

        $plan = Reconciler::reconcile($existing, $doc);

        self::assertSame([], $plan->matched);
        self::assertSame(['X1'], $plan->added);
    }

    public function testAnAmbiguousRecordBecomesAQuestionNotAMerge(): void
    {
        // Two stored people that are indistinguishable from each other, and a
        // record that fits both equally well.
        $existing = [
            self::person(1, 'Karl', 'Pohle', birth: '1924', hasMapping: true),
            self::person(2, 'Karl', 'Pohle', birth: '1924'),
        ];

        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @X1@ INDI
            1 NAME Karl /Pohle/
            1 BIRT
            2 DATE 1924
            0 TRLR
            GED);

        $plan = Reconciler::reconcile($existing, $doc);

        // Nothing merged, nothing lost
        self::assertSame([], $plan->matched);
        self::assertSame(['X1'], $plan->added);

        $ambiguous = self::conflictsOfKind($plan, ReconcileConflict::AMBIGUOUS);
        self::assertCount(1, $ambiguous);
        self::assertSame([1, 2], array_column($ambiguous[0]->candidates, 'id'));

        // Both candidates stay active while the question is open, so nobody
        // vanishes from the tree because of an unanswered question
        self::assertSame([], $plan->deactivated);
    }

    public function testRelationsSeparatePeopleThatLookAlike(): void
    {
        // Same name, same birth year, different parents. The first pass leaves
        // it open; the second pass resolves it through the parents, which were
        // themselves matched in the first pass.
        $tree = new TreeState();
        $tree->import(GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @I1@ INDI
            1 NAME Otto /Pohle/
            1 SEX M
            1 BIRT
            2 DATE 1890
            1 FAMS @F1@
            0 @I2@ INDI
            1 NAME Erna /Vogel/
            1 SEX F
            1 BIRT
            2 DATE 1893
            1 FAMS @F2@
            0 @I3@ INDI
            1 NAME Hans /Pohle/
            1 SEX M
            1 BIRT
            2 DATE 1920
            1 FAMC @F1@
            0 @I4@ INDI
            1 NAME Hans /Pohle/
            1 SEX M
            1 BIRT
            2 DATE 1920
            1 FAMC @F2@
            0 @F1@ FAM
            1 HUSB @I1@
            1 CHIL @I3@
            0 @F2@ FAM
            1 WIFE @I2@
            1 CHIL @I4@
            0 TRLR
            GED));

        $ottosSon = null;
        $ernasSon = null;
        foreach ($tree->findAll('Hans Pohle') as $id) {
            if (\in_array($tree->find('Otto Pohle'), $tree->parents[$id], true)) {
                $ottosSon = $id;
            } else {
                $ernasSon = $id;
            }
        }

        self::assertNotNull($ottosSon);
        self::assertNotNull($ernasSon);

        // Re-export with different cross references, same content
        $plan = $tree->import(GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @A9@ INDI
            1 NAME Otto /Pohle/
            1 SEX M
            1 BIRT
            2 DATE 1890
            1 FAMS @G7@
            0 @B8@ INDI
            1 NAME Erna /Vogel/
            1 SEX F
            1 BIRT
            2 DATE 1893
            1 FAMS @G8@
            0 @C7@ INDI
            1 NAME Hans /Pohle/
            1 SEX M
            1 BIRT
            2 DATE 1920
            1 FAMC @G7@
            0 @D6@ INDI
            1 NAME Hans /Pohle/
            1 SEX M
            1 BIRT
            2 DATE 1920
            1 FAMC @G8@
            0 @G7@ FAM
            1 HUSB @A9@
            1 CHIL @C7@
            0 @G8@ FAM
            1 WIFE @B8@
            1 CHIL @D6@
            0 TRLR
            GED));

        self::assertSame($ottosSon, $plan->matched['C7'], 'the son of Otto is recognised through his father');
        self::assertSame($ernasSon, $plan->matched['D6'], 'the son of Erna is recognised through her');
        self::assertSame('relations', $plan->matchedBy['C7']);
        self::assertSame([], $plan->added);
    }

    public function testTheOldestGenerationIsRecognisedThroughTheirChildren(): void
    {
        // The people at the top of a real tree usually have no dates, no
        // parents, and a partner who is just as bare. Their children are the
        // only evidence of who they are, and the evidence has to travel up
        // more than one generation to reach them.
        $ged = <<<'GED'
            0 HEAD
            0 @A1@ INDI
            1 NAME Johann Carl /Zaubitzer/
            1 SEX M
            1 FAMS @X1@
            0 @A2@ INDI
            1 NAME Wilhelmine Auguste /Knabe/
            1 SEX F
            1 FAMS @X1@
            0 @B1@ INDI
            1 NAME Olga Agnes /Zaubitzer/
            1 SEX F
            1 FAMC @X1@
            1 FAMS @X2@
            0 @B2@ INDI
            1 NAME Karl-Richard /Rübenack/
            1 SEX M
            1 FAMS @X2@
            0 @C1@ INDI
            1 NAME Hannelore /Rübenack/
            1 SEX F
            1 BIRT
            2 DATE 4 APR 1935
            2 PLAC Hamburg, Germany
            1 FAMC @X2@
            0 @X1@ FAM
            1 HUSB @A1@
            1 WIFE @A2@
            1 CHIL @B1@
            0 @X2@ FAM
            1 HUSB @B2@
            1 WIFE @B1@
            1 CHIL @C1@
            0 TRLR
            GED;

        $tree = new TreeState();
        $tree->import(GedcomParser::parse($ged));

        $ids = [];
        foreach (array_keys($tree->people) as $id) {
            $ids[$tree->nameOf($id)] = $id;
            $tree->mappings[$id] = 500 + $id;
        }

        self::assertCount(5, $ids);

        // Re-export with every cross reference renumbered. Only Hannelore
        // has a date to go on; everybody else has to be reached from her.
        $plan = $tree->import(GedcomParser::parse(strtr($ged, [
            '@A1@' => '@P71@', '@A2@' => '@P72@', '@B1@' => '@P73@',
            '@B2@' => '@P74@', '@C1@' => '@P75@',
            '@X1@' => '@U81@', '@X2@' => '@U82@',
        ])));

        self::assertSame([], $plan->added, 'nobody was imported a second time');
        self::assertSame([], $plan->deactivated);
        self::assertSame([], $plan->conflicts);
        self::assertCount(5, $plan->matched);

        // The great-grandparents are two generations above the only dated
        // person, so they are only reachable once the generation between
        // them has been matched.
        self::assertSame($ids['Johann Carl Zaubitzer'], $plan->matched['P71']);
        self::assertSame($ids['Wilhelmine Auguste Knabe'], $plan->matched['P72']);
        self::assertSame('relations', $plan->matchedBy['P71']);

        foreach ($ids as $id) {
            self::assertSame(500 + $id, $tree->mappings[$id]);
            self::assertTrue($tree->isActive($id));
        }
    }

    public function testAStableIdentifierBeatsEverythingElse(): void
    {
        $existing = [self::person(1, 'Karl', 'Pohle', birth: '1924', identifiers: [
            ['kind' => '_UID', 'value' => 'ABC-123'],
        ])];

        // Same identifier, but the name and the year both changed
        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @Z9@ INDI
            1 NAME Karl Friedrich /Pohle-Vogel/
            1 BIRT
            2 DATE 1926
            1 _UID ABC-123
            0 TRLR
            GED);

        $plan = Reconciler::reconcile($existing, $doc);

        self::assertSame(1, $plan->matched['Z9']);
        self::assertSame('identifier', $plan->matchedBy['Z9']);
    }

    public function testTheXrefIsUsedWhenNothingBetterIsAvailable(): void
    {
        $existing = [self::person(1, 'Karl', 'Pohle', xref: 'I1')];

        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @I1@ INDI
            1 NAME Karl /Pohle/
            0 TRLR
            GED);

        $plan = Reconciler::reconcile($existing, $doc);

        self::assertSame(1, $plan->matched['I1']);
        self::assertSame('xref', $plan->matchedBy['I1']);
    }

    public function testADifferentSexIsNeverMergedAutomatically(): void
    {
        $existing = [self::person(1, 'Andrea', 'Pohle', birth: '12 MAR 1924', sex: 'F')];

        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @X1@ INDI
            1 NAME Andrea /Pohle/
            1 SEX M
            1 BIRT
            2 DATE 12 MAR 1924
            0 TRLR
            GED);

        $plan = Reconciler::reconcile($existing, $doc);

        self::assertSame([], $plan->matched);
        self::assertCount(1, self::conflictsOfKind($plan, ReconcileConflict::AMBIGUOUS));
    }

    public function testMultiplePartnershipsAndHalfSiblingsSurviveAnUpdate(): void
    {
        $tree = new TreeState();
        $tree->import(self::doc('v1.ged'));

        $karl = $tree->get('Karl Pohle', 'Hamburg');
        $peter = $tree->get('Peter Pohle');   // child of the second marriage
        $hans = $tree->get('Hans Pohle');     // child of the first

        $tree->import(self::doc('v2.ged'));

        // Karl still has both partners, and both children still have him as
        // their only shared parent.
        self::assertCount(2, $tree->spouses[$karl]);
        self::assertSame([$karl], array_values(array_intersect($tree->parents[$hans], $tree->parents[$peter])));
    }

    public function testTheSamePersonInTwoTreesIsTwoIndependentPeople(): void
    {
        $motherSide = new TreeState();
        $fatherSide = new TreeState();

        $motherSide->import(self::doc('v1.ged'));
        $fatherSide->import(self::doc('v1.ged'));

        $a = $motherSide->get('Karl Pohle', 'Hamburg');
        $b = $fatherSide->get('Karl Pohle', 'Hamburg');

        $motherSide->mappings[$a] = 17;
        $fatherSide->mappings[$b] = 17;

        // The mappings may point at the same Memories person, but the trees
        // keep their own person rows and their own history.
        $motherSide->import(self::doc('v2.ged'));

        self::assertSame('Karl Friedrich Pohle', $motherSide->nameOf($a));
        self::assertSame('Karl Pohle', $fatherSide->nameOf($b));
        self::assertSame(17, $motherSide->mappingOf($a));
        self::assertSame(17, $fatherSide->mappingOf($b));
    }

    // ------------------------------------------------------ mapping review

    public function testASmallEditDoesNotAskAboutTheMapping(): void
    {
        $tree = new TreeState();
        $tree->import(self::doc('v1.ged'));
        $tree->mappings[(int) $tree->find('Karl Pohle', 'Hamburg')] = 17;

        $plan = $tree->import(self::doc('v2.ged'));

        // "Karl" becoming "Karl Friedrich" is ordinary upkeep of a tree
        self::assertSame([], self::conflictsOfKind($plan, ReconcileConflict::MAPPING_REVIEW));
    }

    public function testALargeEditAsksAboutTheMappingButKeepsIt(): void
    {
        $existing = [self::person(1, 'Karl', 'Pohle', birth: '1924', identifiers: [
            ['kind' => '_UID', 'value' => 'ABC-123'],
        ], hasMapping: true)];

        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @X1@ INDI
            1 NAME Wilhelm /Pohle/
            1 BIRT
            2 DATE 1931
            1 _UID ABC-123
            0 TRLR
            GED);

        $plan = Reconciler::reconcile($existing, $doc);

        // Still the same person, so the mapping stays
        self::assertSame(1, $plan->matched['X1']);

        // But the user is asked to have a look
        $review = self::conflictsOfKind($plan, ReconcileConflict::MAPPING_REVIEW);
        self::assertCount(1, $review);
        self::assertSame(1, $review[0]->personId);
        self::assertSame('Karl Pohle', $review[0]->detail['was']['name']);
        self::assertSame('Wilhelm Pohle', $review[0]->detail['now']['name']);
    }

    public function testDuplicateIdentifiersInTheFileAreReportedNotTrusted(): void
    {
        $existing = [self::person(1, 'Karl', 'Pohle', identifiers: [['kind' => '_UID', 'value' => 'DUP']])];

        $doc = GedcomParser::parse(<<<'GED'
            0 HEAD
            0 @X1@ INDI
            1 NAME Karl /Pohle/
            1 _UID DUP
            0 @X2@ INDI
            1 NAME Anna /Schmidt/
            1 _UID DUP
            0 TRLR
            GED);

        $plan = Reconciler::reconcile($existing, $doc);

        self::assertSame([], $plan->matched, 'a broken identifier is trusted for nobody');
        self::assertCount(1, self::conflictsOfKind($plan, ReconcileConflict::DUPLICATE_ID));
    }

    // ---------------------------------------------------------------- helpers

    private static function doc(string $name): GedcomDocument
    {
        $path = __DIR__.'/../assets/genealogy/'.$name;

        // The GEDCOM fixtures hold family data and are kept out of the repo.
        if (!is_file($path)) {
            self::markTestSkipped("GEDCOM fixture {$name} is not available");
        }

        return GedcomParser::parseFile($path);
    }

    /**
     * @param list<array{kind: string, value: string}> $identifiers
     */
    private static function person(
        int $id,
        string $given,
        string $surname,
        string $birth = '',
        string $death = '',
        string $sex = '',
        ?string $xref = null,
        array $identifiers = [],
        bool $hasMapping = false,
    ): ExistingPerson {
        return new ExistingPerson(
            id: $id,
            xref: $xref,
            active: true,
            given: $given,
            surname: $surname,
            sex: $sex,
            birth: \OCA\Memories\Genealogy\GedcomDate::parse($birth),
            birthPlace: '',
            death: \OCA\Memories\Genealogy\GedcomDate::parse($death),
            deathPlace: '',
            identifiers: $identifiers,
            hasMapping: $hasMapping,
        );
    }

    /**
     * @return list<ReconcileConflict>
     */
    private static function conflictsOfKind(ReconcilePlan $plan, string $kind): array
    {
        return array_values(array_filter(
            $plan->conflicts,
            static fn (ReconcileConflict $conflict) => $conflict->kind === $kind,
        ));
    }
}

/**
 * An in-memory stand-in for one stored family tree.
 *
 * It performs the same steps {@see \OCA\Memories\Db\GenealogyQuery::applyPlan}
 * performs against the database: a permanent id is handed out once per person,
 * people are switched off rather than deleted, and a mapping hangs off the
 * permanent id rather than off a GEDCOM cross reference. That is what lets the
 * full import and update cycle be tested without a server.
 *
 * @internal
 */
final class TreeState
{
    /** @var array<int, array<string, mixed>> */
    public array $people = [];

    /** @var array<int, list<array{kind: string, value: string}>> */
    public array $identifiers = [];

    /** @var array<int, list<int>> */
    public array $parents = [];

    /** @var array<int, list<int>> */
    public array $spouses = [];

    /** @var array<int, list<int>> */
    public array $children = [];

    /** @var array<int, int> Person id to Memories person id */
    public array $mappings = [];

    private int $nextId = 1;

    /**
     * Reconcile a document against the current state and apply the result.
     */
    public function import(GedcomDocument $doc): ReconcilePlan
    {
        $plan = Reconciler::reconcile($this->snapshot(), $doc);
        $this->apply($doc, $plan);

        return $plan;
    }

    /**
     * @return list<ExistingPerson>
     */
    public function snapshot(): array
    {
        $out = [];

        foreach ($this->people as $id => $row) {
            $out[] = ExistingPerson::fromRow(
                $row,
                $this->identifiers[$id] ?? [],
                $this->parents[$id] ?? [],
                $this->spouses[$id] ?? [],
                $this->children[$id] ?? [],
                isset($this->mappings[$id]),
            );
        }

        return $out;
    }

    /**
     * Find a person by displayed name, narrowed by birth place when two
     * people share a name.
     */
    public function find(string $name, string $birthPlace = ''): ?int
    {
        foreach ($this->people as $id => $row) {
            if ($this->nameOf($id) !== $name) {
                continue;
            }

            if ('' !== $birthPlace && !str_contains((string) $row['birth_place'], $birthPlace)) {
                continue;
            }

            return $id;
        }

        return null;
    }

    /**
     * @return list<int>
     */
    public function findAll(string $name): array
    {
        return array_values(array_filter(
            array_keys($this->people),
            fn (int $id) => $this->nameOf($id) === $name,
        ));
    }

    public function isActive(int $id): bool
    {
        return (bool) ($this->people[$id]['active'] ?? false);
    }

    public function mappingOf(int $id): ?int
    {
        return $this->mappings[$id] ?? null;
    }

    /** Like find(), for people the test expects to exist. */
    public function get(string $name, string $birthPlace = ''): int
    {
        return $this->find($name, $birthPlace) ?? throw new \RuntimeException("{$name} not found");
    }

    public function nameOf(int $id): string
    {
        $row = $this->people[$id] ?? [];

        return trim(((string) ($row['given_name'] ?? '')).' '.((string) ($row['surname'] ?? '')));
    }

    private function apply(GedcomDocument $doc, ReconcilePlan $plan): void
    {
        $xrefToId = $plan->matched;

        foreach ($plan->added as $xref) {
            $xrefToId[$xref] = $this->nextId++;
        }

        foreach ($doc->individuals as $xref => $record) {
            $id = $xrefToId[$xref];

            $this->people[$id] = [
                'id' => $id,
                'xref' => $xref,
                'active' => true,
                'given_name' => $record->given,
                'surname' => $record->surname,
                'sex' => $record->sex,
                'birth_date' => $record->birth->date->raw,
                'birth_place' => $record->birth->place,
                'death_date' => $record->death->date->raw,
                'death_place' => $record->death->place,
            ];

            $this->identifiers[$id] = $record->identifiers;
        }

        foreach ($doc->individuals as $xref => $record) {
            $id = $xrefToId[$xref];
            $this->parents[$id] = self::translate($doc->parentsOf($xref), $xrefToId);
            $this->spouses[$id] = self::translate($doc->spousesOf($xref), $xrefToId);
            $this->children[$id] = self::translate($doc->childrenOf($xref), $xrefToId);
        }

        foreach ($plan->deactivated as $id) {
            $this->people[$id]['active'] = false;
        }

        foreach ($plan->reactivated as $id) {
            $this->people[$id]['active'] = true;
        }
    }

    /**
     * @param list<string>       $xrefs
     * @param array<string, int> $xrefToId
     *
     * @return list<int>
     */
    private static function translate(array $xrefs, array $xrefToId): array
    {
        return array_values(array_filter(array_map(
            static fn (string $xref) => $xrefToId[$xref] ?? null,
            $xrefs,
        )));
    }
}
