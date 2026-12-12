<?php

declare(strict_types=1);

namespace Semitexa\Update\Application\Service\MachineReport;

use Semitexa\Update\Discovery\DiscoveredPatch;
use Semitexa\Update\Domain\Enum\ComposerUpdateOutcome;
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

    /** A command that could not produce its answer. */
    public static function failure(string $command, string $error): string
    {
        return self::encode($command, 'failed', ['error' => $error]);
    }

    /**
     * update (apply). Outcome `failed` when a stage failed, `nothing_to_do`
     * when every stage succeeded and none changed anything (composer clean
     * or skipped, no scaffold file, schema operation or data patch applied),
     * otherwise `done`. A dry run answers `pending` instead of `done`.
     *
     * @param list<OrchestratorStage> $stages
     * @return array{outcome: string, data: array<string, mixed>}
     */
    public static function apply(array $stages, bool $dryRun): array
    {
        $summaries = [];
        $failedStage = null;
        $changed = false;
        foreach ($stages as $stage) {
            $summary = $stage->summarize();
            $summaries[] = $summary;
            if ($failedStage === null && !$stage->isSuccess()) {
                $failedStage = $stage->name;
            }
            if ($stage->composerResult !== null) {
                $changed = $changed || !in_array($stage->composerResult->outcome, [ComposerUpdateOutcome::Clean, ComposerUpdateOutcome::Skipped], true);
            }
            $changed = $changed
                || ($summary['applied_files'] ?? 0) > 0
                || ($summary['executed_operations'] ?? 0) > 0
                || ($summary['applied_patches'] ?? 0) > 0;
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
}
