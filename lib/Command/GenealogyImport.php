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

use OCA\Memories\Db\GenealogyQuery;
use OCA\Memories\Genealogy\GedcomParser;
use OCA\Memories\Genealogy\Reconciler;
use OCA\Memories\Util;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Import or update a family tree from the command line.
 *
 * The web interface does the same thing, but a very large export is easier
 * to hand over on the server than through a browser upload, and `--dry-run`
 * makes it easy to see what an update would do before committing to it.
 */
final class GenealogyImport extends Command
{
    public function __construct(
        private GenealogyQuery $query,
        private Util $util,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->setName('memories:genealogy:import')
            ->setDescription('Import or update a family tree from a GEDCOM file')
            ->addArgument('file', InputArgument::OPTIONAL, 'Path to the GEDCOM file')
            ->addOption('tree', 't', InputOption::VALUE_REQUIRED, 'Id of the tree to import into')
            ->addOption('dry-run', 'd', InputOption::VALUE_NONE, 'Only report what would change')
            ->addOption('list-trees', 'l', InputOption::VALUE_NONE, 'List the trees and their ids')
        ;
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('list-trees')) {
            return $this->listTrees($output);
        }

        $path = (string) $input->getArgument('file');
        if ('' === $path || !is_file($path)) {
            $output->writeln("<error>No such file: {$path}</error>");

            return 1;
        }

        $treeId = (int) $input->getOption('tree');
        $tree = $treeId > 0 ? $this->query->getTree($treeId) : null;
        if (null === $tree) {
            $output->writeln('<error>Pass an existing tree with --tree; use --list-trees to see them.</error>');

            return 1;
        }

        $content = (string) file_get_contents($path);
        $doc = GedcomParser::parse($content);

        if ([] === $doc->individuals) {
            $output->writeln('<error>The file contains no people.</error>');

            return 1;
        }

        $plan = Reconciler::reconcile($this->query->getPeopleForReconcile($treeId), $doc);
        $summary = $plan->summary();

        $output->writeln("Tree: <info>{$tree['name']}</info> (#{$treeId})");
        $output->writeln(\sprintf('People in file: %d, families: %d', \count($doc->individuals), \count($doc->families)));
        $output->writeln('');

        foreach ([
            'added' => 'people added',
            'changed' => 'people changed',
            'unchanged' => 'people unchanged',
            'removed' => 'people no longer in the file',
            'restored' => 'people that came back',
            'conflicts' => 'questions for the user',
        ] as $key => $label) {
            $output->writeln(\sprintf('  %-32s %d', $label, $summary[$key]));
        }

        if ([] !== $doc->warnings) {
            $output->writeln('');
            $output->writeln('<comment>Parser warnings:</comment>');
            foreach (\array_slice($doc->warnings, 0, 10) as $warning) {
                $output->writeln('  '.$warning);
            }
        }

        if ($input->getOption('dry-run')) {
            $output->writeln('');
            $output->writeln('<comment>Dry run: nothing was written.</comment>');

            return 0;
        }

        $importId = $this->query->createImport(
            treeId: $treeId,
            filename: basename($path),
            checksum: hash('sha256', $content),
            filesize: (int) filesize($path),
            uid: 'occ',
            report: ['header' => $doc->header, 'warnings' => \array_slice($doc->warnings, 0, 50)],
        );

        // The plan is computed again inside the transaction, so that what is
        // written is decided against the state the write actually sees.
        $counts = $this->util->transaction(function () use ($treeId, $importId, $doc) {
            $plan = Reconciler::reconcile($this->query->getPeopleForReconcile($treeId), $doc);

            return $this->query->applyPlan($treeId, $importId, $doc, $plan);
        });

        $this->query->finishImport($importId, 'applied', $counts, [
            'header' => $doc->header,
            'warnings' => \array_slice($doc->warnings, 0, 50),
        ]);

        $output->writeln('');
        $output->writeln("<info>Imported.</info> Import #{$importId}");

        if ($counts['conflicts_count'] > 0) {
            $output->writeln(\sprintf(
                '<comment>%d question(s) need a decision in the Stammbaum view.</comment>',
                $counts['conflicts_count'],
            ));
        }

        return 0;
    }

    private function listTrees(OutputInterface $output): int
    {
        // Every tree, regardless of who may see it; this is an admin tool
        $trees = $this->query->getAllTrees();

        if ([] === $trees) {
            $output->writeln('No trees yet. Create one in the Stammbaum view.');

            return 0;
        }

        foreach ($trees as $tree) {
            $imports = $this->query->listImports($tree['id'], 1);
            $last = $imports[0] ?? null;

            $output->writeln(\sprintf(
                '  #%-4d %-40s folder %-10d %s',
                $tree['id'],
                $tree['name'],
                $tree['folder_id'],
                null !== $last
                    ? \sprintf('last import %s, %d people', date('Y-m-d', $last['imported_at']), $last['person_count'])
                    : 'never imported',
            ));
        }

        return 0;
    }
}
