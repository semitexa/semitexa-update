<?php

declare(strict_types=1);

namespace Semitexa\Update\Application\Console\Command;

use JsonException;
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Update\Application\Service\Composer\InstalledReleaseSetRecorder;
use Semitexa\Update\Application\Service\MachineReport\UpdateMachineReport;
use Semitexa\Update\Application\Service\Packaging\Releases\Service\FrameworkDeploymentExecutor;
use Semitexa\Update\Application\Service\Packaging\Releases\Support\DeploymentLogWriter;
use Semitexa\Update\Application\Service\Packaging\Releases\Support\ProjectDeploymentConfigLoader;
use Semitexa\Update\Application\Service\UpdateRunnerFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Back to the release the last automatic deploy replaced. The systemd wrapper
 * runs it when the health check after its restart fails: a broken release
 * used to stay live, the next tick finding nothing newer to deploy.
 */
#[AsCommand(name: 'update:packages:rollback', description: 'Put back the composer state the last automatic deployment replaced')]
final class UpdatePackagesRollbackCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected UpdateRunnerFactory $runnerFactory;

    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print one JSON envelope (see UpdateMachineReport); the exit code tells rolled back (4), '
            . 'rolled back with data patches it did not undo (5), nothing to roll back (3) and failed (1) apart');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $projectRoot = $this->getProjectRoot();
        $result = (new FrameworkDeploymentExecutor(new DeploymentLogWriter()))->rollbackLastDeploy(
            $projectRoot,
            (new ProjectDeploymentConfigLoader())->load()->restartCommand,
        );
        if ($result['status'] === 'rolled_back') {
            // The footer named the release backed out.
            try {
                $result['release_set'] = (new InstalledReleaseSetRecorder())->record($projectRoot);
            } catch (\Throwable) {
                $result['release_set'] = false;
            }
        }
        $code = $result['status'] === 'failed' ? Command::FAILURE : Command::SUCCESS;
        $notUndone = $result['status'] === 'rolled_back' ? $this->patchesNotUndone($result['deployed_at'] ?? null) : null;

        if ($input->getOption('json')) {
            $report = UpdateMachineReport::rollback($result, $notUndone);
            try {
                $output->writeln(UpdateMachineReport::encode('update:packages:rollback', $report['outcome'], $report['data']), OutputInterface::OUTPUT_RAW);
            } catch (JsonException $e) {
                $output->writeln('<error>Failed to encode the result as JSON: ' . $e->getMessage() . '</error>');

                return Command::FAILURE;
            }

            return UpdateMachineReport::exitCode($report['outcome']);
        }

        $io = new SymfonyStyle($input, $output);
        $io->definitionList(
            ['Status' => (string) $result['status']],
            ['Reason' => (string) $result['reason']],
        );
        if ($result['restart_required'] === true) {
            $io->note('Restart the stack (bin/semitexa server:restart) so every container runs the restored release.');
        }
        if (is_string($notUndone)) {
            $io->warning('Could not tell which data patches ran after the deploy: ' . $notUndone);
        } elseif ($notUndone !== null && $notUndone !== []) {
            $io->warning('Not undone: these data patches ran after the deploy, and a rollback does not reverse data.');
            $io->listing(array_map(
                static fn (array $p): string => sprintf('%s (%s, %s)', $p['identity'], $p['phase'], match ($p['reversible']) {
                    true => 'reversible',
                    false => 'no reverse',
                    null => 'no longer in the code',
                }),
                $notUndone,
            ));
        }

        return $code;
    }

    /**
     * The data patches applied since the deploy that was backed out, or why
     * they cannot be told.
     *
     * @return list<array{identity: string, phase: string, completed_at: ?string, reversible: ?bool}>|string
     */
    private function patchesNotUndone(mixed $deployedAt): array|string
    {
        if (!is_string($deployedAt) || $deployedAt === '') {
            return 'the deploy recorded no time, so the patches applied since it cannot be told.';
        }
        try {
            return UpdateMachineReport::patchesAppliedSince($this->runnerFactory->create()->plan(), $deployedAt);
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage() . ', so the patches applied since it cannot be told.';
        } catch (\Throwable $e) {
            return 'the patch journal could not be read: ' . $e->getMessage();
        }
    }
}
