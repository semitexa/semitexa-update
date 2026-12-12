<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\MachineReport;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Update\Application\Service\MachineReport\UpdateMachineReport;
use Semitexa\Update\Discovery\DiscoveredPatch;
use Semitexa\Update\Domain\Enum\PatchStatus;
use Semitexa\Update\Domain\Enum\UpdatePhase;
use Semitexa\Update\Domain\Model\JournalEntry;
use Semitexa\Update\Domain\Model\Plan;

/**
 * `update:packages:rollback --json`: a rollback puts composer's state back,
 * never the data a patch changed. The report says which patches ran after
 * the deploy it backed out, and the exit code says whether any did.
 */
final class UpdateRollbackReportTest extends TestCase
{
    private const ROLLED_BACK = ['started_at' => 'x', 'finished_at' => 'y', 'status' => 'rolled_back', 'reason' => 'back', 'restart_required' => true];

    #[Test]
    public function a_clean_rollback_answers_rolled_back(): void
    {
        $report = UpdateMachineReport::rollback(self::ROLLED_BACK, []);

        self::assertSame('rolled_back', $report['outcome']);
        self::assertSame(4, UpdateMachineReport::exitCode($report['outcome']));
        self::assertSame(['data_patches' => []], $report['data']['not_undone']);
    }

    #[Test]
    public function a_patch_that_ran_after_the_deploy_is_named_and_the_exit_code_says_residue(): void
    {
        $patch = ['identity' => 'blog:backfill', 'phase' => 'apply', 'completed_at' => '2026-12-12T10:00:00.000000Z', 'reversible' => false];
        $report = UpdateMachineReport::rollback(self::ROLLED_BACK, [$patch]);

        self::assertSame('rolled_back_with_residue', $report['outcome']);
        self::assertSame(5, UpdateMachineReport::exitCode($report['outcome']));
        self::assertSame(['data_patches' => [$patch]], $report['data']['not_undone']);
    }

    #[Test]
    public function an_unreadable_journal_cannot_vouch_for_a_clean_rollback(): void
    {
        $report = UpdateMachineReport::rollback(self::ROLLED_BACK, 'the patch journal could not be read: gone');

        self::assertSame('rolled_back_with_residue', $report['outcome']);
        self::assertSame(['error' => 'the patch journal could not be read: gone'], $report['data']['not_undone']);
    }

    #[Test]
    public function nothing_kept_and_a_failure_keep_their_own_outcomes(): void
    {
        $nothing = UpdateMachineReport::rollback(['status' => 'nothing', 'reason' => 'none', 'restart_required' => false], null);
        $failed = UpdateMachineReport::rollback(['status' => 'failed', 'reason' => 'locked', 'restart_required' => false], null);

        self::assertSame(['nothing_to_do', 3], [$nothing['outcome'], UpdateMachineReport::exitCode($nothing['outcome'])]);
        self::assertSame(['failed', 1], [$failed['outcome'], UpdateMachineReport::exitCode($failed['outcome'])]);
        self::assertNull($failed['data']['not_undone']);
    }

    /**
     * The host wrapper (tools/run-auto-deploy-systemd.sh, json_value) reads the
     * first "status" and "restart_required" of the line with these patterns:
     * they stay in data, and nothing before them is named so.
     */
    #[Test]
    public function the_wrapper_still_finds_status_and_restart_required(): void
    {
        $line = UpdateMachineReport::encode('update:packages:rollback', 'rolled_back', UpdateMachineReport::rollback(self::ROLLED_BACK, [])['data']);

        self::assertSame(1, preg_match('/[,{]"status":"([^"]*)"/', $line, $status));
        self::assertSame('rolled_back', $status[1]);
        self::assertSame(1, preg_match('/[,{]"restart_required":(true|false)/', $line, $restart));
        self::assertSame('true', $restart[1]);
    }

    #[Test]
    public function only_patches_applied_since_the_deploy_count(): void
    {
        $plan = new Plan(
            [],
            ['apply' => [self::patch('after', reversible: true), self::patch('before', reversible: false)]],
            [
                'blog:before' => self::entry('before', PatchStatus::Applied, '2026-12-12T08:59:59.000000Z'),
                'blog:after' => self::entry('after', PatchStatus::Applied, '2026-12-12T09:30:00.000000Z'),
                'blog:gone' => self::entry('gone', PatchStatus::Applied, '2026-12-12T09:40:00.000000Z'),
                'blog:failed' => self::entry('failed', PatchStatus::Failed, '2026-12-12T09:45:00.000000Z'),
            ],
        );

        $since = UpdateMachineReport::patchesAppliedSince($plan, '2026-12-12T09:00:00+00:00');

        self::assertSame([
            ['identity' => 'blog:after', 'phase' => 'apply', 'completed_at' => '2026-12-12T09:30:00.000000Z', 'reversible' => true],
            ['identity' => 'blog:gone', 'phase' => 'apply', 'completed_at' => '2026-12-12T09:40:00.000000Z', 'reversible' => null],
        ], $since);
    }

    /** A cutoff that is not a time would skip every entry and pass for a clean rollback. */
    #[Test]
    public function a_deploy_time_that_is_not_a_time_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        UpdateMachineReport::patchesAppliedSince(new Plan([], [], []), 'not-a-timestamp');
    }

    private static function patch(string $id, bool $reversible): DiscoveredPatch
    {
        return new DiscoveredPatch('blog:' . $id, $id, 'blog', self::class, UpdatePhase::Apply, [], [], [], null, null, $id, $reversible, '', null);
    }

    private static function entry(string $id, PatchStatus $status, string $completedAt): JournalEntry
    {
        return new JournalEntry('j-' . $id, 'blog', $id, null, UpdatePhase::Apply, '', $status, null, null, $completedAt, $completedAt, 12, null);
    }
}
