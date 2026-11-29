<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2026 Nemo Pohle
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

namespace OCA\Memories\Command;

use OCA\Memories\Genealogy\GedcomDocument;
use OCA\Memories\Genealogy\GedcomIndividual;
use OCA\Memories\Genealogy\GedcomParser;
use OCA\Memories\Genealogy\Reconciler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Report what is actually inside a GEDCOM file.
 *
 * Two questions this answers that no amount of reading the standard can:
 * which vendor tags a particular export uses, and whether the cross
 * references of two exports of the same tree agree. Run it against two
 * Ancestry exports of the same tree and it measures the cross reference
 * stability directly instead of assuming it.
 */
final class GenealogyInspect extends Command
{
    #[\Override]
    protected function configure(): void
    {
        $this
            ->setName('memories:genealogy:inspect')
            ->setDescription('Inspect a GEDCOM file, and optionally compare it with an older export')
            ->addArgument('file', InputArgument::REQUIRED, 'Path to the GEDCOM file')
            ->addArgument('previous', InputArgument::OPTIONAL, 'Path to an earlier export of the same tree')
        ;
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = (string) $input->getArgument('file');
        if (!is_file($path)) {
            $output->writeln("<error>No such file: {$path}</error>");

            return 1;
        }

        $doc = GedcomParser::parseFile($path);

        $this->reportHeader($output, $doc, $path);
        $this->reportContent($output, $doc);
        $this->reportIdentifiers($output, $doc);
        $this->reportTags($output, $doc);
        $this->reportWarnings($output, $doc);

        $previous = $input->getArgument('previous');
        if (\is_string($previous) && '' !== $previous) {
            if (!is_file($previous)) {
                $output->writeln("<error>No such file: {$previous}</error>");

                return 1;
            }

            $this->reportComparison($output, GedcomParser::parseFile($previous), $doc);
        }

        return 0;
    }

    private function reportHeader(OutputInterface $output, GedcomDocument $doc, string $path): void
    {
        $output->writeln('');
        $output->writeln('<info>File</info>');
        $output->writeln(\sprintf('  %-22s %s', 'path', $path));
        $output->writeln(\sprintf('  %-22s %s', 'size', $this->humanSize((int) filesize($path))));

        foreach ($doc->header as $key => $value) {
            $output->writeln(\sprintf('  %-22s %s', $key, $value));
        }
    }

    private function reportContent(OutputInterface $output, GedcomDocument $doc): void
    {
        $withBirth = 0;
        $withBirthDay = 0;
        $withDeath = 0;
        $withPlace = 0;
        $withSex = 0;

        foreach ($doc->individuals as $individual) {
            if (null !== $individual->birth->date->year) {
                ++$withBirth;
            }
            if (null !== $individual->birth->date->day) {
                ++$withBirthDay;
            }
            if (null !== $individual->death->date->year) {
                ++$withDeath;
            }
            if ('' !== $individual->birth->place) {
                ++$withPlace;
            }
            if ('' !== $individual->sex) {
                ++$withSex;
            }
        }

        $total = max(1, \count($doc->individuals));

        $output->writeln('');
        $output->writeln('<info>Content</info>');
        $output->writeln(\sprintf('  %-22s %d', 'people', \count($doc->individuals)));
        $output->writeln(\sprintf('  %-22s %d', 'families', \count($doc->families)));
        $output->writeln(\sprintf('  %-22s %d (%d%%)', 'with birth year', $withBirth, 100 * $withBirth / $total));
        $output->writeln(\sprintf('  %-22s %d (%d%%)', 'with exact birth date', $withBirthDay, 100 * $withBirthDay / $total));
        $output->writeln(\sprintf('  %-22s %d (%d%%)', 'with death year', $withDeath, 100 * $withDeath / $total));
        $output->writeln(\sprintf('  %-22s %d (%d%%)', 'with birth place', $withPlace, 100 * $withPlace / $total));
        $output->writeln(\sprintf('  %-22s %d (%d%%)', 'with sex', $withSex, 100 * $withSex / $total));

        // How many people share a name with somebody else. This is the number
        // that decides how much work the identity matching really has to do.
        $names = [];
        foreach ($doc->individuals as $individual) {
            $names[$individual->nameKey()] = ($names[$individual->nameKey()] ?? 0) + 1;
        }
        $shared = array_sum(array_filter($names, static fn (int $count) => $count > 1));

        $output->writeln(\sprintf('  %-22s %d', 'sharing a name', $shared));
    }

    private function reportIdentifiers(OutputInterface $output, GedcomDocument $doc): void
    {
        $counts = [];
        foreach ($doc->individuals as $individual) {
            foreach ($individual->identifiers as $identifier) {
                $counts[$identifier['kind']] = ($counts[$identifier['kind']] ?? 0) + 1;
            }
        }

        $output->writeln('');
        $output->writeln('<info>Stable identifiers</info>');

        if ([] === $counts) {
            $output->writeln('  <comment>none</comment>');
            $output->writeln('  This export carries no persistent identifier for a person, so an');
            $output->writeln('  update has to recognise people by their name, dates and relatives.');
            $output->writeln('  That is what the reconciler is built for; nothing is wrong here.');

            return;
        }

        arsort($counts);
        foreach ($counts as $kind => $count) {
            $output->writeln(\sprintf('  %-22s %d of %d people', $kind, $count, \count($doc->individuals)));
        }

        $output->writeln('  Tags considered: '.implode(', ', GedcomIndividual::ID_TAGS));
    }

    private function reportTags(OutputInterface $output, GedcomDocument $doc): void
    {
        $vendor = [];
        foreach ($doc->tagStats as $path => $count) {
            foreach (explode('.', $path) as $segment) {
                if (str_starts_with($segment, '_')) {
                    $vendor[$path] = $count;

                    break;
                }
            }
        }

        $output->writeln('');
        $output->writeln('<info>Vendor extensions</info>');

        if ([] === $vendor) {
            $output->writeln('  none');
        } else {
            arsort($vendor);
            foreach ($vendor as $path => $count) {
                $output->writeln(\sprintf('  %-40s %d', $path, $count));
            }
            $output->writeln('  All of these are parsed and none of them stop the import.');
        }

        $output->writeln('');
        $output->writeln('<info>All tags under INDI</info>');
        $indi = array_filter(
            $doc->tagStats,
            static fn (string $path) => str_starts_with($path, 'INDI.'),
            ARRAY_FILTER_USE_KEY,
        );
        arsort($indi);
        foreach (\array_slice($indi, 0, 40, true) as $path => $count) {
            $output->writeln(\sprintf('  %-40s %d', $path, $count));
        }
    }

    private function reportWarnings(OutputInterface $output, GedcomDocument $doc): void
    {
        if ([] === $doc->warnings) {
            return;
        }

        $output->writeln('');
        $output->writeln('<comment>Warnings</comment>');
        foreach (\array_slice($doc->warnings, 0, 20) as $warning) {
            $output->writeln('  '.$warning);
        }
    }

    /**
     * Measure how well two exports of the same tree agree.
     */
    private function reportComparison(OutputInterface $output, GedcomDocument $old, GedcomDocument $new): void
    {
        $output->writeln('');
        $output->writeln('<info>Comparison with the earlier export</info>');

        $shared = array_intersect(array_keys($old->individuals), array_keys($new->individuals));

        $sameXrefSamePerson = 0;
        $sameXrefOtherPerson = 0;

        foreach ($shared as $xref) {
            $a = $old->individuals[$xref];
            $b = $new->individuals[$xref];

            $sameName = $a->nameKey() === $b->nameKey();
            $sameBirth = $a->birth->date->year === $b->birth->date->year;

            if ($sameName && $sameBirth) {
                ++$sameXrefSamePerson;
            } else {
                ++$sameXrefOtherPerson;
            }
        }

        $output->writeln(\sprintf('  %-34s %d', 'people in the earlier export', \count($old->individuals)));
        $output->writeln(\sprintf('  %-34s %d', 'people in this export', \count($new->individuals)));
        $output->writeln(\sprintf('  %-34s %d', 'cross references in both', \count($shared)));
        $output->writeln(\sprintf('  %-34s %d', 'and describing the same person', $sameXrefSamePerson));
        $output->writeln(\sprintf('  %-34s %d', 'but describing somebody else', $sameXrefOtherPerson));

        if ($sameXrefOtherPerson > 0) {
            $output->writeln('');
            $output->writeln('  <comment>The cross references of these two exports are not stable.</comment>');
            $output->writeln('  Matching on them alone would attach photo mappings to the wrong people.');
        }

        // What the reconciler makes of it, which is the number that matters
        $existing = [];
        $id = 0;
        foreach ($old->individuals as $individual) {
            $existing[] = new \OCA\Memories\Genealogy\ExistingPerson(
                id: ++$id,
                xref: $individual->xref,
                active: true,
                given: $individual->given,
                surname: $individual->surname,
                sex: $individual->sex,
                birth: $individual->birth->date,
                birthPlace: $individual->birth->place,
                death: $individual->death->date,
                deathPlace: $individual->death->place,
                identifiers: $individual->identifiers,
            );
        }

        $plan = Reconciler::reconcile($existing, $new);
        $summary = $plan->summary();

        $output->writeln('');
        $output->writeln('  <info>What an update would do</info>');
        foreach ($summary as $key => $value) {
            $output->writeln(\sprintf('    %-20s %d', $key, $value));
        }

        $output->writeln(\sprintf(
            '    %-20s %s',
            'matched by',
            json_encode(array_count_values($plan->matchedBy)),
        ));
    }

    private function humanSize(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB'];
        $index = 0;

        while ($bytes >= 1024 && $index < \count($units) - 1) {
            $bytes = (int) ($bytes / 1024);
            ++$index;
        }

        $unit = $units[$index] ?? 'GiB';

        return "{$bytes} {$unit}";
    }
}
