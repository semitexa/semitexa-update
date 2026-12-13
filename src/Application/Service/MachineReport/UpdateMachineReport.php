<?php

declare(strict_types=1);

namespace Semitexa\Update\Application\Service\MachineReport;

use Semitexa\Update\Discovery\DiscoveredPatch;
use Semitexa\Update\Application\Service\UpdateContinuation;
use Semitexa\Update\Domain\Enum\ComposerUpdateOutcome;
use Semitexa\Update\Domain\Enum\ScaffoldSyncOutcome;
use Semitexa\Update\Domain\Enum\PatchStatus;
use Semitexa\Update\Domain\Enum\UpdatePhase;
use Semitexa\Update\Domain\Model\DeploymentConfig;
use Semitexa\Update\Domain\Model\DeploymentPlan;
use Semitexa\Update\Domain\Model\OrchestratorStage;
use Semitexa\Update\Domain\Model\PackageUpdate;
use Semitexa\Update\Domain\Model\Plan;
use Semitexa\Update\Domain\Model\UpdateRunRecord;

/**
 * What the update commands print under `--json`, for a caller outside the
 * project (another install, a CI job, an agent) that must not parse text
 * meant for a terminal.
 *
 * Every command prints one envelope on one line:
 *
 *     {"schema_version": 1, "command": "update:status", "outcome": "...", "data": {...}}
 *
 * `outcome` is the command's answer in one word; `data` is the command's own
 * shape. A field is never renamed or removed without a new schema_version;
 * new fields may be added. The shapes are held by UpdateMachineReportTest.
 *
 * @api
 */
final class UpdateMachineReport
{
    public const SCHEMA_VERSION = 1;

    /**
     * The exit code of `update --json`, one per outcome, so a caller can tell
     * them apart without reading stdout. Text mode keeps 0 and 1.
     */
    public const EXIT_CODES = [
        'done' => 0,
        'pending' => 0,
        'failed' => 1,
        'invalid' => 2,
        'nothing_to_do' => 3,
        'rolled_back' => 4,
        'rolled_back_with_residue' => 5,
    ];

    public static function exitCode(string $outcome): int
    {
        return self::EXIT_CODES[$outcome] ?? 1;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{schema_version: int, command: string, outcome: string, data: array<string, mixed>}
     */
    public static function envelope(string $command, string $outcome, array $data): array
    {
        return ['schema_version' => self::SCHEMA_VERSION, 'command' => $command, 'outcome' => $outcome, 'data' => $data];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function encode(string $command, string $outcome, array $data): string
    {
        // A patch description is free text: a byte that is not UTF-8 must not cost the caller its envelope.
        return json_encode(self::envelope($command, $outcome, $data), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * A command that could not produce its answer. $stages: what did run before
     * it stopped (the parent run of an upgraded updater), left out when none.
     *
     * @param list<array<string, mixed>> $stages
     */
    public static function failure(string $command, string $error, array $stages = []): string
    {
        return self::encode($command, 'failed', $stages === [] ? ['error' => $error] : ['error' => $error, 'stages' => $stages]);
    }

    /** Set by the run that upgraded semitexa/update for the fresh process that finishes it: that run's stage recaps. */
    public const PARENT_STAGES_ENV = 'SEMITEXA_UPDATE_PARENT_STAGES';

    /**
     * update (apply). Outcome `failed` when a stage failed, `nothing_to_do`
     * when every stage succeeded and none changed or, under a dry run, would
     * change anything, otherwise `done` (`pending` under a dry run).
     *
     * A change is read from each stage's result, not its recap: composer not
     * clean or skipped, a scaffold file applied or that would be, a schema
     * operation executed or planned, a data patch applied. A dry run runs no
     * patch, so its pending patches are counted by the caller.
     *
     * $parentStages are the recaps of the run that upgraded semitexa/update
     * and handed over to this process: they open `data.stages`, and that
     * upgrade is a change, so the whole run is never `nothing_to_do`.
     *
     * @param list<OrchestratorStage> $stages
     * @param list<array<string, mixed>> $parentStages
     * @return array{outcome: string, data: array<string, mixed>}
     */
    public static function apply(array $stages, bool $dryRun, int $pendingPatches = 0, array $parentStages = []): array
    {
        $summaries = $parentStages;
        $failedStage = null;
        $changed = $parentStages !== [] || ($dryRun && $pendingPatches > 0);
        foreach ($stages as $stage) {
            $summaries[] = $stage->summarize();
            if ($failedStage === null && !$stage->isSuccess()) {
                $failedStage = $stage->name;
            }
            $changed = $changed || self::changes($stage);
        }

        $outcome = match (true) {
            $failedStage !== null => 'failed',
            !$changed => 'nothing_to_do',
            $dryRun => 'pending',
            default => 'done',
        };

        return [
            'outcome' => $outcome,
            'data' => ['dry_run' => $dryRun, 'failed_stage' => $failedStage, 'stages' => $summaries],
        ];
    }

    /**
     * update:packages:rollback. Outcome `rolled_back`, or
     * `rolled_back_with_residue` when data patches ran after the deploy that
     * was backed out (a rollback puts composer's state back, never a patch's
     * data), `nothing_to_do` or `failed`. `data` is the rollback's own result
     * (status, reason, restart_required first, as the host wrapper reads it)
     * plus `not_undone`.
     *
     * @param array<string, mixed> $result FrameworkDeploymentExecutor::rollbackLastDeploy()
     * @param list<array{identity: string, phase: string, completed_at: ?string, reversible: ?bool}>|string|null $notUndone the patches applied since the deploy; a string when the journal could not be read; null when nothing was rolled back
     * @return array{outcome: string, data: array<string, mixed>}
     */
    public static function rollback(array $result, array|string|null $notUndone): array
    {
        $status = $result['status'] ?? 'failed';
        $outcome = match (true) {
            $status === 'nothing' => 'nothing_to_do',
            $status !== 'rolled_back' => 'failed',
            // A journal that could not be read cannot vouch for a clean rollback.
            is_string($notUndone) || $notUndone !== [] => 'rolled_back_with_residue',
            default => 'rolled_back',
        };
        $result['not_undone'] = match (true) {
            $notUndone === null => null,
            is_string($notUndone) => ['error' => $notUndone],
            default => ['data_patches' => $notUndone],
        };

        return ['outcome' => $outcome, 'data' => $result];
    }

    /**
     * The data patches the journal holds as applied at or after $since.
     *
     * @return list<array{identity: string, phase: string, completed_at: ?string, reversible: ?bool}>
     * @throws \InvalidArgumentException $since is not a time: no cutoff, so nothing can be told clean
     */
    public static function patchesAppliedSince(Plan $plan, string $since): array
    {
        $sinceTime = strtotime($since);
        if ($sinceTime === false) {
            throw new \InvalidArgumentException(sprintf('the deploy time "%s" is not a time', $since));
        }
        $reversible = [];
        foreach ($plan->appliedByPhase as $patches) {
            foreach ($patches as $patch) {
                $reversible[$patch->identity] = $patch->reversible;
            }
        }
        $patches = [];
        foreach ($plan->journalByIdentity as $identity => $entry) {
            $completed = $entry->completedAt === null ? false : strtotime($entry->completedAt);
            if ($entry->status !== PatchStatus::Applied || $completed === false || $completed < $sinceTime) {
                continue;
            }
            $patches[] = [
                'identity' => (string) $identity,
                'phase' => $entry->phase->value,
                'completed_at' => $entry->completedAt,
                // null: the patch is no longer in the code, so nothing says whether it could be reversed.
                'reversible' => $reversible[$identity] ?? null,
            ];
        }
        usort($patches, static fn (array $a, array $b): int => strcmp((string) $a['completed_at'], (string) $b['completed_at']));

        return $patches;
    }

    private static function changes(OrchestratorStage $stage): bool
    {
        if ($stage->composerResult !== null) {
            return !in_array($stage->composerResult->outcome, [ComposerUpdateOutcome::Clean, ComposerUpdateOutcome::Skipped], true);
        }
        if ($stage->scaffoldReport !== null) {
            foreach ($stage->scaffoldReport->results as $result) {
                if (in_array($result->outcome, [ScaffoldSyncOutcome::Applied, ScaffoldSyncOutcome::WouldApply], true)) {
                    return true;
                }
            }
            return false;
        }
        if ($stage->syncResult !== null) {
            return $stage->syncResult->executedOperations > 0 || $stage->syncResult->plannedOperations > 0;
        }

        return $stage->report !== null && $stage->report->applied !== [];
    }

    /**
     * The parent run's stage recaps, inside the fresh process it handed over to; [] anywhere else.
     *
     * @return list<array<string, mixed>>
     */
    public static function parentStages(): array
    {
        $raw = getenv(self::PARENT_STAGES_ENV);
        if (getenv(UpdateContinuation::MARKER) !== '1' || !is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return [];
        }

        $stages = [];
        foreach ($decoded as $stage) {
            if (is_array($stage)) {
                /** @var array<string, mixed> $stage recaps are written by summarize() */
                $stages[] = $stage;
            }
        }

        return $stages;
    }

    /**
     * update:plan. Outcome `nothing_to_do` or `pending`.
     *
     * @return array{outcome: string, data: array<string, mixed>}
     */
    public static function plan(Plan $plan): array
    {
        return [
            'outcome' => $plan->isEmpty() ? 'nothing_to_do' : 'pending',
            'data' => [
                'pending_count' => $plan->pendingCount(),
                'applied_count' => $plan->appliedCount(),
                'pending' => array_map(
                    static fn (DiscoveredPatch $patch): array => [
                        'identity' => $patch->identity,
                        'phase' => $patch->phase->value,
                        'description' => $patch->description,
                        'reversible' => $patch->reversible,
                    ],
                    $plan->pendingOrdered(),
                ),
            ],
        ];
    }

    /**
     * update:status. Outcome `failed_patches` when a patch is in failed state
     * (the operator must step in), otherwise `ok`.
     *
     * @param array<string, string> $installed package => version of the vendor-installed semitexa/* packages
     * @param UpdateRunRecord|string|null $lastRun the newest run, null for none, or why the run journal could not be read
     * @param DeploymentPlan|string|null $available what the release source offers; null when not asked (it reaches the network), or why it could not be asked
     * @return array{outcome: string, data: array<string, mixed>}
     */
    public static function status(
        Plan $plan,
        ?string $updaterVersion,
        array $installed,
        DeploymentConfig $policy,
        UpdateRunRecord|string|null $lastRun,
        DeploymentPlan|string|null $available = null,
    ): array {
        $phases = [];
        foreach (UpdatePhase::order() as $phase) {
            $phases[$phase->value] = [
                'applied' => count($plan->appliedByPhase[$phase->value] ?? []),
                'pending' => count($plan->pendingByPhase[$phase->value] ?? []),
            ];
        }

        $failed = [];
        $lastApplied = null;
        foreach ($plan->journalByIdentity as $entry) {
            if ($entry->status === PatchStatus::Failed) {
                $failed[] = ['identity' => $entry->identity(), 'error' => $entry->error];
            }
            if ($entry->status === PatchStatus::Applied && ($lastApplied === null || $entry->completedAt > $lastApplied->completedAt)) {
                $lastApplied = $entry;
            }
        }

        ksort($installed);
        // A release date only from a date version (2026.12.11.2245); a semantic version names none.
        $dates = [];
        foreach ($installed as $version) {
            // The shape SemitexaReleaseVersion accepts: date, a four-digit time, an optional suffix.
            if (preg_match('/^(\d{4}\.\d{2}\.\d{2})\.\d{4}(?:-(?:alpha|beta|rc\d+|p\d+))?$/i', trim($version), $m) === 1) {
                $dates[$m[1]] = true;
            }
        }
        $dates = array_keys($dates);
        sort($dates);

        return [
            'outcome' => $failed === [] ? 'ok' : 'failed_patches',
            'data' => [
                'updater_version' => $updaterVersion,
                'release_set' => [
                    // null: no vendor-installed package (a workspace on path repositories); a list of two or more: mixed.
                    'dates' => $installed === [] ? null : $dates,
                    // A list, not a map: an empty map would encode as [] and a full one as {}.
                    'packages' => array_map(
                        static fn (string $package, string $version): array => ['package' => $package, 'version' => $version],
                        array_keys($installed),
                        array_values($installed),
                    ),
                ],
                'policy' => [
                    'automatic' => $policy->enabled,
                    'channel' => $policy->channel,
                ],
                'patches' => [
                    'by_phase' => $phases,
                    'pending_count' => $plan->pendingCount(),
                    'failed' => $failed,
                    'last_applied' => $lastApplied === null ? null : [
                        'identity' => $lastApplied->identity(),
                        'completed_at' => $lastApplied->completedAt,
                        'duration_ms' => $lastApplied->durationMs,
                    ],
                ],
                'available' => match (true) {
                    $available === null => null,
                    is_string($available) => ['error' => $available],
                    default => [
                        'version' => $available->selectedVersion,
                        'update_available' => $available->updateAvailable,
                        'reason' => $available->reason,
                        // A source that could not be asked: "no update" is then degraded, not current.
                        'warnings' => $available->sourceWarnings,
                        'packages' => array_map(
                            static fn (PackageUpdate $u): array => ['package' => $u->packageName, 'installed_version' => $u->installedVersion, 'latest_version' => $u->latestVersion],
                            $available->packageUpdates,
                        ),
                    ],
                },
                'last_run' => match (true) {
                    $lastRun === null => null,
                    is_string($lastRun) => ['error' => $lastRun],
                    default => [
                        'id' => $lastRun->id,
                        'kind' => $lastRun->kind,
                        'actor' => $lastRun->actor,
                        'outcome' => $lastRun->outcome->value,
                        'failed_stage' => $lastRun->failedStage,
                        'started_at' => $lastRun->startedAt,
                    ],
                },
            ],
        ];
    }

    /**
     * update:history. Outcome `ok`; `data.runs` holds the newest runs first,
     * or `data.run` the one run asked for by id.
     *
     * @param list<UpdateRunRecord>|UpdateRunRecord $runs
     * @return array{outcome: string, data: array<string, mixed>}
     */
    public static function history(array|UpdateRunRecord $runs): array
    {
        return [
            'outcome' => 'ok',
            'data' => $runs instanceof UpdateRunRecord
                ? ['run' => self::runRecord($runs)]
                : ['runs' => array_map(self::runRecord(...), $runs)],
        ];
    }

    /** @return array<string, mixed> one journal run, every field */
    public static function runRecord(UpdateRunRecord $record): array
    {
        return [
            'id'              => $record->id,
            'kind'            => $record->kind,
            'actor'           => $record->actor,
            'updater_version' => $record->updaterVersion,
            'outcome'         => $record->outcome->value,
            'failed_stage'    => $record->failedStage,
            'stages'          => $record->stages,
            'package_deltas'  => $record->packageDeltas,
            'patches_applied' => $record->patchesApplied,
            'error'           => $record->error,
            'started_at'      => $record->startedAt,
            'completed_at'    => $record->completedAt,
            'duration_ms'     => $record->durationMs,
        ];
    }
}
