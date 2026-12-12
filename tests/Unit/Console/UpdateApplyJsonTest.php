<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\Console;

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
use Semitexa\Update\Application\Service\UpdateOrchestrator;
use Semitexa\Update\Application\Service\UpdateRunner;
use Semitexa\Update\Application\Service\UpdateRunnerFactory;
use Semitexa\Update\Discovery\DataPatchDiscovery;
use Semitexa\Update\Domain\Contract\OrmMigrationGatewayInterface;
use Semitexa\Update\Domain\Model\SchemaSyncResult;
use Semitexa\Update\Domain\Model\SchemaSyncStatus;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `bin/semitexa update --json`: what a caller outside the project (another
 * install, a CI job, an agent) reads instead of the terminal report. Stdout
 * is one envelope and nothing else; the exit code tells the outcome apart.
 */
final class UpdateApplyJsonTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/semitexa-update-json-' . bin2hex(random_bytes(8));
        mkdir($this->projectRoot, 0777, true);
        file_put_contents($this->projectRoot . '/.env', "APP_ENV=prod\nAPP_SECRET=fixture\n");
    }

    protected function tearDown(): void
    {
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
        self::assertContains('orm-sync', array_column($envelope['data']['stages'], 'name'));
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
        self::assertSame(['done', 'pending', 'failed', 'invalid', 'nothing_to_do'], array_keys($codes));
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

    private function commandTester(int $schemaOperations, bool $missingSetting): CommandTester
    {
        $db = new SqliteAdapter('sqlite::memory:');

        $gateway = new class($schemaOperations) implements OrmMigrationGatewayInterface {
            public function __construct(private readonly int $operations)
            {
            }

            public function inspect(string $connection): SchemaSyncStatus
            {
                return new SchemaSyncStatus($this->operations === 0, $this->operations, 0, 'test stub');
            }

            public function synchronize(string $connection, bool $allowDestructive = false, bool $dryRun = false): SchemaSyncResult
            {
                return new SchemaSyncResult($this->operations, 0, $dryRun, 'test stub');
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
                discovery: new DataPatchDiscovery(new ClassDiscovery()),
                dagBuilder: new DagBuilder(),
                journal: new JournalRepository($db),
                adapter: $db,
                compatibilityChecker: new SchemaCompatibilityChecker(new LiveSchemaInspector($db)),
                semitexaVersion: null,
            ),
            migrationGateway: $gateway,
            connection: 'default',
            projectRoot: $this->projectRoot,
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
