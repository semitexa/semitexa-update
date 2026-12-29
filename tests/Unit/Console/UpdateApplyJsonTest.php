<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\Console;

use Semitexa\Update\Application\Service\Composer\ComposerUpdateRunner;
use Semitexa\Update\Tests\Unit\Support\MovingComposer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Update\Application\Console\Command\UpdateCommand;
use Semitexa\Update\Application\Service\DagBuilder;
use Semitexa\Update\Application\Service\JournalRepository;
use Semitexa\Update\Application\Service\LiveSchemaInspector;
use Semitexa\Update\Application\Service\MachineReport\UpdateMachineReport;
use Semitexa\Update\Application\Service\RequiredSettings\DoctorProbe;
use Semitexa\Update\Application\Service\RunJournalRepository;
use Semitexa\Update\Application\Service\SchemaCompatibilityChecker;
use Semitexa\Update\Application\Service\UpdateContinuation;
use Semitexa\Update\Application\Service\UpdateOrchestrator;
use Semitexa\Update\Application\Service\UpdateRunner;
use Semitexa\Update\Application\Service\UpdateRunnerFactory;
use Semitexa\Update\Discovery\DataPatchDiscovery;
use Semitexa\Update\Domain\Contract\OrmMigrationGatewayInterface;
use Semitexa\Update\Domain\Model\SchemaSyncResult;
use Semitexa\Update\Domain\Model\SchemaSyncStatus;
use Semitexa\Update\Exception\UpdateException;
use Symfony\Component\Console\Tester\CommandTester;

// Test helpers sit outside the workspace autoloader (the package's autoload-dev is not merged).
require_once __DIR__ . '/../Support/MovingComposer.php';

/**
 * `bin/semitexa update --json`: what a caller outside the project (another
 * install, a CI job, an agent) reads instead of the terminal report. Stdout
 * is one envelope and nothing else; the exit code tells the outcome apart.
 */
final class UpdateApplyJsonTest extends TestCase
{
    private string $projectRoot;

    /** @var array<string, string|false> the continuation variables as the run had them */
    private array $inherited = [];

    protected function setUp(): void
    {
        // These tests set the continuation variables: start without them, put back what was there.
        foreach ([UpdateContinuation::MARKER, UpdateMachineReport::PARENT_STAGES_ENV] as $name) {
            $this->inherited[$name] = getenv($name);
            putenv($name);
        }
        $this->projectRoot = sys_get_temp_dir() . '/semitexa-update-json-' . bin2hex(random_bytes(8));
        mkdir($this->projectRoot, 0777, true);
        file_put_contents($this->projectRoot . '/.env', "APP_ENV=prod\nAPP_SECRET=fixture\n");
    }

    protected function tearDown(): void
    {
        foreach ($this->inherited as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        exec('rm -rf ' . escapeshellarg($this->projectRoot));
    }

    #[Test]
    public function a_run_that_changes_nothing_answers_nothing_to_do_with_its_own_exit_code(): void
    {
        $tester = $this->commandTester(schemaOperations: 0, missingSetting: false);
        $tester->execute(['--no-composer' => true, '--json' => true]);

        $envelope = self::envelope($tester->getDisplay());
        self::assertSame('nothing_to_do', $envelope['outcome']);
        self::assertSame(3, $tester->getStatusCode());
        self::assertSame(['dry_run', 'failed_stage', 'stages'], array_keys($envelope['data']));
        self::assertFalse($envelope['data']['dry_run']);
        self::assertNull($envelope['data']['failed_stage']);
        self::assertSame(
            ['required-settings', 'pre-patches', 'orm-sync', 'apply-patches', 'post-patches', 'run-journal'],
            array_column($envelope['data']['stages'], 'name'),
        );
    }

    #[Test]
    public function the_same_run_in_text_mode_still_exits_zero(): void
    {
        $tester = $this->commandTester(schemaOperations: 0, missingSetting: false);
        $tester->execute(['--no-composer' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('data patches applied', $tester->getDisplay(), 'the report is printed');
        self::assertStringNotContainsString('"schema_version"', $tester->getDisplay());
    }

    #[Test]
    public function a_run_that_applies_something_answers_done(): void
    {
        $tester = $this->commandTester(schemaOperations: 2, missingSetting: false);
        $tester->execute(['--no-composer' => true, '--json' => true]);

        $envelope = self::envelope($tester->getDisplay());
        self::assertSame('done', $envelope['outcome']);
        self::assertSame(0, $tester->getStatusCode());
        $sync = array_values(array_filter($envelope['data']['stages'], static fn (array $s): bool => $s['name'] === 'orm-sync'));
        self::assertSame(2, $sync[0]['executed_operations']);
    }

    #[Test]
    public function a_dry_run_with_work_answers_pending(): void
    {
        $tester = $this->commandTester(schemaOperations: 2, missingSetting: false);
        $tester->execute(['--no-composer' => true, '--dry-run' => true, '--json' => true]);

        $envelope = self::envelope($tester->getDisplay());
        self::assertSame('pending', $envelope['outcome']);
        self::assertTrue($envelope['data']['dry_run']);
        self::assertSame(0, $tester->getStatusCode());
    }

    /** The run stops at such a change and does none: the dry run is what a script asks beforehand. */
    #[Test]
    public function a_dry_run_over_a_change_the_database_refuses_answers_failed(): void
    {
        $refused = ["Alter column 'note' in 'parcels'"];
        $tester = $this->commandTester(schemaOperations: 0, missingSetting: false, refused: $refused);
        $tester->execute(['--no-composer' => true, '--dry-run' => true, '--json' => true]);

        $envelope = self::envelope($tester->getDisplay());
        self::assertSame(['failed', 'orm-sync', 1], [$envelope['outcome'], $envelope['data']['failed_stage'], $tester->getStatusCode()]);
        $sync = array_values(array_filter($envelope['data']['stages'], static fn (array $s): bool => $s['name'] === 'orm-sync'));
        self::assertSame([false, $refused], [$sync[0]['success'], $sync[0]['refused_operations'] ?? null]);

        $tester->execute(['--no-composer' => true, '--dry-run' => true]);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('stage "orm-sync" would fail', $tester->getDisplay());
    }

    #[Test]
    public function an_empty_dry_run_answers_nothing_to_do(): void
    {
        $tester = $this->commandTester(schemaOperations: 0, missingSetting: false);
        $tester->execute(['--no-composer' => true, '--dry-run' => true, '--json' => true]);

        self::assertSame('nothing_to_do', self::envelope($tester->getDisplay())['outcome']);
        self::assertSame(3, $tester->getStatusCode());
    }

    /**
     * The fresh process that finishes a run which upgraded semitexa/update
     * prints the one envelope: the parent's stages first, and that upgrade
     * makes the run `done` even when nothing was left to change.
     */
    #[Test]
    public function the_run_that_finishes_an_updater_upgrade_answers_for_both_processes(): void
    {
        $parent = [['name' => 'composer-update', 'success' => true, 'outcome' => 'updater_changed', 'message' => 'm', 'bumped_packages' => 1]];
        putenv(UpdateContinuation::MARKER . '=1');
        putenv(UpdateMachineReport::PARENT_STAGES_ENV . '=' . json_encode($parent));
        $tester = $this->commandTester(schemaOperations: 0, missingSetting: false);
        $tester->execute(['--no-composer' => true, '--json' => true]);

        $envelope = self::envelope($tester->getDisplay());
        self::assertSame('done', $envelope['outcome']);
        self::assertSame(0, $tester->getStatusCode());
        // verify:accept-test-change the exact sequence replaces the first-name and contains checks, and holds both
        self::assertSame(
            ['composer-update', 'required-settings', 'pre-patches', 'orm-sync', 'apply-patches', 'post-patches', 'run-journal'],
            array_column($envelope['data']['stages'], 'name'),
        );
    }

    /** A dry run runs no data patch: the ones the plan holds are its pending work. */
    #[Test]
    public function a_dry_run_counts_the_patches_it_did_not_run(): void
    {
        self::assertSame('pending', UpdateMachineReport::apply([], true, pendingPatches: 2)['outcome']);
        self::assertSame('nothing_to_do', UpdateMachineReport::apply([], true)['outcome']);
    }

    /** The child can stop before any stage of its own: the parent's still answer for what ran. */
    #[Test]
    public function a_continuation_that_cannot_plan_keeps_the_parents_stages_in_its_failure(): void
    {
        $factory = new class extends UpdateRunnerFactory {
            public function __construct()
            {
            }

            public function orchestrator(string $connection = 'default', ?string $semitexaVersion = null): UpdateOrchestrator
            {
                throw new UpdateException('the journal could not be read');
            }
        };
        $cmd = new UpdateCommand();
        new \ReflectionProperty($cmd, 'runnerFactory')->setValue($cmd, $factory);
        $cmd->setName('update');
        $tester = new CommandTester($cmd);

        putenv(UpdateContinuation::MARKER . '=1');
        putenv(UpdateMachineReport::PARENT_STAGES_ENV . '=[{"name":"composer-update","outcome":"updater_changed"}]');
        $tester->execute(['--no-composer' => true, '--json' => true]);

        $envelope = json_decode(trim($tester->getDisplay()), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($envelope);
        self::assertSame('failed', $envelope['outcome'] ?? null);
        self::assertSame(1, $tester->getStatusCode());
        self::assertSame(
            ['error' => 'the journal could not be read', 'stages' => [['name' => 'composer-update', 'outcome' => 'updater_changed']]],
            $envelope['data'] ?? null,
        );
    }

    /**
     * 14.12: semitexa/mail moved, semitexa/update did not, and the run went on
     * in-process: orm-sync compared the schema with the old models. A moved
     * package now hands the rest to a fresh process; one that cannot start
     * (here: already inside a continuation) says the stages have not run.
     */
    #[Test]
    public function a_run_whose_composer_moved_a_package_does_not_finish_on_the_old_code(): void
    {
        $tester = $this->commandTester(schemaOperations: 0, missingSetting: false, composer: MovingComposer::runner($this->projectRoot, 'semitexa/mail'));
        putenv(UpdateContinuation::MARKER . '=1');
        $tester->execute([]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Rerun', $tester->getDisplay());
        self::assertStringNotContainsString('Update completed', $tester->getDisplay());
    }

    #[Test]
    public function composer_only_that_moved_a_package_stops_there_by_request(): void
    {
        $tester = $this->commandTester(schemaOperations: 0, missingSetting: false, composer: MovingComposer::runner($this->projectRoot, 'semitexa/mail'));
        putenv(UpdateContinuation::MARKER . '=1');
        $tester->execute(['--composer-only' => true]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('composer-update', $tester->getDisplay(), 'composer ran and reported');
        self::assertStringNotContainsString('Rerun', $tester->getDisplay());
    }

    #[Test]
    public function parent_stages_are_read_only_inside_a_continuation(): void
    {
        putenv(UpdateMachineReport::PARENT_STAGES_ENV . '=[{"name":"composer-update"}]');
        self::assertSame([], UpdateMachineReport::parentStages(), 'without the marker the variable is ignored');
        putenv(UpdateContinuation::MARKER . '=1');
        self::assertSame([['name' => 'composer-update']], UpdateMachineReport::parentStages());
    }

    #[Test]
    public function a_failed_stage_answers_failed_and_names_it(): void
    {
        $tester = $this->commandTester(schemaOperations: 0, missingSetting: true);
        $tester->execute(['--no-composer' => true, '--json' => true]);

        $envelope = self::envelope($tester->getDisplay());
        self::assertSame('failed', $envelope['outcome']);
        self::assertSame('required-settings', $envelope['data']['failed_stage']);
        self::assertSame(1, $tester->getStatusCode());
    }

    #[Test]
    public function options_that_exclude_each_other_answer_invalid(): void
    {
        $tester = $this->commandTester(schemaOperations: 0, missingSetting: false);
        $tester->execute(['--no-composer' => true, '--composer-only' => true, '--json' => true]);

        $envelope = self::envelope($tester->getDisplay());
        self::assertSame('invalid', $envelope['outcome']);
        self::assertStringContainsString('--composer-only', $envelope['data']['error'] ?? '');
        self::assertSame(2, $tester->getStatusCode());
    }

    #[Test]
    public function every_outcome_has_its_exit_code_and_only_done_and_pending_share_one(): void
    {
        $codes = UpdateMachineReport::EXIT_CODES;
        self::assertSame(['done', 'pending', 'failed', 'invalid', 'nothing_to_do', 'rolled_back', 'rolled_back_with_residue'], array_keys($codes));
        unset($codes['pending']);
        self::assertSame(array_values($codes), array_values(array_unique($codes)));
    }

    /** @return array{schema_version: int, command: string, outcome: string, data: array{dry_run: bool, failed_stage: ?string, stages: list<array<string, mixed>>, error?: string}} */
    private static function envelope(string $stdout): array
    {
        self::assertSame(1, substr_count(trim($stdout), "\n") + 1, 'stdout is one line: ' . $stdout);
        $envelope = json_decode(trim($stdout), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($envelope);
        self::assertSame(['schema_version', 'command', 'outcome', 'data'], array_keys($envelope));
        self::assertSame(1, $envelope['schema_version']);
        self::assertSame('update', $envelope['command']);

        /** @var array{schema_version: int, command: string, outcome: string, data: array{dry_run: bool, failed_stage: ?string, stages: list<array<string, mixed>>, error?: string}} $envelope */
        return $envelope;
    }

    /** @param list<string> $refused what the database cannot change */
    private function commandTester(int $schemaOperations, bool $missingSetting, ?ComposerUpdateRunner $composer = null, array $refused = []): CommandTester
    {
        // No data patch: the workspace's own (skipped at run time for want of their
        // tables) would count as pending under a dry run.
        $noPatches = new class extends ClassDiscovery {
            public function findClassesWithAttribute(string $attributeClass): array
            {
                return [];
            }
        };
        $db = new SqliteAdapter('sqlite::memory:');

        $gateway = new class($schemaOperations, $refused) implements OrmMigrationGatewayInterface {
            /** @param list<string> $refused */
            public function __construct(private readonly int $operations, private readonly array $refused)
            {
            }

            public function inspect(string $connection): SchemaSyncStatus
            {
                return new SchemaSyncStatus($this->operations === 0, $this->operations, 0, 'test stub');
            }

            /** As the real gateway: a dry run executes nothing and says what it would. */
            public function synchronize(string $connection, bool $allowDestructive = false, bool $dryRun = false): SchemaSyncResult
            {
                return $dryRun
                    ? new SchemaSyncResult(0, 0, true, 'test stub', plannedOperations: $this->operations, refused: $this->refused)
                    : new SchemaSyncResult($this->operations, 0, false, 'test stub');
            }
        };

        $doctor = (string) json_encode([
            'artifact' => 'semitexa.system-doctor/v1',
            'checks' => [[
                'name' => 'app.secret',
                'package' => 'semitexa/core',
                'status' => $missingSetting ? 'fail' : 'pass',
                'message' => 'APP_SECRET',
                'hint' => 'Set APP_SECRET',
                'settings' => ['APP_SECRET'],
            ]],
            'healthy' => !$missingSetting,
        ]);

        $orchestrator = new UpdateOrchestrator(
            runner: new UpdateRunner(
                discovery: new DataPatchDiscovery($noPatches),
                dagBuilder: new DagBuilder(),
                journal: new JournalRepository($db),
                adapter: $db,
                compatibilityChecker: new SchemaCompatibilityChecker(new LiveSchemaInspector($db)),
                semitexaVersion: null,
            ),
            migrationGateway: $gateway,
            connection: 'default',
            projectRoot: $this->projectRoot,
            composerRunner: $composer,
            runJournal: new RunJournalRepository($db),
            requiredSettingsProbe: new DoctorProbe(
                static fn (string $projectRoot): array => ['exitCode' => $missingSetting ? 1 : 0, 'output' => $doctor],
                static fn (string $name): ?string => null,
            ),
        );

        $factory = new class($orchestrator) extends UpdateRunnerFactory {
            public function __construct(private readonly UpdateOrchestrator $stub)
            {
            }

            public function orchestrator(string $connection = 'default', ?string $semitexaVersion = null): UpdateOrchestrator
            {
                return $this->stub;
            }
        };

        $cmd = new UpdateCommand();
        new \ReflectionProperty($cmd, 'runnerFactory')->setValue($cmd, $factory);
        new \ReflectionProperty($cmd, 'missingSkeletonPackages')->setValue($cmd, static fn (): ?array => null);
        $cmd->setName('update');

        return new CommandTester($cmd);
    }
}
