<?php

declare(strict_types=1);

namespace Semitexa\Update\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Update\Application\Service\Packaging\Releases\Support\InstalledSemitexaPackageReader;
use Semitexa\Update\Domain\Enum\PatchStatus;
use Semitexa\Update\Domain\Enum\UpdatePhase;
use Semitexa\Update\Exception\UpdateException;
use Semitexa\Update\Application\Service\MachineReport\UpdateMachineReport;
use Semitexa\Update\Application\Service\Packaging\Releases\Support\ProjectDeploymentConfigLoader;
use Semitexa\Update\Application\Service\Packaging\Releases\Service\FrameworkDeploymentPlanner;
use Semitexa\Update\Application\Service\UpdateRunnerFactory;
use Semitexa\Update\Domain\Model\DeploymentPlan;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'update:status', description: 'Show current update status (applied / pending / failed counts).')]
final class UpdateStatusCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected UpdateRunnerFactory $runnerFactory;

    protected function configure(): void
    {
        $this->addOption('connection', 'c', InputOption::VALUE_REQUIRED, 'Connection name for the journal', 'default');
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print the status as one JSON envelope (see UpdateMachineReport)');
        $this->addOption('check-available', null, InputOption::VALUE_NONE, 'With --json: also ask the release source for the newest release set (reaches the network)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $connection = (string) ($input->getOption('connection') ?: 'default');

        // One envelope whatever goes wrong: a refused connection, an unreadable
        // installed.json or a bad setting answers `failed`, never a stack trace.
        if ($input->getOption('json') === true) {
            try {
                return $this->answerJson($output, $connection, $input->getOption('check-available') === true);
            } catch (\Throwable $e) {
                $output->writeln(UpdateMachineReport::failure('update:status', $e->getMessage()), OutputInterface::OUTPUT_RAW);
                return Command::FAILURE;
            }
        }

        try {
            $plan = $this->runnerFactory->create($connection)->plan();
        } catch (UpdateException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $io->title('Semitexa Update Status');

        $this->renderOverview($io, $connection);

        $rows = [];
        foreach (UpdatePhase::order() as $phase) {
            $pending = $plan->pendingByPhase[$phase->value] ?? [];
            $applied = $plan->appliedByPhase[$phase->value] ?? [];
            $rows[] = [$phase->value, count($applied), count($pending)];
        }
        $io->table(['Phase', 'Applied', 'Pending'], $rows);

        $failed = [];
        $lastApplied = null;
        foreach ($plan->journalByIdentity as $entry) {
            if ($entry->status === PatchStatus::Failed) {
                $failed[] = $entry;
            }
            if ($entry->status === PatchStatus::Applied) {
                if ($lastApplied === null || $entry->completedAt > $lastApplied->completedAt) {
                    $lastApplied = $entry;
                }
            }
        }

        if ($lastApplied !== null) {
            $io->writeln(sprintf(
                'Last applied: %s at %s (%dms).',
                $lastApplied->identity(),
                (string) $lastApplied->completedAt,
                (int) $lastApplied->durationMs,
            ));
        } else {
            $io->writeln('No patches have been applied yet.');
        }

        if ($failed !== []) {
            $io->warning(sprintf('%d patch(es) in failed state — operator intervention required:', count($failed)));
            foreach ($failed as $entry) {
                $io->writeln(sprintf('  - %s : %s', $entry->identity(), (string) $entry->error));
            }
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * One-look context above the patch table: installed release set, updater
     * version, and the last recorded update run.
     */
    private function answerJson(OutputInterface $output, string $connection, bool $checkAvailable): int
    {
        $plan = $this->runnerFactory->create($connection)->plan();
        try {
            $recent = $this->runnerFactory->runJournal($connection)->findRecent(1);
            $lastRun = $recent[0] ?? null;
        } catch (\Throwable $e) {
            $lastRun = 'run journal unavailable: ' . $e->getMessage();
        }
        $report = UpdateMachineReport::status(
            $plan,
            UpdateRunnerFactory::installedUpdaterVersion(),
            (new InstalledSemitexaPackageReader())->read($this->getProjectRoot()),
            (new ProjectDeploymentConfigLoader())->load(),
            $lastRun,
            $checkAvailable ? $this->available() : null,
        );
        $output->writeln(UpdateMachineReport::encode('update:status', $report['outcome'], $report['data']), OutputInterface::OUTPUT_RAW);

        return $report['outcome'] === 'ok' ? Command::SUCCESS : Command::FAILURE;
    }

    /** What the release source offers, or why it could not be asked: the status still answers. */
    private function available(): DeploymentPlan|string
    {
        try {
            return (new FrameworkDeploymentPlanner())->plan($this->getProjectRoot());
        } catch (\Throwable $e) {
            return 'release source unavailable: ' . $e->getMessage();
        }
    }

    private function renderOverview(SymfonyStyle $io, string $connection): void
    {
        $updater = UpdateRunnerFactory::installedUpdaterVersion();
        $io->writeln('Updater:  semitexa/update ' . ($updater ?? '(dev workspace)'));

        $installed = (new InstalledSemitexaPackageReader())->read($this->getProjectRoot());
        if ($installed !== []) {
            $dates = array_values(array_unique(array_map(
                static fn (string $v): string => substr($v, 0, 10),
                $installed,
            )));
            sort($dates);
            $io->writeln(sprintf(
                'Packages: %d vendor-installed semitexa/* (release set %s)',
                count($installed),
                count($dates) === 1 ? $dates[0] : 'MIXED: ' . implode(', ', $dates),
            ));
        } else {
            $io->writeln('Packages: none vendor-installed (dev workspace uses path repositories).');
        }

        try {
            $recent = $this->runnerFactory->runJournal($connection)->findRecent(1);
        } catch (\Throwable $e) {
            $io->writeln(
                'Last run: <comment>run journal unavailable — '
                . \Symfony\Component\Console\Formatter\OutputFormatter::escape($e->getMessage())
                . '</comment>',
            );
            $io->newLine();
            return;
        }
        if ($recent !== []) {
            $run = $recent[0];
            $io->writeln(sprintf(
                'Last run: %s — %s%s by %s (%s)',
                substr($run->startedAt, 0, 19),
                $run->outcome->value,
                $run->failedStage !== null ? ' @ ' . $run->failedStage : '',
                $run->actor ?? '—',
                $run->kind,
            ));
        } else {
            $io->writeln('Last run: never recorded (run journal is empty).');
        }
        $io->newLine();
    }
}
