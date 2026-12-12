<?php

declare(strict_types=1);

namespace Semitexa\Update\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Update\Discovery\DiscoveredPatch;
use Semitexa\Update\Domain\Enum\UpdatePhase;
use Semitexa\Update\Exception\UpdateException;
use Semitexa\Update\Domain\Model\Plan;
use Semitexa\Update\Application\Service\MachineReport\UpdateMachineReport;
use Semitexa\Update\Application\Service\UpdateRunnerFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'update:plan', description: 'Compute the update plan without executing anything.')]
final class UpdatePlanCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected UpdateRunnerFactory $runnerFactory;

    protected function configure(): void
    {
        $this->addOption('connection', 'c', InputOption::VALUE_REQUIRED, 'Connection name for the journal', 'default');
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print the plan as one JSON envelope (see UpdateMachineReport)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $connection = (string) ($input->getOption('connection') ?: 'default');

        try {
            $plan = $this->runnerFactory->create($connection)->plan();
        } catch (UpdateException $e) {
            if ($input->getOption('json') === true) {
                $output->writeln(UpdateMachineReport::failure('update:plan', $e->getMessage()), OutputInterface::OUTPUT_RAW);
                return Command::FAILURE;
            }
            $io->error($e->getMessage());
            return Command::FAILURE;
        } catch (\Throwable $e) {
            // A refused database connection is not an UpdateException; a JSON caller still gets its envelope.
            if ($input->getOption('json') !== true) {
                throw $e;
            }
            $output->writeln(UpdateMachineReport::failure('update:plan', $e->getMessage()), OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        }

        if ($input->getOption('json') === true) {
            $report = UpdateMachineReport::plan($plan);
            $output->writeln(UpdateMachineReport::encode('update:plan', $report['outcome'], $report['data']), OutputInterface::OUTPUT_RAW);
            return Command::SUCCESS;
        }

        $this->render($io, $plan);

        return Command::SUCCESS;
    }

    private function render(SymfonyStyle $io, Plan $plan): void
    {
        $io->title('Semitexa Update Plan');

        if ($plan->isEmpty()) {
            $io->success('Nothing to update. All discovered patches are applied.');
            $io->writeln(sprintf('Applied: %d patch(es).', $plan->appliedCount()));
            return;
        }

        foreach (UpdatePhase::order() as $phase) {
            $pending = $plan->pendingByPhase[$phase->value] ?? [];
            if ($pending === []) {
                continue;
            }
            $io->section(sprintf('%s  (pending: %d)', strtoupper($phase->value), count($pending)));
            $io->listing(array_map(
                static fn (DiscoveredPatch $p): string => self::describe($p),
                $pending,
            ));
        }

        $io->writeln(sprintf(
            'Summary: %d pending, %d already applied.',
            $plan->pendingCount(),
            $plan->appliedCount(),
        ));
    }

    private static function describe(DiscoveredPatch $patch): string
    {
        $line = $patch->identity;
        if ($patch->description !== null && $patch->description !== '') {
            $line .= ' — ' . $patch->description;
        }
        return $line;
    }
}
