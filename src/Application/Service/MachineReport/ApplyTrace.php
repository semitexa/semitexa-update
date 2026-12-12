<?php

declare(strict_types=1);

namespace Semitexa\Update\Application\Service\MachineReport;

use Semitexa\Update\Domain\Model\OrchestratorStage;

/**
 * What one `update` run leaves for its `--json` envelope: the stages it ran,
 * or why it stopped before any, and whether a fresh process took over.
 *
 * @internal
 */
final class ApplyTrace
{
    /** @var list<OrchestratorStage>|null null when the run stopped before its stages */
    public ?array $stages = null;
    public ?string $error = null;
    public bool $dryRun = false;
    /** Under a dry run: the data patches the plan holds, which a dry run does not run. */
    public int $pendingPatches = 0;
    /** The updater moved and a fresh process, on the new code, finished the run and printed its own answer. */
    public bool $continued = false;
}
