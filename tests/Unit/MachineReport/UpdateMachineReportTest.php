<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\MachineReport;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Update\Application\Console\Command\UpdatePlanCommand;
use Semitexa\Update\Application\Console\Command\UpdateStatusCommand;
use Semitexa\Update\Application\Service\MachineReport\UpdateMachineReport;
use Semitexa\Update\Discovery\DiscoveredPatch;
use Semitexa\Update\Domain\Enum\PatchStatus;
use Semitexa\Update\Domain\Enum\RunOutcome;
use Semitexa\Update\Domain\Enum\UpdatePhase;
use Semitexa\Update\Domain\Model\DeploymentConfig;
use Semitexa\Update\Domain\Model\DeploymentPlan;
use Semitexa\Update\Domain\Model\PackageUpdate;
use Semitexa\Update\Domain\Model\JournalEntry;
use Semitexa\Update\Domain\Model\Plan;
use Semitexa\Update\Domain\Model\UpdateRunRecord;
use Semitexa\Update\Application\Service\UpdateRunner;
use Semitexa\Update\Application\Service\UpdateRunnerFactory;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The contract of `update:status --json` and `update:plan --json`. A caller
 * outside the project parses these: a field renamed or removed fails here, and
 * must come with a new schema_version. Adding a field means adding it here.
 */
final class UpdateMachineReportTest extends TestCase
{
    #[Test]
    public function every_report_is_one_envelope_with_a_schema_version(): void
    {
        $line = UpdateMachineReport::encode('update:plan', 'nothing_to_do', ['pending_count' => 0]);

        self::assertStringContainsString('"command":"update:plan"', $line);
        self::assertStringNotContainsString("\n", $line);
        self::assertSame(
            ['schema_version' => 1, 'command' => 'update:plan', 'outcome' => 'nothing_to_do', 'data' => ['pending_count' => 0]],
            json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame(
            ['schema_version' => 1, 'command' => 'update:status', 'outcome' => 'failed', 'data' => ['error' => 'no journal']],
            json_decode(UpdateMachineReport::failure('update:status', 'no journal'), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function an_empty_plan_has_nothing_to_do(): void
    {
        self::assertSame(
            ['outcome' => 'nothing_to_do', 'data' => ['pending_count' => 0, 'applied_count' => 1, 'pending' => []]],
            UpdateMachineReport::plan(new Plan([], ['apply' => [self::patch('a', UpdatePhase::Apply)]], [])),
        );
    }

    #[Test]
    public function a_plan_lists_its_pending_patches_in_run_order(): void
    {
        $plan = new Plan(
            ['post' => [self::patch('late', UpdatePhase::Post)], 'pre' => [self::patch('early', UpdatePhase::Pre, 'Adds a column', false)]],
            [],
            [],
        );

        self::assertSame(
            ['outcome' => 'pending', 'data' => ['pending_count' => 2, 'applied_count' => 0, 'pending' => [
                ['identity' => 'blog:early', 'phase' => 'pre', 'description' => 'Adds a column', 'reversible' => false],
                ['identity' => 'blog:late', 'phase' => 'post', 'description' => null, 'reversible' => true],
            ]]],
            UpdateMachineReport::plan($plan),
        );
    }

    #[Test]
    public function the_status_states_the_release_set_the_policy_the_patches_and_the_last_run(): void
    {
        $plan = new Plan(
            ['post' => [self::patch('late', UpdatePhase::Post)]],
            ['apply' => [self::patch('done', UpdatePhase::Apply)]],
            [
                'blog:done' => self::entry('done', PatchStatus::Applied, '2026-12-10 08:00:00', null),
                'blog:older' => self::entry('older', PatchStatus::Applied, '2026-12-01 08:00:00', null),
            ],
        );
        $run = new UpdateRunRecord('run-1', 'update', 'cli', '2026.12.11.2245', RunOutcome::Success, null, [], [], 1, null, '2026-12-10 07:59:00', '2026-12-10 08:00:01', 61000);

        $report = UpdateMachineReport::status(
            $plan,
            '2026.12.11.2245',
            ['semitexa/orm' => '2026.12.11.2245', 'semitexa/core' => '2026.12.11.2245'],
            new DeploymentConfig(true, 'stable', 'packagist', null, 'https://user:secret@git.invalid/x.git', 'restart'),
            $run,
        );

        self::assertSame(['outcome' => 'ok', 'data' => [
            'updater_version' => '2026.12.11.2245',
            'release_set' => [
                'dates' => ['2026.12.11'],
                'packages' => [
                    ['package' => 'semitexa/core', 'version' => '2026.12.11.2245'],
                    ['package' => 'semitexa/orm', 'version' => '2026.12.11.2245'],
                ],
            ],
            'policy' => ['automatic' => true, 'channel' => 'stable'],
            'patches' => [
                'by_phase' => ['pre' => ['applied' => 0, 'pending' => 0], 'apply' => ['applied' => 1, 'pending' => 0], 'post' => ['applied' => 0, 'pending' => 1]],
                'pending_count' => 1,
                'failed' => [],
                'last_applied' => ['identity' => 'blog:done', 'completed_at' => '2026-12-10 08:00:00', 'duration_ms' => 12],
            ],
            'available' => null,
            'last_run' => ['id' => 'run-1', 'kind' => 'update', 'actor' => 'cli', 'outcome' => 'success', 'failed_stage' => null, 'started_at' => '2026-12-10 07:59:00'],
        ]], $report);
        $json = json_encode($report, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"channel":"stable"', $json);
        self::assertStringNotContainsString('secret', $json, 'the policy never carries the repository URL');
    }

    #[Test]
    public function a_failed_patch_a_mixed_release_set_and_an_unreadable_run_journal_are_reported(): void
    {
        $plan = new Plan([], [], ['blog:broken' => self::entry('broken', PatchStatus::Failed, null, 'duplicate column')]);

        $report = UpdateMachineReport::status(
            $plan,
            null,
            ['semitexa/core' => '2026.12.11.2245', 'semitexa/orm' => '2026.12.09.0946'],
            new DeploymentConfig(false, 'stable', 'packagist', null, null, null),
            'run journal unavailable: no table',
        );

        /** @var array{release_set: array{dates: list<string>}, patches: array{failed: list<mixed>, last_applied: mixed}} $data */
        $data = $report['data'];
        self::assertSame('failed_patches', $report['outcome']);
        self::assertSame(['2026.12.09', '2026.12.11'], $data['release_set']['dates']);
        self::assertSame(['automatic' => false, 'channel' => 'stable'], $report['data']['policy']);
        self::assertSame([['identity' => 'blog:broken', 'error' => 'duplicate column']], $data['patches']['failed']);
        self::assertNull($data['patches']['last_applied']);
        self::assertSame(['error' => 'run journal unavailable: no table'], $report['data']['last_run']);
        self::assertNull($report['data']['updater_version']);
    }

    #[Test]
    public function the_status_names_the_newest_release_set_when_asked(): void
    {
        $policy = new DeploymentConfig(true, 'stable', 'packagist', null, null, null);
        $offer = new DeploymentPlan(
            $policy,
            ['semitexa/core' => '2026.12.11.2245'],
            [new PackageUpdate('semitexa/core', '2026.12.11.2245', '2026.12.12.1400', 'packagist')],
            null,
            '2026.12.12.1400',
            true,
            'a newer release set is published',
            [],
            ['packagist unreachable for semitexa/extra'],
        );

        $report = UpdateMachineReport::status(new Plan([], [], []), null, [], $policy, null, $offer);
        self::assertSame([
            'version' => '2026.12.12.1400',
            'update_available' => true,
            'reason' => 'a newer release set is published',
            'warnings' => ['packagist unreachable for semitexa/extra'],
            'packages' => [['package' => 'semitexa/core', 'installed_version' => '2026.12.11.2245', 'latest_version' => '2026.12.12.1400']],
        ], $report['data']['available']);

        $unreachable = UpdateMachineReport::status(new Plan([], [], []), null, [], $policy, null, 'release source unavailable: timeout');
        self::assertSame(['error' => 'release source unavailable: timeout'], $unreachable['data']['available']);
        self::assertSame('ok', $unreachable['outcome'], 'an unreachable source does not fail the status');
    }

    #[Test]
    public function a_semantic_version_names_no_release_date(): void
    {
        $report = UpdateMachineReport::status(
            new Plan([], [], []),
            null,
            ['semitexa/core' => '2026.12.11.2245', 'semitexa/extra' => '1.10.0-beta', 'semitexa/semver' => '2026.12.10', 'semitexa/odd' => '2026.12.09.foo', 'semitexa/rc' => '2026.12.08.0900-rc1'],
            new DeploymentConfig(false, 'stable', 'packagist', null, null, null),
            null,
        );

        self::assertSame(['dates' => ['2026.12.08', '2026.12.11'], 'packages' => [
            ['package' => 'semitexa/core', 'version' => '2026.12.11.2245'],
            ['package' => 'semitexa/extra', 'version' => '1.10.0-beta'],
            ['package' => 'semitexa/odd', 'version' => '2026.12.09.foo'],
            ['package' => 'semitexa/rc', 'version' => '2026.12.08.0900-rc1'],
            ['package' => 'semitexa/semver', 'version' => '2026.12.10'],
        ]], $report['data']['release_set']);
    }

    #[Test]
    public function a_description_that_is_not_utf8_keeps_the_envelope(): void
    {
        $report = UpdateMachineReport::plan(new Plan(['apply' => [self::patch('cafe', UpdatePhase::Apply, "caf\xE9")]], [], []));

        /** @var array{outcome: string, data: array{pending: list<array{description: string}>}} $decoded */
        $decoded = json_decode(UpdateMachineReport::encode('update:plan', $report['outcome'], $report['data']), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('pending', $decoded['outcome']);
        self::assertSame("caf\u{FFFD}", $decoded['data']['pending'][0]['description']);
    }

    #[Test]
    public function a_workspace_without_vendor_packages_and_without_runs_says_so(): void
    {
        $report = UpdateMachineReport::status(new Plan([], [], []), null, [], new DeploymentConfig(false, 'stable', 'packagist', null, null, null), null);

        self::assertSame('ok', $report['outcome']);
        self::assertSame(['dates' => null, 'packages' => []], $report['data']['release_set']);
        self::assertNull($report['data']['last_run']);
    }

    #[Test]
    public function both_commands_take_json(): void
    {
        foreach ([UpdateStatusCommand::class, UpdatePlanCommand::class] as $class) {
            // Symfony's constructor runs configure(); the injected services are not needed for the definition.
            $command = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            (new \ReflectionMethod(\Symfony\Component\Console\Command\Command::class, '__construct'))->invoke($command, 'x');
            self::assertTrue($command->getDefinition()->hasOption('json'), $class . ' takes --json');
        }
    }

    #[Test]
    public function a_refused_database_connection_still_answers_with_an_envelope(): void
    {
        foreach (['update:plan' => UpdatePlanCommand::class, 'update:status' => UpdateStatusCommand::class] as $name => $class) {
            $factory = new class () extends UpdateRunnerFactory {
                public function __construct()
                {
                }

                public function create(string $connection = 'default', ?string $semitexaVersion = null): UpdateRunner
                {
                    throw new \PDOException('SQLSTATE[HY000] [2002] Connection refused');
                }
            };
            $command = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            (new \ReflectionMethod(\Symfony\Component\Console\Command\Command::class, '__construct'))->invoke($command, $name);
            (new \ReflectionProperty($class, 'runnerFactory'))->setValue($command, $factory);
            $tester = new CommandTester($command);

            $exit = $tester->execute(['--json' => true]);

            self::assertSame(1, $exit, $name);
            self::assertSame(
                ['schema_version' => 1, 'command' => $name, 'outcome' => 'failed', 'data' => ['error' => 'SQLSTATE[HY000] [2002] Connection refused']],
                json_decode(trim($tester->getDisplay()), true, flags: JSON_THROW_ON_ERROR),
                $name,
            );
        }
    }

    private static function patch(string $id, UpdatePhase $phase, ?string $description = null, bool $reversible = true): DiscoveredPatch
    {
        /** @var class-string $fqcn */
        $fqcn = 'App\\Patch\\' . ucfirst($id);

        return new DiscoveredPatch('blog:' . $id, $id, 'blog', $fqcn, $phase, [], [], [], null, null, $description, $reversible, '', null);
    }

    private static function entry(string $id, PatchStatus $status, ?string $completedAt, ?string $error): JournalEntry
    {
        return new JournalEntry('j-' . $id, 'blog', $id, null, UpdatePhase::Apply, '', $status, null, null, '2026-12-10 07:59:59', $completedAt, 12, $error);
    }
}
