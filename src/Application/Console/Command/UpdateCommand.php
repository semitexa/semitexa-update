<?php

declare(strict_types=1);

namespace Semitexa\Update\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Update\Discovery\DiscoveredPatch;
use Semitexa\Update\Domain\Enum\ComposerUpdateOutcome;
use Semitexa\Update\Domain\Enum\PackageDriftStatus;
use Semitexa\Update\Domain\Enum\UpdatePhase;
use Semitexa\Update\Application\Service\RequiredSettings\RequiredSettingsStageRenderer;
use Semitexa\Update\Domain\Model\Composer\ComposerUpdatePlan;
use Semitexa\Update\Domain\Model\Composer\ComposerUpdateResult;
use Semitexa\Update\Domain\Model\Composer\NewSkeletonPackage;
use Semitexa\Update\Domain\Model\Advisory\UpdateAdvisory;
use Semitexa\Update\Domain\Model\PackageDrift\PackageDriftReport;
use Semitexa\Update\Exception\UpdateException;
use Semitexa\Update\Domain\Model\OrchestratorPlanReport;
use Semitexa\Update\Domain\Model\OrchestratorStage;
use Semitexa\Update\Application\Service\Composer\InstalledReleaseSetReporter;
use Semitexa\Update\Application\Service\Composer\SkeletonRequireDiff;
use Semitexa\Update\Application\Service\MachineReport\ApplyTrace;
use Semitexa\Update\Application\Service\MachineReport\UpdateMachineReport;
use Semitexa\Update\Application\Service\Scaffold\ScaffoldStageRenderer;
use Semitexa\Update\Application\Service\UpdateContinuation;
use Semitexa\Update\Application\Service\UpdateRunnerFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs the full update lifecycle: Pre patches → ORM schema sync → Apply patches → Post patches.
 *
 * The ORM schema-sync step is delegated to OrmMigrationGateway; this command never
 * issues DDL itself. If ORM is the only owner of schema migrations, this command is
 * the only operator-facing entry point that asks ORM to do its job.
 */
#[AsCommand(name: 'update', description: 'Run the full update sweep: data patches + ORM schema sync.')]
final class UpdateCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected UpdateRunnerFactory $runnerFactory;

    protected function configure(): void
    {
        $this
            ->addOption('connection', 'c', InputOption::VALUE_REQUIRED, 'Connection name for the journal', 'default')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Compute and print the plan without executing.')
            ->addOption('allow-destructive', null, InputOption::VALUE_NONE, 'Permit destructive ORM operations (DROP / type narrow).')
            ->addOption(
                'write-scaffold-candidates',
                null,
                InputOption::VALUE_NONE,
                'For locally modified scaffold-managed files, write candidate .new files next to them. '
                . 'Off by default to avoid recreating files the operator has already reviewed and removed.',
            )
            ->addOption(
                'no-composer',
                null,
                InputOption::VALUE_NONE,
                'Skip the Composer-update phase. Expert escape hatch — leaves vendor at its current state. '
                . 'The default is Composer-first.',
            )
            ->addOption(
                'no-scaffold',
                null,
                InputOption::VALUE_NONE,
                'Skip the scaffold-sync phase: no scaffold-managed file is written (and the scaffold '
                . 'manifest is not read). The Composer phase can still rewrite composer.json and '
                . 'composer.lock: add --no-composer for a database-only run, such as seeding the E2E '
                . 'phase\'s own database, where only the patch and ORM stages run.',
            )
            ->addOption(
                'composer-only',
                null,
                InputOption::VALUE_NONE,
                'Run only the Composer-update phase and stop. Also acts as an explicit "force composer" '
                . 'override: even when no pin needs bumping and composer.lock/vendor are coherent — when '
                . 'the default would skip the composer invocation — this flag forces it to run anyway.',
            )
            ->addOption(
                'allow-partial-composer-update',
                null,
                InputOption::VALUE_NONE,
                'Permit the Composer phase to proceed even when upstream metadata cannot be resolved '
                . 'for some exact-pinned semitexa/* packages. Without this flag, an unresolved package '
                . 'is a blocking failure — scaffold-sync and DB-affecting stages will not run. The '
                . 'phase output is labelled DEGRADED when this flag takes effect.',
            )
            ->addOption(
                'json',
                null,
                InputOption::VALUE_NONE,
                'Print one JSON envelope instead of the report (see UpdateMachineReport); the exit code '
                . 'tells done (0), failed (1), invalid options (2) and nothing to do (3) apart.',
            );
    }

    /**
     * The skeleton packages this project lacks: Packagist's answer. A seam for
     * tests, which must not ask Packagist.
     *
     * @var \Closure(): (list<NewSkeletonPackage>|null)
     */
    private \Closure $missingSkeletonPackages;

    public function __construct()
    {
        parent::__construct();
        // Tight 3s timeout: this section is advisory and must not make the
        // interactive update noticeably slower on bad connectivity.
        $this->missingSkeletonPackages = fn (): ?array => new SkeletonRequireDiff(timeoutSeconds: 3)->missingPackages($this->getProjectRoot());
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('json') !== true) {
            return $this->update($input, new SymfonyStyle($input, $output), new ApplyTrace(), json: false);
        }

        // The report goes into a buffer nobody reads: stdout holds the envelope alone.
        $trace = new ApplyTrace();
        try {
            $code = $this->update($input, new SymfonyStyle($input, new BufferedOutput()), $trace, json: true);
        } catch (\Throwable $e) {
            $output->writeln(UpdateMachineReport::failure('update', $e->getMessage(), UpdateMachineReport::parentStages()), OutputInterface::OUTPUT_RAW);
            return UpdateMachineReport::exitCode('failed');
        }
        // The fresh process on the new code printed its own envelope.
        if ($trace->continued) {
            return $code;
        }
        if ($code === Command::INVALID) {
            $output->writeln(UpdateMachineReport::encode('update', 'invalid', ['error' => (string) $trace->error]), OutputInterface::OUTPUT_RAW);
            return UpdateMachineReport::exitCode('invalid');
        }
        if ($trace->stages === null) {
            // The parent run of an upgraded updater did run: its stages stay in the answer.
            $output->writeln(UpdateMachineReport::failure('update', $trace->error ?? 'The update stopped before any stage ran.', UpdateMachineReport::parentStages()), OutputInterface::OUTPUT_RAW);
            return UpdateMachineReport::exitCode('failed');
        }

        $report = UpdateMachineReport::apply($trace->stages, $trace->dryRun, $trace->pendingPatches, UpdateMachineReport::parentStages());
        $outcome = $report['outcome'];
        $data = $report['data'];
        // Every stage can pass and the run still stop short: the updater moved and could not continue.
        if ($code !== Command::SUCCESS) {
            $outcome = 'failed';
        }
        if ($trace->error !== null) {
            $data['error'] = $trace->error;
        }
        $output->writeln(UpdateMachineReport::encode('update', $outcome, $data), OutputInterface::OUTPUT_RAW);

        return UpdateMachineReport::exitCode($outcome);
    }

    private function update(InputInterface $input, SymfonyStyle $io, ApplyTrace $trace, bool $json): int
    {
        $connection = (string) ($input->getOption('connection') ?: 'default');
        $dryRun = (bool) $input->getOption('dry-run');
        $allowDestructive = (bool) $input->getOption('allow-destructive');
        $writeCandidates = (bool) $input->getOption('write-scaffold-candidates');
        $skipComposer = (bool) $input->getOption('no-composer');
        $composerOnly = (bool) $input->getOption('composer-only');
        $allowPartialComposer = (bool) $input->getOption('allow-partial-composer-update');
        $skipScaffold = (bool) $input->getOption('no-scaffold');
        if ($skipComposer && $composerOnly) {
            $trace->error = '--no-composer and --composer-only exclude each other: one skips composer, the other runs nothing but composer.';
            $io->error($trace->error);
            return Command::INVALID;
        }

        try {
            $orchestrator = $this->runnerFactory->orchestrator($connection);
            $planReport = $orchestrator->plan($writeCandidates, $skipScaffold, $skipComposer);
        } catch (UpdateException $e) {
            $trace->error = $e->getMessage();
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $this->renderPlan($io, $planReport, $skipComposer);

        if ($dryRun) {
            try {
                $stages = $orchestrator->run(
                    allowDestructive: $allowDestructive,
                    dryRun: true,
                    writeCandidates: $writeCandidates,
                    skipComposer: $skipComposer,
                    composerOnly: $composerOnly,
                    skipScaffold: $skipScaffold,
                    allowPartialComposer: $allowPartialComposer,
                );
            } catch (UpdateException $e) {
                $trace->error = $e->getMessage();
                $io->error($e->getMessage());
                return Command::FAILURE;
            }
            $trace->stages = $stages;
            $trace->dryRun = true;
            $trace->pendingPatches = $planReport->patchPlan->pendingCount();
            $this->renderStages($io, $stages);
            $io->note('Dry-run: no patches and no DDL were executed.');

            // A dry run is a check: CI and scripts read its exit code. A stage
            // it found would fail — an unresolvable package set, a blocked
            // upstream — used to be rendered and then answered with 0.
            foreach ($stages as $stage) {
                if (!$stage->isSuccess()) {
                    $io->error(sprintf('Dry-run: stage "%s" would fail.', $stage->name));
                    return Command::FAILURE;
                }
            }
            if (!$skipComposer && !$json) {
                $this->renderSkeletonRequireDiff($io);
            }
            return Command::SUCCESS;
        }

        try {
            $stages = $orchestrator->run(
                allowDestructive: $allowDestructive,
                dryRun: false,
                writeCandidates: $writeCandidates,
                skipComposer: $skipComposer,
                composerOnly: $composerOnly,
                skipScaffold: $skipScaffold,
                allowPartialComposer: $allowPartialComposer,
            );
        } catch (UpdateException $e) {
            $trace->error = $e->getMessage();
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $trace->stages = $stages;
        $this->renderStages($io, $stages);
        InstalledReleaseSetReporter::record($io, $this->getProjectRoot(), quiet: $skipComposer);

        foreach ($stages as $stage) {
            if (!$stage->isSuccess()) {
                $io->error(sprintf('Update aborted at stage "%s".', $stage->name));
                return Command::FAILURE;
            }
        }

        // The orchestrator stops right after composer when any semitexa/*
        // package moved: the rest of the stages must not run on the classes
        // this process loaded before composer. "Update completed." at this
        // point was untrue — scaffold, schema and patches had not started.
        if (!$composerOnly && $this->codeMoved($stages)) {
            $continuation = new UpdateContinuation();
            if (!$continuation->isPossible()) {
                $trace->error = 'semitexa/* packages moved, and the remaining stages have not run yet. '
                    . 'Rerun `bin/semitexa update` to finish.';
                $io->warning($trace->error);
                return Command::FAILURE;
            }
            $io->note('semitexa/* packages moved. Continuing in a fresh process, on the new code.');
            // Under --json the fresh process prints the one envelope, this run's stages first.
            $recaps = $json ? [UpdateMachineReport::PARENT_STAGES_ENV => json_encode(array_map(static fn (OrchestratorStage $s): array => $s->summarize(), $stages), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)] : [];
            $code = $continuation->run($recaps);
            if ($code === null) {
                $io->warning($trace->error = 'semitexa/* packages moved, and a fresh process to run the remaining stages could not be started. '
                    . 'Rerun `bin/semitexa update` to finish.');
                return Command::FAILURE;
            }
            $trace->continued = true;

            return $code;
        }

        // Under --no-composer the run says what it did and nothing more. Its
        // output is read inside other runs (test:run seeds the E2E database
        // with it), where "Update completed. Installed release: ..." after a
        // composer plan read as the framework having been updated
        // (tk-e2e-seeding-reads-like-a-framework-update).
        if ($skipComposer) {
            $io->success(($skipScaffold ? 'Schema and data patches applied.' : 'Scaffold, schema and data patches applied.')
                . ' Composer was not run (--no-composer): no package was updated.');
            return Command::SUCCESS;
        }

        $io->success('Update completed.');
        if (!$json) {
            $this->renderSkeletonRequireDiff($io);
        }
        return Command::SUCCESS;
    }

    /**
     * @param list<OrchestratorStage> $stages
     */
    private function codeMoved(array $stages): bool
    {
        // The run stopped at composer: nothing after it but the journal note.
        $moved = false;
        foreach ($stages as $stage) {
            if ($stage->composerResult !== null) {
                $moved = in_array($stage->composerResult->outcome, [ComposerUpdateOutcome::UpdaterChanged, ComposerUpdateOutcome::Updated], true);
            } elseif ($moved && $stage->name !== 'run-journal') {
                return false;
            }
        }

        return $moved;
    }

    private function renderPlan(SymfonyStyle $io, OrchestratorPlanReport $planReport, bool $skipComposer = false): void
    {
        $io->title($skipComposer ? 'Semitexa Update Plan (--no-composer: no package is updated)' : 'Semitexa Update Plan');

        if ($planReport->composerPlan !== null) {
            $this->renderComposerPlan($io, $planReport->composerPlan);
        }

        if ($planReport->advisories !== []) {
            $this->renderAdvisories($io, $planReport->advisories);
        }

        if ($planReport->packageDrift !== null) {
            $this->renderPackageDrift($io, $planReport->packageDrift);
        }


        if ($planReport->scaffoldPlan !== null) {
            ScaffoldStageRenderer::plan($io, $planReport->scaffoldPlan);
        }

        $io->section('ORM schema');
        $io->writeln('  ' . $planReport->schemaStatus->summary);
        if (!$planReport->schemaStatus->inSync) {
            $io->writeln(sprintf(
                '  Pending: %d operation(s)%s.',
                $planReport->schemaStatus->pendingOperations,
                $planReport->schemaStatus->destructiveOperations > 0
                    ? sprintf(' (%d destructive)', $planReport->schemaStatus->destructiveOperations)
                    : '',
            ));
        }

        foreach (UpdatePhase::order() as $phase) {
            $pending = $planReport->patchPlan->pendingByPhase[$phase->value] ?? [];
            if ($pending === []) {
                continue;
            }
            $io->section(sprintf('Patches: %s (pending: %d)', strtoupper($phase->value), count($pending)));
            $io->listing(array_map(
                static fn (DiscoveredPatch $p): string =>
                    $p->identity . ($p->description !== null && $p->description !== '' ? ' — ' . $p->description : ''),
                $pending,
            ));
        }

        $io->writeln(sprintf(
            'Summary: %d patches pending, %d already applied.',
            $planReport->patchPlan->pendingCount(),
            $planReport->patchPlan->appliedCount(),
        ));
    }

    /**
     * @param list<OrchestratorStage> $stages
     */
    private function renderStages(SymfonyStyle $io, array $stages): void
    {
        $io->newLine();
        $io->title('Stages');

        foreach ($stages as $stage) {
            $io->section($stage->name);
            if ($stage->preflightReport !== null) {
                foreach ($stage->preflightReport->checks as $check) {
                    $message = \Symfony\Component\Console\Formatter\OutputFormatter::escape($check->message);
                    $io->writeln($check->ok
                        ? sprintf('  [ok] %s — %s', $check->name, $message)
                        : sprintf('  <error>[fail] %s — %s</error>', $check->name, $message));
                }
                continue;
            }
            if ($stage->composerResult !== null) {
                $this->renderComposerStage($io, $stage->composerResult);
                continue;
            }
            if ($stage->scaffoldReport !== null) {
                ScaffoldStageRenderer::stage($io, $stage->scaffoldReport);
                continue;
            }
            if ($stage->syncResult !== null) {
                $io->writeln('  ' . $stage->syncResult->summary);
                continue;
            }
            $report = $stage->report;
            if ($report === null) {
                RequiredSettingsStageRenderer::render($io, $stage->requiredSettings);
                if ($stage->message !== null) {
                    $escaped = \Symfony\Component\Console\Formatter\OutputFormatter::escape($stage->message);
                    $io->writeln(
                        str_starts_with($stage->message, 'WARNING')
                            ? '  <comment>' . $escaped . '</comment>'
                            : '  ' . $escaped,
                    );
                }
                continue;
            }

            $io->writeln(sprintf(
                '  applied: %d  ·  skipped: %d  ·  duration: %dms',
                count($report->applied),
                count($report->skipped),
                $report->durationMs,
            ));

            foreach ($report->skipped as $skipped) {
                $io->writeln('    skipped ' . $skipped->identity . ':');
                foreach ($skipped->reasons as $reason) {
                    $io->writeln('      · ' . $reason);
                }
            }

            if (!$report->isSuccess()) {
                $io->writeln(sprintf(
                    '    <error>FAILED at %s: %s</error>',
                    (string) $report->failedIdentity,
                    (string) $report->failedError,
                ));
            }
        }
    }

    private function renderComposerPlan(SymfonyStyle $io, ComposerUpdatePlan $plan): void
    {
        $io->section('Composer package update');

        if (!$plan->inContainer) {
            $io->writeln('  <error>Composer phase cannot run: ' . $plan->containerError . '</error>');
            return;
        }

        $io->writeln('  Command: ' . $plan->composerCommand);
        $io->writeln(match (true) {
            $plan->releaseSetUnreachable => '  <error>Release set: semitexa/ultimate could not be reached — this blocks the update.</error>',
            $plan->releaseSetVersion !== null => '  Release set: semitexa/ultimate ' . $plan->releaseSetVersion,
            default => '  <comment>Release set: semitexa/ultimate has no stable release — each pin targets its own latest.</comment>',
        });

        $bumps = $plan->entriesToBump();
        if ($bumps === []) {
            $io->writeln('  No release-pinned semitexa/* package needs a pin bump.');
        } else {
            $io->writeln(sprintf('  %d pin(s) will be bumped before composer runs:', count($bumps)));
            foreach ($bumps as $entry) {
                $io->writeln(sprintf(
                    '    %s  %s → %s',
                    $entry->name,
                    $entry->declared ?? '(none)',
                    (string) $entry->targetVersion,
                ));
            }
        }

        $skipped = $plan->skippedEntries();
        if ($skipped !== []) {
            $io->writeln(sprintf('  %d package(s) intentionally left alone:', count($skipped)));
            foreach ($skipped as $entry) {
                $io->writeln(sprintf('    %s  (%s) — %s', $entry->name, $entry->pinKind, $entry->skipReason));
            }
        }

        $unresolved = $plan->unresolvedEntries();
        if ($unresolved !== []) {
            $io->writeln(sprintf(
                '  <error>%d exact-pinned package(s) could NOT be resolved upstream:</error>',
                count($unresolved),
            ));
            foreach ($unresolved as $entry) {
                $io->writeln(sprintf(
                    '    %s  (declared %s) — Packagist could not be reached',
                    $entry->name,
                    (string) $entry->declared,
                ));
            }
            $io->writeln(
                '  <error>By default this blocks the update. Retry with network access, or pass '
                . '--allow-partial-composer-update to proceed in DEGRADED mode with only the '
                . 'packages that could be resolved.</error>',
            );
        }
    }

    private function renderComposerStage(SymfonyStyle $io, ComposerUpdateResult $result): void
    {
        $io->writeln(sprintf('  outcome: %s', $result->outcome->value));
        $io->writeln('  ' . $result->message);

        if ($result->bumpedPackages !== []) {
            $io->writeln(sprintf('  bumped %d pin(s):', count($result->bumpedPackages)));
            foreach ($result->bumpedPackages as $name => $change) {
                $io->writeln(sprintf('    %s  %s → %s', $name, $change['from'] ?? '(none)', $change['to'] ?? '(removed)'));
            }
        }

        if ($result->outcome === ComposerUpdateOutcome::UpdaterChanged) {
            $io->writeln(sprintf(
                '  <comment>semitexa/update upgraded %s → %s. The remaining stages run next, on the new code.</comment>',
                (string) $result->installedBefore,
                (string) $result->installedAfter,
            ));
        }

        if ($result->outcome === ComposerUpdateOutcome::Failed && $result->composerOutput !== '') {
            $io->writeln('  composer output:');
            foreach (explode("\n", $result->composerOutput) as $line) {
                $io->writeln('    ' . $line);
            }
        }
    }

    /**
     * Advisory only: packages the current ultimate skeleton requires that this
     * project never declared (projects born from an older skeleton do not gain
     * new root requires on composer update). Degrades silently when Packagist
     * is unreachable — this must never block or fail an update run.
     *
     * Rendered once, by the process that finishes the run, after its stages.
     * Rendered with the plan, before composer, it proposed a package the run
     * was about to install as a dependency (semitexa/installer with
     * semitexa/update, 20.11), and a run that continues in a fresh process
     * printed it twice.
     */
    /**
     * One shell word, whatever the constraint holds ('^2.1 || ^3', '>=1 <2', a glob '2.*', a '~',
     * zsh's '^'): as written when plain, quoted otherwise (review, update#142).
     */
    private static function shellWord(string $argument): string
    {
        return preg_match('#\A[A-Za-z0-9._/:@-]+\z#', $argument) === 1 ? $argument : escapeshellarg($argument);
    }

    private function renderSkeletonRequireDiff(SymfonyStyle $io): void
    {
        try {
            $missing = ($this->missingSkeletonPackages)();
        } catch (\Throwable) {
            return;
        }

        if ($missing === null || $missing === []) {
            return;
        }
        $tools = array_values(array_filter($missing, static fn (NewSkeletonPackage $p): bool => $p->dev));
        $missing = array_values(array_filter($missing, static fn (NewSkeletonPackage $p): bool => !$p->dev));
        if ($tools !== []) {
            // update changes no require-dev: a project made before the skeleton gained a dev tool
            // is told on each run, here, with the line that adds it (id-update-offers-missing-dev-tools).
            $io->section('Dev tools the skeleton ships that this project lacks (advisory, read-only)');
            // Names, versions and descriptions come from published metadata: printed as text, so a
            // '<fg=...>' in them cannot make the formatter throw after the update ran (review, update#142).
            foreach ($tools as $tool) {
                $io->writeln(sprintf('  <comment>%s</comment>', OutputFormatter::escape($tool->name)));
                $io->writeln('    add with:  composer require --dev ' . OutputFormatter::escape(self::shellWord($tool->name . ':' . $tool->pinnedVersion)));
            }
            $io->writeln('  <comment>Without them their checks cannot run (bin/semitexa ai:verify skips phpstan); composer.json is not changed.</comment>');
        }
        if ($missing === []) {
            return;
        }

        $io->section('New skeleton packages available (advisory, read-only)');
        foreach ($missing as $package) {
            $io->writeln(sprintf(
                '  <comment>%s</comment> %s',
                OutputFormatter::escape($package->name),
                $package->description !== '' ? '— ' . OutputFormatter::escape($package->description) : '',
            ));
            $io->writeln('    add with:  composer require ' . OutputFormatter::escape(self::shellWord($package->name . ':' . $package->pinnedVersion)));
        }
        $io->writeln(sprintf('  <comment>The current %s skeleton ships these; nothing is installed automatically.</comment>', SkeletonRequireDiff::skeletonOf($this->getProjectRoot())));
    }

    /**
     * What other packages want the operator to know, right after the update
     * changed things underneath them.
     *
     * Rendered before the composer drift because it is about THIS install's
     * content rather than its dependency graph, and because the thing it exists
     * to catch — a prompt override left frozen on a rewritten prompt — is only
     * interesting at this moment.
     *
     * @param list<UpdateAdvisory> $advisories
     */
    private function renderAdvisories(SymfonyStyle $io, array $advisories): void
    {
        $io->section('Package advisories (read-only)');

        foreach ($advisories as $advisory) {
            $io->writeln($advisory->actionable
                ? sprintf('  <comment>%s</comment>', $advisory->title)
                : sprintf('  %s', $advisory->title));

            foreach ($advisory->lines as $line) {
                $io->writeln('    ' . $line);
            }
        }
    }

    private function renderPackageDrift(SymfonyStyle $io, PackageDriftReport $drift): void
    {
        $io->section('Composer package drift (read-only)');

        // Several release dates is the normal shape of an up-to-date project:
        // a release cut tags only the packages that changed. It is shown, not
        // flagged — the composer plan below says whether anything is behind.
        if (!$drift->releaseSetCoherent) {
            $io->writeln(sprintf(
                '  semitexa/* set spans %d release dates: %s',
                count($drift->mixedReleaseDates),
                implode(', ', $drift->mixedReleaseDates),
            ));
        }

        $actionable = $drift->actionableEntries();
        if ($actionable === []) {
            $io->writeln('  All inspected packages are clean.');
            return;
        }

        foreach ($actionable as $entry) {
            $tag = match ($entry->status) {
                PackageDriftStatus::MissingFromLock,
                PackageDriftStatus::MissingFromVendor => 'comment',
                default => 'comment',
            };
            $io->writeln(sprintf(
                '  <%1$s>%2$s</%1$s>',
                $tag,
                $entry->name,
            ));
            $io->writeln(sprintf(
                '    declared:  %s',
                $entry->declared ?? '(none)',
            ));
            $io->writeln(sprintf(
                '    locked:    %s',
                $entry->locked ?? '(none)',
            ));
            $io->writeln(sprintf(
                '    installed: %s',
                $entry->installed ?? '(none)',
            ));
            $io->writeln('    status:    ' . $entry->status->value);
            $io->writeln('    action:    ' . $entry->actionHint);
        }

        $io->writeln('  <comment>Composer is not invoked by `bin/semitexa update`; run the suggested commands yourself.</comment>');
    }
}
