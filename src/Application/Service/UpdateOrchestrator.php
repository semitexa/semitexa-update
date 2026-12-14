<?php

declare(strict_types=1);

namespace Semitexa\Update\Application\Service;

use Semitexa\Update\Discovery\UpdateAdvisoryDiscovery;
use Semitexa\Update\Application\Service\Composer\ComposerUpdateRunner;
use Semitexa\Update\Application\Service\RequiredSettings\DoctorProbe;
use Semitexa\Update\Application\Service\Scaffold\ScaffoldFileClassifier;
use Semitexa\Update\Application\Service\Scaffold\ScaffoldManifestLoader;
use Semitexa\Update\Application\Service\Scaffold\ScaffoldSyncEngine;
use Semitexa\Update\Domain\Enum\ComposerUpdateOutcome;
use Semitexa\Update\Domain\Enum\RunOutcome;
use Semitexa\Update\Domain\Model\Composer\ComposerUpdatePlan;
use Semitexa\Update\Domain\Model\OrchestratorStage;
use Semitexa\Update\Domain\Model\OrchestratorPlanReport;
use Semitexa\Update\Domain\Enum\UpdatePhase;
use Semitexa\Update\Domain\Contract\OrmMigrationGatewayInterface;
use Semitexa\Update\Domain\Model\PackageDrift\PackageDriftReport;
use Semitexa\Update\Domain\Model\Scaffold\ScaffoldFileEntry;
use Semitexa\Update\Domain\Model\Scaffold\ScaffoldManifest;
use Semitexa\Update\Domain\Model\Scaffold\ScaffoldSource;
use Semitexa\Update\Domain\Model\Scaffold\ScaffoldSyncPlan;
use Semitexa\Update\Domain\Model\Plan;

/**
 * Top-level coordinator of the update lifecycle.
 *
 * Stage order:
 *
 *   preflight  →  composer-update  →  required-settings  →  scaffold-sync
 *              →  pre-patches  →  orm-sync  →  apply-patches  →  post-patches
 *
 * Stage semantics:
 *
 *  - package-drift is read-only. It surfaces composer.json/lock/installed.json
 *    drift across `semitexa/*` and is purely informational — Composer is never
 *    invoked. Drift never aborts the run.
 *  - required-settings asks the doctor of the code composer just installed, in
 *    a new process, which required settings this environment lacks. A failing
 *    check that names a setting (APP_SECRET) aborts the run before the
 *    scaffold or the database is touched; it runs under --no-composer too.
 *    Other failing checks, and a doctor that cannot be run, abort nothing.
 *  - scaffold-sync runs the manifest-driven classifier + engine from uw-2/uw-3.
 *    A scaffold integrity failure (manifest disagrees with the scaffold dir)
 *    aborts the run before any DB-affecting stage executes. A successful run
 *    may produce backups + .new files; locally modified files are never
 *    overwritten.
 *  - The remaining four stages keep their pre-existing semantics: abort-on-error
 *    for Pre, orm-sync, Apply; Post runs only after Apply succeeds.
 *
 * Collaborators driftInspector / scaffoldLoader / scaffoldClassifier /
 * scaffoldEngine / projectRoot may be null and scaffoldSources empty,
 * which preserves the pre-uw-4 behavior (no drift / scaffold stages).
 *
 * The scaffold comes from more than one source (semitexa/installer's files,
 * this package's agent docs). Each is classified against its own root; the plan
 * is one, and an integrity failure in any source stops every source.
 */
final class UpdateOrchestrator
{
    public function __construct(
        private readonly UpdateRunner $runner,
        private readonly OrmMigrationGatewayInterface $migrationGateway,
        private readonly string $connection,
        private readonly ?PackageDriftInspector $driftInspector = null,
        private readonly ?UpdateAdvisoryDiscovery $advisories = null,
        private readonly ?ScaffoldManifestLoader $scaffoldLoader = null,
        private readonly ?ScaffoldFileClassifier $scaffoldClassifier = null,
        private readonly ?ScaffoldSyncEngine $scaffoldEngine = null,
        private readonly ?string $projectRoot = null,
        /** @var list<ScaffoldSource> */
        private readonly array $scaffoldSources = [],
        private readonly ?ComposerUpdateRunner $composerRunner = null,
        private readonly ?RunJournalRepository $runJournal = null,
        private readonly ?string $actor = null,
        private readonly ?string $updaterVersion = null,
        private readonly ?UpdateLock $lock = null,
        private readonly ?PreflightChecker $preflight = null,
        private readonly ?HealthChecker $healthChecker = null,
        private readonly ?string $healthcheckUrl = null,
        private readonly ?DoctorProbe $requiredSettingsProbe = null,
    ) {
    }

    /**
     * Execute the sweep and record it in the run journal.
     *
     * Concurrency: mutating runs (not dry-run) take an exclusive flock-based
     * lock shared with the auto-deploy pipeline; a second concurrent run
     * fails fast with the holder's identity instead of racing on
     * composer.json / vendor / the journal.
     *
     * Journal semantics: mutating runs get one row — inserted as `running`
     * before the first stage, finalized after the last. Journal failures
     * never fail the update; they surface as a trailing `run-journal` stage
     * carrying a warning message so the operator still sees them.
     *
     * @return list<OrchestratorStage> in execution order
     */
    public function run(
        bool $allowDestructive = false,
        bool $dryRun = false,
        bool $writeCandidates = false,
        bool $skipComposer = false,
        bool $composerOnly = false,
        bool $allowPartialComposer = false,
        bool $skipScaffold = false,
    ): array {
        $lock = $dryRun ? null : $this->lock;
        if ($lock !== null && !$lock->acquire($this->actor ?? 'update')) {
            throw new \Semitexa\Update\Exception\UpdateException(sprintf(
                'Another update run is already in progress (%s). Wait for it to finish; '
                . 'a crashed run releases the lock automatically.',
                $lock->holderDescription(),
            ));
        }

        try {
            return $this->runLocked(
                $allowDestructive,
                $dryRun,
                $writeCandidates,
                $skipComposer,
                $composerOnly,
                $allowPartialComposer,
                $skipScaffold,
            );
        } finally {
            $lock?->release();
        }
    }

    /**
     * @return list<OrchestratorStage> in execution order
     */
    private function runLocked(
        bool $allowDestructive,
        bool $dryRun,
        bool $writeCandidates,
        bool $skipComposer,
        bool $composerOnly,
        bool $allowPartialComposer,
        bool $skipScaffold,
    ): array {
        $journal = $dryRun ? null : $this->runJournal;
        $runId = null;
        $journalNote = null;
        if ($journal !== null) {
            try {
                $runId = $journal->begin(RunJournalRepository::KIND_UPDATE, $this->actor, $this->updaterVersion);
            } catch (\Throwable $e) {
                $journalNote = 'WARNING: run journal unavailable, this run will not be recorded: ' . $e->getMessage();
            }
        }

        try {
            $stages = $this->executeStages(
                $allowDestructive,
                $dryRun,
                $writeCandidates,
                $skipComposer,
                $composerOnly,
                $allowPartialComposer,
                $skipScaffold,
            );
        } catch (\Throwable $e) {
            if ($journal !== null && $runId !== null) {
                try {
                    $journal->finish($runId, RunOutcome::Failed, 'exception', [], [], 0, $e->getMessage());
                } catch (\Throwable) {
                    // The original exception is what the operator must see.
                }
            }
            throw $e;
        }

        if ($journal !== null && $runId !== null) {
            try {
                $outcome = $this->finalizeRunRecord($journal, $runId, $stages, $composerOnly);
                $journalNote = sprintf('Recorded run %s (outcome: %s).', $runId, $outcome->value);
            } catch (\Throwable $e) {
                $journalNote = 'WARNING: run finished but could not be recorded in the run journal: ' . $e->getMessage();
            }
        }

        if ($journalNote !== null) {
            $stages[] = new OrchestratorStage('run-journal', null, null, message: $journalNote);
        }

        return $stages;
    }

    /**
     * @param list<OrchestratorStage> $stages
     */
    private function finalizeRunRecord(RunJournalRepository $journal, string $runId, array $stages, bool $composerOnly = false): RunOutcome
    {
        $failedStage = null;
        $error = null;
        $packageDeltas = [];
        $patchesApplied = 0;
        $updaterChanged = false;
        $stateChanged = false;

        foreach ($stages as $stage) {
            if (!$stage->isSuccess() && $failedStage === null) {
                $failedStage = $stage->name;
                $error = $this->stageError($stage);
            }
            if ($stage->composerResult !== null) {
                $packageDeltas = $stage->composerResult->bumpedPackages;
                // Stopped right after composer for a fresh process: not --composer-only, which stops there by request.
                $updaterChanged = $stage->composerResult->outcome === ComposerUpdateOutcome::UpdaterChanged
                    || ($stage->composerResult->outcome === ComposerUpdateOutcome::Updated && !$composerOnly && $stage === end($stages));
            }
            if ($stage->report !== null) {
                $patchesApplied += count($stage->report->applied);
            }
            if ($stage->syncResult !== null && $stage->syncResult->executedOperations > 0) {
                $stateChanged = true;
            }
            if ($stage->scaffoldReport !== null && ($stage->summarize()['applied_files'] ?? 0) > 0) {
                $stateChanged = true;
            }
        }

        $stateChanged = $stateChanged || $packageDeltas !== [] || $patchesApplied > 0;

        $outcome = match (true) {
            $failedStage !== null => RunOutcome::Failed,
            $updaterChanged       => RunOutcome::Aborted,
            $stateChanged         => RunOutcome::Success,
            default               => RunOutcome::Noop,
        };
        if ($outcome === RunOutcome::Aborted) {
            $error = 'semitexa/* packages moved mid-run; the remaining stages run on the new code, in a fresh process (or rerun `bin/semitexa update`).';
        }

        $journal->finish(
            $runId,
            $outcome,
            $failedStage,
            array_map(static fn (OrchestratorStage $s): array => $s->summarize(), $stages),
            $packageDeltas,
            $patchesApplied,
            $error,
        );

        return $outcome;
    }

    private function stageError(OrchestratorStage $stage): ?string
    {
        if ($stage->report !== null) {
            return $stage->report->failedError;
        }
        if ($stage->composerResult !== null) {
            return $stage->composerResult->message;
        }
        if ($stage->scaffoldReport !== null && $stage->scaffoldReport->integrityErrors !== []) {
            return implode('; ', $stage->scaffoldReport->integrityErrors);
        }
        if ($stage->requiredSettings !== null) {
            return $stage->requiredSettings->describe();
        }
        if ($stage->preflightReport !== null) {
            return implode('; ', array_map(
                static fn (\Semitexa\Update\Domain\Model\PreflightCheck $c): string => $c->name . ': ' . $c->message,
                $stage->preflightReport->failedChecks(),
            ));
        }
        return null;
    }

    /**
     * @return list<OrchestratorStage> in execution order
     */
    private function executeStages(
        bool $allowDestructive,
        bool $dryRun,
        bool $writeCandidates,
        bool $skipComposer,
        bool $composerOnly,
        bool $allowPartialComposer,
        bool $skipScaffold,
    ): array {
        $stages = [];

        // Preflight is read-only and runs first: a failed check must abort
        // before composer, scaffold, or the database are touched.
        if ($this->preflight !== null) {
            $preflightReport = $this->preflight->check();
            $stages[] = new OrchestratorStage('preflight', null, null, preflightReport: $preflightReport);
            if (!$preflightReport->isSuccess()) {
                return $stages;
            }
        }

        // Composer phase first: changes vendor/, which everything downstream
        // depends on. If it fails or upgrades semitexa/update itself we stop.
        // --composer-only also acts as an explicit "force composer to run"
        // override — the operator chose to spend a composer call here, so
        // the runner's "skip when no bumps + no drift" optimization yields
        // to that intent.
        $composerResult = $this->runComposerUpdate(
            $dryRun,
            $skipComposer,
            $allowPartialComposer,
            forceComposer: $composerOnly,
        );
        if ($composerResult !== null) {
            $stages[] = new OrchestratorStage('composer-update', null, null, null, $composerResult);
            if (!$composerResult->isSuccess()) {
                return $stages;
            }
            if ($composerResult->outcome === ComposerUpdateOutcome::UpdaterChanged || $composerResult->outcome === ComposerUpdateOutcome::Updated) {
                // A package moved: the classes this process already loaded are
                // the old release's. Run on them, orm-sync compared the schema
                // with the old resource models and added none of the new
                // columns (14.12: mail's claim_token), and the scaffold and
                // patches were the old release's too. Not only when
                // semitexa/update itself moved. The command continues in a
                // fresh process, on the new code.
                return $stages;
            }
            if ($composerOnly) {
                return $stages;
            }
        }

        // The code composer installed may need a setting this environment has
        // never had. Asked now, before the scaffold, the schema or a patch
        // moves, so a refusal leaves all three as they were. Under
        // --no-composer too: vendor/ can be ahead of .env without this run.
        if ($this->requiredSettingsProbe !== null && $this->projectRoot !== null) {
            $requiredSettings = $this->requiredSettingsProbe->probe($this->projectRoot);
            $stages[] = new OrchestratorStage('required-settings', null, null, requiredSettings: $requiredSettings);
            if (!$requiredSettings->isSuccess()) {
                return $stages;
            }
        }

        // --no-scaffold: the database stages alone, for a run that must not
        // touch the project's files — seeding a second database (the E2E
        // phase's) from the same checkout the developer works in.
        $scaffoldReport = $skipScaffold ? null : $this->runScaffoldSync($dryRun, $writeCandidates);
        if ($scaffoldReport !== null) {
            $stages[] = new OrchestratorStage('scaffold-sync', null, null, $scaffoldReport);
            if (!$scaffoldReport->isSuccess()) {
                return $stages;
            }
        }

        $plan = $this->runner->plan();

        $pre = $this->runner->runPhases($plan, [UpdatePhase::Pre]);
        $stages[] = new OrchestratorStage('pre-patches', $pre, null);
        if (!$pre->isSuccess()) {
            return $stages;
        }

        $sync = $this->migrationGateway->synchronize(
            connection: $this->connection,
            allowDestructive: $allowDestructive,
            dryRun: $dryRun,
        );
        $stages[] = new OrchestratorStage('orm-sync', null, $sync);

        if ($dryRun) {
            return $stages;
        }

        $plan = $this->runner->plan();
        $apply = $this->runner->runPhases($plan, [UpdatePhase::Apply]);
        $stages[] = new OrchestratorStage('apply-patches', $apply, null);
        if (!$apply->isSuccess()) {
            return $stages;
        }

        $post = $this->runner->runPhases($plan, [UpdatePhase::Post]);
        $stages[] = new OrchestratorStage('post-patches', $post, null);
        if (!$post->isSuccess()) {
            return $stages;
        }

        // Post-update smoke: when a health URL is configured the sweep only
        // counts as successful if the application actually answers.
        if ($this->healthChecker !== null && $this->healthcheckUrl !== null) {
            $check = $this->healthChecker->check($this->healthcheckUrl);
            $stages[] = new OrchestratorStage(
                'health-check',
                null,
                null,
                preflightReport: new \Semitexa\Update\Domain\Model\PreflightReport([$check]),
            );
        }

        return $stages;
    }

    /**
     * Read-only inspection of the current sweep state.
     */
    public function plan(bool $writeCandidates = false, bool $skipScaffold = false, bool $skipComposer = false): OrchestratorPlanReport
    {
        $patchPlan = $this->runner->plan();
        $schemaStatus = $this->migrationGateway->inspect($this->connection);

        return new OrchestratorPlanReport(
            patchPlan: $patchPlan,
            schemaStatus: $schemaStatus,
            packageDrift: $this->inspectPackageDrift(),
            // Not even read under --no-scaffold: a missing or broken manifest
            // must not stop a run that only touches the database.
            scaffoldPlan: $skipScaffold ? null : $this->planScaffoldSync($writeCandidates),
            // Not planned under --no-composer: a plan of what composer would
            // do ("Command: composer update ...") in a run that never calls it
            // read as packages being updated, and it asked Packagist to no purpose.
            composerPlan: $skipComposer ? null : $this->planComposerUpdate(),
            advisories: $this->advisories?->collect() ?? [],
        );
    }

    private function planComposerUpdate(): ?ComposerUpdatePlan
    {
        if ($this->composerRunner === null || $this->projectRoot === null) {
            return null;
        }
        return $this->composerRunner->plan($this->projectRoot);
    }

    private function runComposerUpdate(
        bool $dryRun,
        bool $skipComposer,
        bool $allowPartial = false,
        bool $forceComposer = false,
    ): ?\Semitexa\Update\Domain\Model\Composer\ComposerUpdateResult {
        if ($this->composerRunner === null || $this->projectRoot === null) {
            return null;
        }
        return $this->composerRunner->execute(
            $this->projectRoot,
            $dryRun,
            $skipComposer,
            $allowPartial,
            force: $forceComposer,
        );
    }

    private function inspectPackageDrift(): ?PackageDriftReport
    {
        if ($this->driftInspector === null || $this->projectRoot === null) {
            return null;
        }
        return $this->driftInspector->inspect($this->projectRoot);
    }

    private function planScaffoldSync(bool $writeCandidates = false): ?ScaffoldSyncPlan
    {
        return $this->planScaffoldSources($writeCandidates, new \DateTimeImmutable('now', new \DateTimeZone('UTC')))[0] ?? null;
    }

    /**
     * The plan across every source, and each source's own part to run with its root.
     *
     * A manifest that cannot be read is an integrity error, not an exception: the
     * command plans before it runs, and composer, the one way to a manifest this
     * update can read, runs before the scaffold stage (Fable's review of the step 2
     * plan, D3). A path two sources ship is the installer's when one of them is
     * the installer, every version the other shipped kept in its history, and an
     * integrity error otherwise. A path one source retires and another ships is
     * shipped: with packages of different releases the newer one ships it again.
     * A path two sources retire is removed once.
     *
     * @return array{ScaffoldSyncPlan, list<array{ScaffoldSource, ScaffoldSyncPlan}>}|null
     */
    private function planScaffoldSources(bool $writeCandidates, \DateTimeImmutable $now): ?array
    {
        $loader = $this->scaffoldLoader;
        $classifier = $this->scaffoldClassifier;
        $projectRoot = $this->projectRoot;
        if ($loader === null || $classifier === null || $projectRoot === null || !$this->scaffoldCollaboratorsConfigured()) {
            return null;
        }
        $errors = [];
        /** @var list<array{ScaffoldSource, ScaffoldManifest}> $loaded */
        $loaded = [];
        foreach ($this->scaffoldSources as $source) {
            try {
                $loaded[] = [$source, $loader->load($source->manifestPath)];
            } catch (\RuntimeException $e) {
                $errors[] = "The scaffold manifest of {$source->name} cannot be read: {$e->getMessage()}";
            }
        }
        /** @var array<string, string> $shippedBy */
        $shippedBy = [];
        /** @var array<string, array<string, true>> $yielded source => the paths it ships that the installer ships too */
        $yielded = [];
        /** @var array<string, list<string>> $retiredHashes path => every version a source retired it with, or shipped it at before yielding it */
        $retiredHashes = [];
        foreach ($loaded as [$source, $manifest]) {
            foreach ($manifest->paths() as $path) {
                $owner = $shippedBy[$path] ?? null;
                if ($owner === null) {
                    $shippedBy[$path] = $source->name;
                    continue;
                }
                // The installer wins a path the other source still ships: the
                // agent docs move to it, and a project can meet the installer
                // that ships them before the update that stops (step 7a).
                $winner = match (ScaffoldSource::INSTALLER) {
                    $owner => $owner,
                    $source->name => $source->name,
                    default => null,
                };
                if ($winner === null) {
                    $errors[] = "{$path} is shipped by both {$owner} and {$source->name}.";
                    continue;
                }
                $loser = $winner === $owner ? $source->name : $owner;
                $yielded[$loser][$path] = true;
                $shippedBy[$path] = $winner;
                // Every version the losing source shipped stays known, so an
                // untouched copy at one of them is replaced, not taken for an edit.
                foreach ($loaded as [$other, $otherManifest]) {
                    $entry = $other->name === $loser ? ($otherManifest->entries[$path] ?? null) : null;
                    if ($entry !== null) {
                        $retiredHashes[$path] = array_values(array_unique([...($retiredHashes[$path] ?? []), $entry->currentSha256, ...$entry->previousSha256]));
                    }
                }
            }
        }

        foreach ($loaded as [, $manifest]) {
            foreach ($manifest->retired as $path => $hashes) {
                $retiredHashes[$path] = array_values(array_unique([...($retiredHashes[$path] ?? []), ...$hashes]));
            }
        }
        /** @var array<string, string> $retiredBy path => the one source that plans its removal */
        $retiredBy = [];

        $parts = [];
        $planEntries = [];
        foreach ($loaded as [$source, $manifest]) {
            // A path two sources retire is planned once, by the first, with
            // every version either retired it with (Fable's review of step 7).
            $retired = [];
            foreach (array_diff_key($manifest->retired, $shippedBy) as $path => $hashes) {
                $retiredBy[$path] ??= $source->name;
                if ($retiredBy[$path] === $source->name) {
                    $retired[$path] = $retiredHashes[$path] ?? $hashes;
                }
            }
            // A path shipped again keeps the versions it was retired with, so an
            // untouched old copy is replaced, not taken for an edit: what the
            // builder does within one manifest (review, update#116).
            $fileEntries = array_diff_key($manifest->entries, $yielded[$source->name] ?? []);
            foreach (array_intersect_key($fileEntries, $retiredHashes) as $path => $entry) {
                $previous = array_values(array_unique([...$entry->previousSha256, ...array_diff($retiredHashes[$path], [$entry->currentSha256])]));
                if ($previous !== $entry->previousSha256) {
                    $fileEntries[$path] = new ScaffoldFileEntry(
                        path: $entry->path,
                        currentSha256: $entry->currentSha256,
                        previousSha256: $previous,
                        category: $entry->category,
                        critical: $entry->critical,
                        autoUpdate: $entry->autoUpdate,
                        preserveExecutable: $entry->preserveExecutable,
                        notes: $entry->notes,
                    );
                }
            }
            if ($retired !== $manifest->retired || $fileEntries !== $manifest->entries) {
                $manifest = new ScaffoldManifest($manifest->schemaVersion, $manifest->generatedAt, $fileEntries, $retired);
            }
            $part = $classifier->plan(
                projectRoot: $projectRoot,
                scaffoldRoot: $source->root,
                manifest: $manifest,
                now: $now,
                writeCandidates: $writeCandidates,
            );
            $parts[] = [$source, $part];
            array_push($planEntries, ...$part->entries);
            array_push($errors, ...$part->integrityErrors);
        }

        return [new ScaffoldSyncPlan($planEntries, $errors), $parts];
    }

    private function runScaffoldSync(bool $dryRun, bool $writeCandidates = false): ?\Semitexa\Update\Domain\Model\Scaffold\ScaffoldSyncReport
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $planned = $this->planScaffoldSources($writeCandidates, $now);
        $engine = $this->scaffoldEngine;
        $projectRoot = $this->projectRoot;
        if ($planned === null || $engine === null || $projectRoot === null) {
            return null;
        }
        [$plan, $parts] = $planned;
        if ($plan->hasIntegrityFailure()) {
            // Nothing in any source runs; the engine reports every entry skipped.
            return $engine->execute($plan, $projectRoot, $parts[0][0]->root ?? '', $dryRun, $now);
        }
        $results = [];
        foreach ($parts as [$source, $part]) {
            array_push($results, ...$engine->execute($part, $projectRoot, $source->root, $dryRun, $now)->results);
        }

        return new \Semitexa\Update\Domain\Model\Scaffold\ScaffoldSyncReport($results, $dryRun, []);
    }

    private function scaffoldCollaboratorsConfigured(): bool
    {
        return $this->scaffoldLoader !== null
            && $this->scaffoldClassifier !== null
            && $this->scaffoldEngine !== null
            && $this->projectRoot !== null
            && $this->scaffoldSources !== [];
    }
}
