<?php

declare(strict_types=1);

namespace Semitexa\Update\Application\Service\Scaffold;

use Semitexa\Update\Domain\Enum\ScaffoldSyncAction;
use Semitexa\Update\Domain\Enum\ScaffoldSyncOutcome;
use Semitexa\Update\Domain\Enum\ScaffoldSyncStatus;
use Semitexa\Update\Domain\Model\Scaffold\ScaffoldSyncPlan;
use Semitexa\Update\Domain\Model\Scaffold\ScaffoldSyncReport;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Renders the scaffold part of `bin/semitexa update`: the plan before the run
 * and the stage after it. Moved out of UpdateCommand as it was.
 */
final class ScaffoldStageRenderer
{
    public static function plan(SymfonyStyle $io, ScaffoldSyncPlan $plan): void
    {
        $io->section('Scaffold sync');

        if ($plan->hasIntegrityFailure()) {
            $io->writeln('  <error>Scaffold integrity check failed:</error>');
            foreach ($plan->integrityErrors as $error) {
                $io->writeln('    · ' . $error);
            }
            $io->writeln('  <error>Scaffold sync will be skipped and the run will abort before any DB-affecting stage.</error>');
            return;
        }

        $actionable = $plan->actionable();
        if ($actionable === []) {
            $io->writeln('  All scaffold-managed files are at the current version.');
            return;
        }

        foreach ($actionable as $entry) {
            $io->writeln(sprintf('  %s', $entry->path));
            $io->writeln('    status: ' . $entry->status->value);
            $io->writeln('    action: ' . $entry->action->value);
            if ($entry->backupPath !== null) {
                $io->writeln('    backup: ' . $entry->backupPath);
            }
            if ($entry->newFilePath !== null) {
                $io->writeln('    .new:   ' . $entry->newFilePath);
            }
            $io->writeln('    reason: ' . $entry->reason);
        }

        $conflicts = $plan->conflicts();
        if ($conflicts !== []) {
            $io->writeln(sprintf(
                '  <comment>%d locally modified file(s) will be left untouched; review the .new candidates listed above.</comment>',
                count($conflicts),
            ));
        }
    }

    public static function stage(SymfonyStyle $io, ScaffoldSyncReport $report): void
    {
        if ($report->integrityErrors !== []) {
            $io->writeln('  <error>Scaffold integrity check failed:</error>');
            foreach ($report->integrityErrors as $error) {
                $io->writeln('    · ' . $error);
            }
            return;
        }

        $applied = 0;
        $would = 0;
        $failed = 0;
        $noop = 0;
        $skipped = 0;
        $manualReview = 0;
        foreach ($report->results as $result) {
            switch ($result->outcome) {
                case ScaffoldSyncOutcome::Applied:      $applied++; break;
                case ScaffoldSyncOutcome::WouldApply:   $would++; break;
                case ScaffoldSyncOutcome::Failed:       $failed++; break;
                case ScaffoldSyncOutcome::NoOp:         $noop++; break;
                case ScaffoldSyncOutcome::Skipped:      $skipped++; break;
                case ScaffoldSyncOutcome::ManualReview: $manualReview++; break;
            }
        }

        if ($report->dryRun) {
            $io->writeln(sprintf(
                '  Dry-run: would apply %d action(s), %d already current, %d manual-review.',
                $would,
                $noop,
                $manualReview,
            ));
        } else {
            $io->writeln(sprintf(
                '  applied: %d  ·  no-op: %d  ·  manual-review: %d  ·  failed: %d  ·  skipped: %d',
                $applied,
                $noop,
                $manualReview,
                $failed,
                $skipped,
            ));
        }

        foreach ($report->actionableResults() as $result) {
            $io->writeln(sprintf(
                '    [%s] %s  (%s → %s)',
                $result->outcome->value,
                $result->path,
                $result->action->value,
                $result->status->value,
            ));
            if ($result->backupPath !== null) {
                $io->writeln('      backup: ' . $result->backupPath);
            }
            if ($result->newFilePath !== null) {
                $io->writeln('      .new:   ' . $result->newFilePath);
            }
            if ($result->status === ScaffoldSyncStatus::Retired) {
                // Removed, or kept and why: there is no newer version to offer.
                $io->writeln('      <comment>' . $result->message . '</comment>');
            } elseif ($result->outcome === ScaffoldSyncOutcome::ManualReview) {
                $io->writeln('      <comment>Live file left untouched.</comment>');
                $io->writeln(sprintf(
                    '      <comment>Run `bin/semitexa update --write-scaffold-candidates` to generate %s.new.</comment>',
                    $result->path,
                ));
            } elseif ($result->status === ScaffoldSyncStatus::LocallyModified
                && $result->action === ScaffoldSyncAction::WriteNew
            ) {
                $io->writeln('      <comment>Live file untouched.</comment>');
            }
            if ($result->action === ScaffoldSyncAction::Replace
                && $result->outcome === ScaffoldSyncOutcome::Applied
                && $result->path === 'bin/semitexa'
            ) {
                $io->writeln('      <comment>bin/semitexa was replaced. Rerun `bin/semitexa update` if anything looks off.</comment>');
            }
        }
    }
}
