<?php

declare(strict_types=1);

namespace Semitexa\Update\Domain\Enum;

/**
 * Outcome of the Composer-update phase that now runs first inside
 * `bin/semitexa update`.
 *
 *  - Clean       — no semitexa/* package version changed; the rest of the
 *                  update workflow can continue in this process.
 *  - Updated     — semitexa/* packages changed, semitexa/update not among
 *                  them. The classes this process loaded are still the old
 *                  release's (14.12: orm-sync missed a new column), so the
 *                  orchestrator stops and the command continues in a fresh
 *                  process.
 *  - UpdaterChanged — semitexa/update itself was upgraded; handled the same
 *                  way.
 *  - Skipped     — operator passed `--no-composer`.
 *  - WouldRun    — dry-run; nothing was executed.
 *  - Failed      — Composer (or pin resolution) exited non-zero; subsequent
 *                  DB-affecting stages do not run.
 */
enum ComposerUpdateOutcome: string
{
    case Clean = 'clean';
    case Updated = 'updated';
    case UpdaterChanged = 'updater_changed';
    case Skipped = 'skipped';
    case WouldRun = 'would_run';
    case Failed = 'failed';

    public function shouldContinueWorkflow(): bool
    {
        // Updated moved code this process already loaded: the rest runs in a fresh one.
        return $this === self::Clean
            || $this === self::Skipped;
    }
}
