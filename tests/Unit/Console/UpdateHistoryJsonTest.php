<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Exception\ConnectionLostException;
use Semitexa\Update\Application\Console\Command\UpdateHistoryCommand;
use Semitexa\Update\Application\Service\RunJournalRepository;
use Semitexa\Update\Application\Service\UpdateRunnerFactory;
use Semitexa\Update\Domain\Enum\RunOutcome;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `update:history --json` answers in the envelope of the other update
 * commands: data.runs (newest first), data.run for --id, and outcome
 * failed, exit 1, when the run is not there or the journal cannot be read.
 */
final class UpdateHistoryJsonTest extends TestCase
{
    #[Test]
    public function the_runs_come_in_one_envelope_newest_first(): void
    {
        $journal = new RunJournalRepository(new SqliteAdapter('sqlite::memory:'));
        $first = $journal->begin(RunJournalRepository::KIND_UPDATE, 'cli', '2026.12.11.2245');
        $journal->finish($first, RunOutcome::Success, null, [['name' => 'composer', 'success' => true]], ['semitexa/core' => ['from' => '1.0.0', 'to' => '1.1.0']], 2, null);
        usleep(2000);
        $second = $journal->begin(RunJournalRepository::KIND_AUTO_DEPLOY, null, null);
        $journal->finish($second, RunOutcome::Failed, 'schema', [], [], 0, 'duplicate column');

        [$exit, $report] = $this->history($journal, ['--json' => true]);

        self::assertSame(0, $exit);
        self::assertSame(['schema_version', 'command', 'outcome', 'data'], array_keys($report));
        self::assertSame(['update:history', 'ok'], [$report['command'], $report['outcome']]);
        $runs = $report['data']['runs'] ?? [];
        self::assertSame([$second, $first], array_column($runs, 'id'));
        $run = $runs[1];
        self::assertSame(
            ['id', 'kind', 'actor', 'updater_version', 'outcome', 'failed_stage', 'stages', 'package_deltas', 'patches_applied', 'error', 'started_at', 'completed_at', 'duration_ms'],
            array_keys($run),
        );
        self::assertSame(['update', 'cli', 'success', 2], [$run['kind'], $run['actor'], $run['outcome'], $run['patches_applied']]);
        self::assertSame(['semitexa/core' => ['from' => '1.0.0', 'to' => '1.1.0']], $run['package_deltas']);
        self::assertSame(['failed', 'schema', 'duplicate column'], [$runs[0]['outcome'], $runs[0]['failed_stage'], $runs[0]['error']]);

        [$exit, $one] = $this->history($journal, ['--json' => true, '--id' => $first]);
        self::assertSame(0, $exit);
        self::assertSame($run, $one['data']['run'] ?? null);
    }

    #[Test]
    public function an_empty_journal_has_no_runs(): void
    {
        [$exit, $report] = $this->history(new RunJournalRepository(new SqliteAdapter('sqlite::memory:')), ['--json' => true]);

        self::assertSame(0, $exit);
        self::assertSame(['runs' => []], $report['data']);
    }

    #[Test]
    public function a_run_not_found_and_an_unreadable_journal_answer_failed(): void
    {
        [$exit, $report] = $this->history(new RunJournalRepository(new SqliteAdapter('sqlite::memory:')), ['--json' => true, '--id' => 'nope']);
        self::assertSame(1, $exit);
        self::assertSame(['schema_version' => 1, 'command' => 'update:history', 'outcome' => 'failed', 'data' => ['error' => 'No run with id "nope" in the journal.']], $report);

        [$exit, $report] = $this->history(new \PDOException('SQLSTATE[HY000] [2002] Connection refused'), ['--json' => true]);
        self::assertSame(1, $exit);
        self::assertSame(['error' => 'SQLSTATE[HY000] [2002] Connection refused'], $report['data']);

        // The ORM's classified failure (a connection lost twice) is a DatabaseException, not a PDOException.
        [$exit, $report] = $this->history(new ConnectionLostException('MySQL server has gone away'), ['--json' => true]);
        self::assertSame(1, $exit);
        self::assertSame(['failed', ['error' => 'MySQL server has gone away']], [$report['outcome'], $report['data']]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{int, array{schema_version: int, command: string, outcome: string, data: array{runs?: list<array<string, mixed>>, run?: array<string, mixed>, error?: string}}}
     */
    private function history(RunJournalRepository|\Throwable $journal, array $input): array
    {
        $factory = new class ($journal) extends UpdateRunnerFactory {
            public function __construct(private readonly RunJournalRepository|\Throwable $journal)
            {
            }

            public function runJournal(string $connection = 'default'): RunJournalRepository
            {
                return $this->journal instanceof \Throwable ? throw $this->journal : $this->journal;
            }
        };
        $command = (new \ReflectionClass(UpdateHistoryCommand::class))->newInstanceWithoutConstructor();
        (new \ReflectionMethod(\Symfony\Component\Console\Command\Command::class, '__construct'))->invoke($command, 'update:history');
        (new \ReflectionProperty(UpdateHistoryCommand::class, 'runnerFactory'))->setValue($command, $factory);
        $tester = new CommandTester($command);
        $exit = $tester->execute($input);
        /** @var array{schema_version: int, command: string, outcome: string, data: array{runs?: list<array<string, mixed>>, run?: array<string, mixed>, error?: string}} $report */
        $report = json_decode(trim($tester->getDisplay()), true, flags: JSON_THROW_ON_ERROR);

        return [$exit, $report];
    }
}
