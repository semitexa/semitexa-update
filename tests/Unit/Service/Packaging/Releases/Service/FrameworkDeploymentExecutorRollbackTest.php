<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\Service\Packaging\Releases\Service;

use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Update\Application\Service\Packaging\Releases\Service\FrameworkDeploymentExecutor;
use Semitexa\Update\Application\Service\Packaging\Releases\Support\DeploymentLogWriter;
use Semitexa\Update\Application\Service\RunJournalRepository;
use Semitexa\Update\Application\Service\UpdateLock;
use Semitexa\Update\Domain\Enum\RunOutcome;
use Semitexa\Update\Domain\Model\DeploymentConfig;
use Semitexa\Update\Domain\Model\DeploymentPlan;
use Semitexa\Update\Domain\Model\PackageUpdate;

/**
 * Partial-failure semantics of the auto-deploy executor: when a step after
 * `composer update` changed something fails (or composer itself, after
 * rewriting the lock), the pre-update composer state is
 * restored (files + vendor reinstall), the failure is journaled, and the
 * shared update lock is released.
 */
final class FrameworkDeploymentExecutorRollbackTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/semitexa-deploy-' . bin2hex(random_bytes(8));
        mkdir($this->projectRoot . '/vendor/bin', 0777, true);
        file_put_contents($this->projectRoot . '/composer.json', '{"require":{"semitexa/core":">=1.0.0"}}');
        file_put_contents($this->projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"1.0.0"}]}');
        file_put_contents($this->projectRoot . '/vendor/bin/semitexa', "#!/bin/sh\nexit 0\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->projectRoot));
    }

    public function testFailureAfterComposerUpdateRestoresStateAndJournalsFailed(): void
    {
        $db = new SqliteAdapter('sqlite::memory:');
        $journal = new RunJournalRepository($db);

        $runner = function (string $command, string $projectRoot): void {
            if (str_contains($command, ' update ')) {
                // Simulate composer update mutating the dependency state.
                file_put_contents($projectRoot . '/composer.json', '{"require":{"semitexa/core":"2.0.0"}}');
                file_put_contents($projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"2.0.0"}]}');
                return;
            }
            if (str_contains($command, 'orm:sync')) {
                throw new \RuntimeException('orm:sync exploded');
            }
            // composer install (rollback), cache:clear, restart: succeed.
        };

        $executor = new FrameworkDeploymentExecutor(
            new DeploymentLogWriter(),
            $journal,
            new UpdateLock($this->projectRoot),
            \Closure::fromCallable($runner),
        );

        $result = $executor->execute($this->projectRoot, $this->plan(restartCommand: 'restart-the-stack'));

        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('orm:sync exploded', (string) $result['reason']);
        self::assertStringStartsWith('performed', (string) $result['rollback']);
        self::assertStringContainsString(
            '1.0.0',
            (string) file_get_contents($this->projectRoot . '/composer.json'),
            'composer.json must be restored to the pre-update pin.',
        );

        $records = $journal->findRecent();
        self::assertCount(1, $records);
        self::assertSame(RunOutcome::Failed, $records[0]->outcome);
        self::assertSame(
            ['semitexa/core' => ['from' => '1.0.0', 'to' => '2.0.0']],
            $records[0]->packageDeltas,
        );

        $lock = new UpdateLock($this->projectRoot);
        self::assertTrue($lock->acquire('test'), 'Lock must be released after a failed deploy.');
        $lock->release();
    }

    public function testSuccessfulDeployJournalsSuccessWithDeltas(): void
    {
        $db = new SqliteAdapter('sqlite::memory:');
        $journal = new RunJournalRepository($db);

        $executor = new FrameworkDeploymentExecutor(
            new DeploymentLogWriter(),
            $journal,
            new UpdateLock($this->projectRoot),
            static function (string $command, string $projectRoot): void {
                // Every step succeeds; composer installs 2.0.0.
                if (str_contains($command, ' update ')) {
                    file_put_contents($projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"2.0.0"}]}');
                    @mkdir($projectRoot . '/vendor/composer', 0777, true);
                    file_put_contents($projectRoot . '/vendor/composer/installed.json', '{"packages":[{"name":"semitexa/core","version":"2.0.0"}],"dev":false}');
                }
            },
        );

        $result = $executor->execute($this->projectRoot, $this->plan());

        self::assertSame('updated', $result['status']);
        self::assertArrayNotHasKey('rollback', $result);
        self::assertStringContainsString('recorded run', (string) $result['run_journal']);

        $records = $journal->findRecent();
        self::assertCount(1, $records);
        self::assertSame(RunOutcome::Success, $records[0]->outcome);
        self::assertSame('auto-deploy', $records[0]->kind);
        self::assertSame(['semitexa/core' => ['from' => '1.0.0', 'to' => '2.0.0']], $records[0]->packageDeltas);
    }

    /** A constraint held the package back: the journal says it did not move. */
    public function testAPackageComposerHeldBackIsNotJournalledAsMoved(): void
    {
        $journal = new RunJournalRepository(new SqliteAdapter('sqlite::memory:'));
        $executor = new FrameworkDeploymentExecutor(
            new DeploymentLogWriter(),
            $journal,
            new UpdateLock($this->projectRoot),
            static function (string $command, string $projectRoot): void {
                if (str_contains($command, ' update ')) {
                    // A third-party package moved; semitexa/core stayed.
                    file_put_contents($projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"1.0.0"},{"name":"psr/log","version":"3.0.2"}]}');
                    @mkdir($projectRoot . '/vendor/composer', 0777, true);
                    file_put_contents($projectRoot . '/vendor/composer/installed.json', '{"packages":[{"name":"semitexa/core","version":"v1.0.0"},{"name":"psr/log","version":"3.0.2"}],"dev":false}');
                }
            },
        );

        $result = $executor->execute($this->projectRoot, $this->plan());

        self::assertSame('updated', $result['status']);
        self::assertSame('1.0.0', $result['updated_packages'][0]['deployed_version']);
        self::assertSame([], $journal->findRecent()[0]->packageDeltas);
    }

    /**
     * A project made from semitexa/ultimate pins every semitexa/* exactly:
     * composer could move nothing, yet every tick ran it and the run said
     * "updated" with versions that were never installed.
     */
    public function testAPackagePinnedAtItsInstalledVersionIsANoopWithoutComposer(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{"require":{"semitexa/core":"1.0.0"}}');
        $journal = new RunJournalRepository(new SqliteAdapter('sqlite::memory:'));
        $ran = [];
        $executor = new FrameworkDeploymentExecutor(
            new DeploymentLogWriter(),
            $journal,
            new UpdateLock($this->projectRoot),
            static function (string $command, string $projectRoot) use (&$ran): void {
                $ran[] = $command;
            },
        );

        $result = $executor->execute($this->projectRoot, $this->plan());

        self::assertSame('noop', $result['status']);
        self::assertStringContainsString('pins semitexa/core', (string) $result['reason']);
        self::assertStringContainsString('bin/semitexa update', (string) $result['reason']);
        self::assertSame([], $ran, 'composer is not run when nothing can move');
        self::assertSame([], $journal->findRecent(), 'a noop tick is not a run');
    }

    /**
     * Composer ran and moved nothing (a pinned package the newer one needs
     * held it back): taken for an update, the systemd wrapper restarted the
     * app every tick.
     */
    public function testComposerThatMovedNothingIsANoopWithoutSyncOrRestart(): void
    {
        mkdir($this->projectRoot . '/vendor/composer', 0777, true);
        file_put_contents($this->projectRoot . '/vendor/composer/installed.json', '{"packages":[{"name":"semitexa/core","version":"1.0.0"}],"dev":false}');
        $journal = new RunJournalRepository(new SqliteAdapter('sqlite::memory:'));
        $ran = [];
        $executor = new FrameworkDeploymentExecutor(
            new DeploymentLogWriter(),
            $journal,
            new UpdateLock($this->projectRoot),
            static function (string $command, string $projectRoot) use (&$ran): void {
                $ran[] = $command; // composer resolves to what is there
            },
        );

        $result = $executor->execute($this->projectRoot, $this->plan());

        self::assertSame('noop', $result['status']);
        self::assertFalse($result['restart_required']);
        self::assertStringContainsString('composer installed none of them', (string) $result['reason']);
        self::assertCount(1, $ran, 'composer only: no orm:sync, cache:clear or restart');
        $record = $journal->findRecent()[0];
        self::assertSame(RunOutcome::Noop, $record->outcome);
        self::assertSame([], $record->packageDeltas);
    }

    /** A composer that failed half-way left the lock and vendor/ as it had them. */
    public function testAComposerUpdateThatFailsIsRolledBackToo(): void
    {
        $ran = [];
        $executor = new FrameworkDeploymentExecutor(
            new DeploymentLogWriter(),
            null,
            new UpdateLock($this->projectRoot),
            static function (string $command, string $projectRoot) use (&$ran): void {
                $ran[] = $command;
                if (str_contains($command, ' update ')) {
                    file_put_contents($projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"2.0.0"}]}');
                    throw new \RuntimeException('composer: network unreachable');
                }
            },
        );

        $result = $executor->execute($this->projectRoot, $this->plan(restartCommand: 'restart-the-stack'));

        self::assertSame('failed', $result['status']);
        self::assertStringStartsWith('performed', (string) $result['rollback']);
        self::assertStringContainsString('1.0.0', (string) file_get_contents($this->projectRoot . '/composer.lock'));
        self::assertTrue((bool) array_filter($ran, static fn (string $c): bool => str_contains($c, ' install ')), 'vendor/ reinstalled from the restored lock');
    }

    /**
     * Inside the app container nothing is restarted, but cache:clear has
     * reloaded the workers on the new vendor/: the health check still runs,
     * and it is what rolls a broken release back.
     */
    public function testTheHealthCheckRunsWithoutARestartAndRollsBack(): void
    {
        $plan = $this->plan();
        $plan = new DeploymentPlan(
            config: new DeploymentConfig(enabled: true, channel: 'stable', sourceMode: 'packagist', healthcheckUrl: 'http://127.0.0.1:1/never', privateRepositoryUrl: null, restartCommand: null),
            installedPackages: $plan->installedPackages,
            packageUpdates: $plan->packageUpdates,
            privateLatestVersion: null,
            selectedVersion: '2.0.0',
            updateAvailable: true,
            reason: 'test',
        );
        $ran = [];
        $executor = new FrameworkDeploymentExecutor(
            new DeploymentLogWriter(),
            null,
            new UpdateLock($this->projectRoot),
            static function (string $command, string $projectRoot) use (&$ran): void {
                $ran[] = $command;
                if (str_contains($command, ' update ')) {
                    file_put_contents($projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"2.0.0"}]}');
                }
            },
        );

        $result = $executor->execute($this->projectRoot, $plan);

        self::assertSame('failed', $result['status']);
        // Nothing restarts here: it said "performed" while the workers kept
        // the broken release. They are reloaded onto the restored vendor/,
        // and the restart is left owed for the wrapper on the host.
        self::assertStringStartsWith('partial', (string) $result['rollback']);
        self::assertTrue($result['restart_required']);
        $clears = array_values(array_filter($ran, static fn (string $c): bool => str_contains($c, 'cache:clear')));
        self::assertCount(2, $clears, 'once onto the new vendor/, once onto the restored one');
        $install = array_search(true, array_map(static fn (string $c): bool => str_contains($c, ' install '), $ran), true);
        self::assertIsInt($install);
        $clearAt = array_keys(array_filter($ran, static fn (string $c): bool => str_contains($c, 'cache:clear')));
        self::assertGreaterThan($install, $clearAt[1], 'the second cache:clear follows the reinstall');
    }

    /**
     * Production froze on 2026-11-13: core refuses a reload when a file the
     * master loaded changed, which every deploy that updates core does, and the
     * deploy's cache:clear reloaded. It clears the disk only now; the restart
     * puts the new code in.
     */
    public function testTheDeployClearsTheDiskCacheWithoutReloadingBeforeItsRestart(): void
    {
        $ran = [];
        $executor = new FrameworkDeploymentExecutor(
            new DeploymentLogWriter(),
            null,
            new UpdateLock($this->projectRoot),
            static function (string $command, string $projectRoot) use (&$ran): void {
                $ran[] = $command;
                if (str_contains($command, ' update ')) {
                    file_put_contents($projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"2.0.0"}]}');
                }
                if (str_contains($command, 'cache:clear') && !str_contains($command, '--no-reload')) {
                    throw new \RuntimeException('There is no readable record of the PHP files the master process loaded');
                }
            },
        );

        $result = $executor->execute($this->projectRoot, $this->plan(restartCommand: 'restart-the-stack'));

        self::assertSame('updated', $result['status'], (string) ($result['reason'] ?? ''));
        $clears = array_values(array_filter($ran, static fn (string $c): bool => str_contains($c, 'cache:clear')));
        self::assertCount(1, $clears);
        self::assertStringEndsWith(' --no-reload', $clears[0]);
        self::assertSame([], array_values(array_filter($ran, static fn (string $c): bool => str_contains($c, 'server:reload'))), 'the restart replaces the reload');
    }

    /** Inside the app container a refused reload leaves the restart owed, not the deploy failed. */
    public function testWithoutARestartARefusedReloadOwesTheRestart(): void
    {
        $executor = new FrameworkDeploymentExecutor(
            new DeploymentLogWriter(),
            null,
            new UpdateLock($this->projectRoot),
            static function (string $command, string $projectRoot): void {
                if (str_contains($command, ' update ')) {
                    file_put_contents($projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"2.0.0"}]}');
                }
                if (str_contains($command, 'server:reload')) {
                    // As run() throws it: the command first, the refusal after it.
                    throw new \RuntimeException("Command failed: {$command}\n [ERROR] 1 PHP file(s) the server's master process loaded changed\n Run server:restart app.");
                }
            },
        );

        $result = $executor->execute($this->projectRoot, $this->plan());

        self::assertSame('updated', $result['status'], (string) ($result['reason'] ?? ''));
        self::assertTrue($result['restart_required']);
        self::assertStringContainsString('were not reloaded either', (string) $result['restart_status']);
        self::assertStringContainsString("master process loaded changed", (string) $result['restart_status']);
    }

    /**
     * Under the systemd wrapper the restart is the wrapper's: the report told
     * the operator to make one that had already been made. The flag stays,
     * the wrapper reads it.
     */
    public function testUnderTheWrapperTheReportSaysTheWrapperRestarts(): void
    {
        $result = $this->updatingExecutor()->execute($this->projectRoot, $this->plan(), callerRestarts: true);

        self::assertSame('updated', $result['status'], self::text($result['reason'] ?? ''));
        self::assertTrue($result['restart_required'], 'the wrapper restarts on this flag');
        self::assertStringContainsString('the wrapper that started this run restarts the stack', self::text($result['restart_status']));
        self::assertStringNotContainsString('operator', self::text($result['restart_status']));
    }

    /** A manual run, or another host setup: nobody else restarts, and the report keeps saying so. */
    public function testWithoutTheWrapperTheReportStillAsksTheOperator(): void
    {
        $result = $this->updatingExecutor()->execute($this->projectRoot, $this->plan());

        self::assertSame('updated', $result['status'], self::text($result['reason'] ?? ''));
        self::assertTrue($result['restart_required']);
        self::assertSame('No restart command available; operator restart required.', $result['restart_status']);
    }

    /** A deploy rolled back in the container owes the restart too: the wrapper makes that one as well. */
    public function testARollbackUnderTheWrapperSaysTheWrapperRestarts(): void
    {
        $under = $this->updatingExecutor(failing: 'orm:sync')->execute($this->projectRoot, $this->plan(), callerRestarts: true);
        $alone = $this->updatingExecutor(failing: 'orm:sync')->execute($this->projectRoot, $this->plan());

        self::assertSame('failed', $under['status']);
        self::assertTrue($under['restart_required']);
        self::assertStringEndsWith('the wrapper that started this run restarts the stack.', self::text($under['rollback']));
        self::assertTrue($alone['restart_required']);
        self::assertStringEndsWith('a restart is still required.', self::text($alone['rollback']));
    }

    /**
     * The reload after a rollback refused: the detail stays, and who makes
     * the restart is still the wrapper under it ("restart required" told the
     * operator to make it).
     */
    public function testARollbackWhoseReloadFailedStillNamesWhoRestarts(): void
    {
        $under = $this->updatingExecutor(failing: 'orm:sync', failingReload: true)->execute($this->projectRoot, $this->plan(), callerRestarts: true);
        $alone = $this->updatingExecutor(failing: 'orm:sync', failingReload: true)->execute($this->projectRoot, $this->plan());

        self::assertTrue($under['restart_required']);
        self::assertSame('partial: dependency state restored, but the workers still run the new code — the wrapper that started this run restarts the stack: reload refused', self::text($under['rollback']));
        self::assertTrue($alone['restart_required']);
        self::assertSame('partial: dependency state restored, but the workers still run the new code — restart required: reload refused', self::text($alone['rollback']));
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private function updatingExecutor(?string $failing = null, bool $failingReload = false): FrameworkDeploymentExecutor
    {
        return new FrameworkDeploymentExecutor(
            new DeploymentLogWriter(),
            null,
            new UpdateLock($this->projectRoot),
            static function (string $command, string $projectRoot) use ($failing, $failingReload): void {
                if (str_contains($command, ' update ')) {
                    file_put_contents($projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"2.0.0"}]}');
                }
                // The rollback's cache:clear reloads the workers; the deploy's own is --no-reload.
                if ($failingReload && str_contains($command, 'cache:clear') && !str_contains($command, '--no-reload')) {
                    throw new \RuntimeException('reload refused');
                }
                if ($failing !== null && str_contains($command, $failing)) {
                    throw new \RuntimeException($failing . ' exploded');
                }
            },
        );
    }

    /**
     * A rollback whose composer install failed leaves vendor/ half-written:
     * restarting onto it took the site from the old code still in memory to
     * none. It owes no restart; the operator steps in.
     */
    public function testAFailedRollbackOwesNoRestart(): void
    {
        $executor = new FrameworkDeploymentExecutor(
            new DeploymentLogWriter(),
            null,
            new UpdateLock($this->projectRoot),
            static function (string $command, string $projectRoot): void {
                if (str_contains($command, ' update ')) {
                    file_put_contents($projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"2.0.0"}]}');
                    throw new \RuntimeException('composer: disk full');
                }
                if (str_contains($command, ' install ')) {
                    throw new \RuntimeException('composer: disk full');
                }
            },
        );

        $result = $executor->execute($this->projectRoot, $this->plan());

        self::assertStringStartsWith('FAILED', (string) $result['rollback']);
        self::assertFalse($result['restart_required']);
    }

    /**
     * A lock already ahead of vendor/, or --no-dev removing packages: the
     * install half-changes vendor/ and leaves the lock as it was. Judged by
     * the lock alone, that was "not needed".
     */
    public function testAComposerThatChangedVendorButNotTheLockIsRolledBack(): void
    {
        mkdir($this->projectRoot . '/vendor/composer', 0777, true);
        file_put_contents($this->projectRoot . '/vendor/composer/installed.json', '{"packages":[{"name":"semitexa/core","version":"1.0.0"}]}');
        $ran = [];
        $executor = new FrameworkDeploymentExecutor(
            new DeploymentLogWriter(),
            null,
            new UpdateLock($this->projectRoot),
            static function (string $command, string $projectRoot) use (&$ran): void {
                $ran[] = $command;
                if (str_contains($command, ' update ')) {
                    file_put_contents($projectRoot . '/vendor/composer/installed.json', '{"packages":[]}');
                    throw new \RuntimeException('composer: disk full');
                }
            },
        );

        $result = $executor->execute($this->projectRoot, $this->plan(restartCommand: 'restart-the-stack'));

        self::assertSame('failed', $result['status']);
        self::assertStringStartsWith('performed', (string) $result['rollback']);
        self::assertTrue((bool) array_filter($ran, static fn (string $c): bool => str_contains($c, ' install ')), 'vendor/ reinstalled from the lock');
    }

    /**
     * Packagist unreachable, a token expired: composer fails before it
     * changes anything. A rollback there restarted the app every tick.
     */
    public function testAComposerThatFailedBeforeChangingTheLockIsNotRolledBack(): void
    {
        $ran = [];
        $executor = new FrameworkDeploymentExecutor(
            new DeploymentLogWriter(),
            null,
            new UpdateLock($this->projectRoot),
            static function (string $command, string $projectRoot) use (&$ran): void {
                $ran[] = $command;
                if (str_contains($command, ' update ')) {
                    throw new \RuntimeException('composer: could not resolve host');
                }
            },
        );

        $result = $executor->execute($this->projectRoot, $this->plan());

        self::assertSame('failed', $result['status']);
        self::assertStringStartsWith('not needed', (string) $result['rollback']);
        self::assertCount(1, $ran, 'no composer install, no restart');
    }

    /**
     * The wrapper's health check after its restart is the one a broken
     * release fails, and by then the deploy process and its in-memory
     * snapshot were gone: nothing could go back. The deploy keeps it on disk.
     */
    public function testAHealthyDeployKeepsTheStateItReplacedForALaterRollback(): void
    {
        $ran = [];
        $deploy = new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), self::composerInstalling2($ran));

        $result = $deploy->execute($this->projectRoot, $this->plan());

        self::assertSame('updated', $result['status']);
        self::assertSame('kept', $result['rollback_snapshot']);

        $ran = [];
        $rollback = (new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), static function (string $command) use (&$ran): void {
            $ran[] = $command;
        }))->rollbackLastDeploy($this->projectRoot);

        self::assertSame('rolled_back', $rollback['status'], (string) $rollback['reason']);
        self::assertTrue($rollback['restart_required'], 'nothing restarts here: the wrapper owes the restart');
        // Since when and what: the report names the deploy it backed out.
        self::assertIsString($rollback['deployed_at'] ?? null);
        self::assertNotFalse(strtotime($rollback['deployed_at']));
        self::assertSame(['semitexa/core' => '2.0.0'], $rollback['backed_out'] ?? null);
        self::assertStringContainsString('1.0.0', (string) file_get_contents($this->projectRoot . '/composer.lock'));
        self::assertStringContainsString('>=1.0.0', (string) file_get_contents($this->projectRoot . '/composer.json'));
        self::assertTrue((bool) array_filter($ran, static fn (string $c): bool => str_contains($c, ' install ')), 'vendor/ reinstalled from the restored lock');

        $again = (new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), static function (): void {}))
            ->rollbackLastDeploy($this->projectRoot);
        self::assertSame('nothing', $again['status'], 'a rollback is used once');
    }

    /**
     * vendor/ back on 1.0.0 makes 2.0.0 "newer" again: every tick deployed
     * it, restarted, failed the wrapper's check and rolled back.
     */
    public function testTheReleasesARollbackBackedOutAreNotDeployedAgain(): void
    {
        $ran = [];
        $deploy = new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), self::composerInstalling2($ran));
        self::assertSame('updated', $deploy->execute($this->projectRoot, $this->plan())['status']);
        $rollback = (new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), static function (): void {}))
            ->rollbackLastDeploy($this->projectRoot);
        self::assertSame('rolled_back', $rollback['status']);

        $ran = [];
        $result = $deploy->execute($this->projectRoot, $this->plan());

        self::assertSame('noop', $result['status']);
        self::assertStringContainsString('rolled back', (string) $result['reason']);
        self::assertSame([], $ran, 'composer not run');

        self::assertSame('updated', $deploy->execute($this->projectRoot, $this->plan(latest: '2.0.1'))['status'], 'a newer release is deployed');
    }

    /**
     * REGRESSION (review). Inside the app container nothing restarts, and the
     * deploy's own health check is the one a broken release fails: it rolled
     * back and recorded nothing, so every tick deployed the same release,
     * failed and rolled back again.
     */
    public function testAReleaseThatFailedTheHealthCheckInProcessIsNotDeployedAgain(): void
    {
        $plan = $this->plan();
        $plan = new DeploymentPlan(
            config: new DeploymentConfig(enabled: true, channel: 'stable', sourceMode: 'packagist', healthcheckUrl: 'http://127.0.0.1:1/never', privateRepositoryUrl: null, restartCommand: null),
            installedPackages: $plan->installedPackages,
            packageUpdates: $plan->packageUpdates,
            privateLatestVersion: null,
            selectedVersion: '2.0.0',
            updateAvailable: true,
            reason: 'test',
        );
        $ran = [];
        $deploy = new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), self::composerInstalling2($ran));

        $failed = $deploy->execute($this->projectRoot, $plan);
        self::assertSame('failed', $failed['status']);
        self::assertSame('recorded', $failed['rejected']);
        $rejected = json_decode((string) file_get_contents($this->projectRoot . '/var/update/rollback/rejected.json'), true);
        self::assertIsArray($rejected);
        self::assertSame(['semitexa/core' => '2.0.0'], $rejected['installed']);

        $ran = [];
        $again = $deploy->execute($this->projectRoot, $plan);

        self::assertSame('noop', $again['status']);
        self::assertSame([], $ran, 'composer not run');
    }

    /**
     * REGRESSION (review). 1.0.0 -> 2.0.0 is kept; 2.0.0 -> 3.0.0 fails its
     * health check in process and is rejected, leaving 2.0.0's state kept;
     * rolling that back too renamed 2.0.0's marker over 3.0.0's rejection,
     * and the next tick deployed the broken 3.0.0 again.
     */
    public function testRollingBackAnEarlierDeployKeepsALaterRejection(): void
    {
        $ran = [];
        $installing = static function (string $version) use (&$ran): \Closure {
            return static function (string $command, string $projectRoot) use (&$ran, $version): void {
                $ran[] = $command;
                // update resolves a new lock; install (the rollback's) puts
                // vendor/ back on the lock the rollback restored.
                if (str_contains($command, ' update ')) {
                    file_put_contents($projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"' . $version . '"}]}');
                }
                if (str_contains($command, ' update ') || str_contains($command, ' install ')) {
                    @mkdir($projectRoot . '/vendor/composer', 0777, true);
                    file_put_contents($projectRoot . '/vendor/composer/installed.json', '{"packages":[{"name":"semitexa/core","version":"' . $version . '"}],"dev":false}');
                }
            };
        };
        $to2 = new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), $installing('2.0.0'));
        self::assertSame('updated', $to2->execute($this->projectRoot, $this->plan())['status']);

        $unhealthy = $this->plan(latest: '3.0.0');
        $unhealthy = new DeploymentPlan(
            config: new DeploymentConfig(enabled: true, channel: 'stable', sourceMode: 'packagist', healthcheckUrl: 'http://127.0.0.1:1/never', privateRepositoryUrl: null, restartCommand: null),
            installedPackages: ['semitexa/core' => '2.0.0'],
            packageUpdates: $unhealthy->packageUpdates,
            privateLatestVersion: null,
            selectedVersion: '3.0.0',
            updateAvailable: true,
            reason: 'test',
        );
        // The rollback's composer install puts vendor/ back on 2.0.0.
        $to3 = new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), static function (string $command, string $projectRoot) use ($installing): void {
            $installing(str_contains($command, ' update ') ? '3.0.0' : '2.0.0')($command, $projectRoot);
        });
        self::assertSame('recorded', $to3->execute($this->projectRoot, $unhealthy)['rejected']);
        $vendor = json_decode((string) file_get_contents($this->projectRoot . '/vendor/composer/installed.json'), true);
        self::assertSame('2.0.0', is_array($vendor) ? $vendor['packages'][0]['version'] : null, 'vendor/ back on 2.0.0');

        $rollback = (new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), static function (): void {}))
            ->rollbackLastDeploy($this->projectRoot);
        self::assertSame(['rolled_back', 'recorded'], [$rollback['status'], $rollback['rejected']]);

        $rejected = json_decode((string) file_get_contents($this->projectRoot . '/var/update/rollback/rejected.json'), true);
        self::assertSame(['semitexa/core' => '3.0.0'], is_array($rejected) ? $rejected['installed'] : null, 'the higher of the two rejected releases');
        $ran = [];
        $again = $to3->execute($this->projectRoot, $this->plan(latest: '3.0.0'));
        self::assertSame('noop', $again['status']);
        self::assertSame([], $ran, 'composer not run');
    }

    /**
     * 2.0.0 is rejected first, then 3.0.0 fails its health check in process:
     * the record holds 3.0.0. Keeping the first version recorded would let
     * rejects() see 3.0.0 as newer than every broken release, and the next
     * tick would deploy it again.
     */
    public function testAHigherFailedReleaseReplacesALowerRejection(): void
    {
        $ran = [];
        $deploy = new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), self::composerInstalling2($ran));
        self::assertSame('updated', $deploy->execute($this->projectRoot, $this->plan())['status']);
        // Each rollback's composer install puts vendor/ back on the lock it restored.
        $rollback = (new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), self::installingTheLock(...)))
            ->rollbackLastDeploy($this->projectRoot);
        self::assertSame(['rolled_back', 'recorded'], [$rollback['status'], $rollback['rejected']]);
        self::assertSame('1.0.0', $this->vendorVersion(), 'vendor/ back on 1.0.0');
        $rejected = json_decode((string) file_get_contents($this->projectRoot . '/var/update/rollback/rejected.json'), true);
        self::assertSame(['semitexa/core' => '2.0.0'], is_array($rejected) ? $rejected['installed'] : null);

        $offered = $this->plan(latest: '3.0.0');
        $unhealthy = new DeploymentPlan(
            config: new DeploymentConfig(enabled: true, channel: 'stable', sourceMode: 'packagist', healthcheckUrl: 'http://127.0.0.1:1/never', privateRepositoryUrl: null, restartCommand: null),
            installedPackages: $offered->installedPackages,
            packageUpdates: $offered->packageUpdates,
            privateLatestVersion: null,
            selectedVersion: '3.0.0',
            updateAvailable: true,
            reason: 'test',
        );
        $to3 = new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), static function (string $command, string $projectRoot) use (&$ran): void {
            $ran[] = $command;
            if (str_contains($command, ' update ')) {
                file_put_contents($projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"3.0.0"}]}');
                @mkdir($projectRoot . '/vendor/composer', 0777, true);
                file_put_contents($projectRoot . '/vendor/composer/installed.json', '{"packages":[{"name":"semitexa/core","version":"3.0.0"}],"dev":false}');
            }
            self::installingTheLock($command, $projectRoot);
        });
        $failed = $to3->execute($this->projectRoot, $unhealthy);
        self::assertSame(['failed', 'recorded'], [$failed['status'], $failed['rejected']]);
        self::assertSame('1.0.0', $this->vendorVersion(), 'the failed 3.0.0 is rolled back to 1.0.0, not to 2.0.0');

        $rejected = json_decode((string) file_get_contents($this->projectRoot . '/var/update/rollback/rejected.json'), true);
        self::assertSame(['semitexa/core' => '3.0.0'], is_array($rejected) ? $rejected['installed'] : null);
        $ran = [];
        self::assertSame('noop', $to3->execute($this->projectRoot, $offered)['status']);
        self::assertSame([], $ran, 'composer not run');
    }

    /** A step that may pass on the next tick (orm:sync with the database down) rejects nothing. */
    public function testAFailureOtherThanTheHealthCheckRejectsNothing(): void
    {
        $ran = [];
        $installing = self::composerInstalling2($ran);
        $deploy = new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), static function (string $command, string $projectRoot) use ($installing): void {
            $installing($command, $projectRoot);
            if (str_contains($command, 'orm:sync')) {
                throw new \RuntimeException('database unreachable');
            }
        });

        $result = $deploy->execute($this->projectRoot, $this->plan());

        self::assertSame('failed', $result['status']);
        self::assertArrayNotHasKey('rejected', $result);
        self::assertFileDoesNotExist($this->projectRoot . '/var/update/rollback/rejected.json');
    }

    /** A Packagist lookup that timed out leaves a package off the plan; composer still installs it. */
    public function testARejectionHoldsWhenThePlanListsFewerPackages(): void
    {
        $ran = [];
        $deploy = new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), static function (string $command, string $projectRoot) use (&$ran): void {
            $ran[] = $command;
            if (str_contains($command, ' update ')) {
                file_put_contents($projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"2.0.0"},{"name":"semitexa/orm","version":"2.0.0"}]}');
                @mkdir($projectRoot . '/vendor/composer', 0777, true);
                file_put_contents($projectRoot . '/vendor/composer/installed.json', '{"packages":[{"name":"semitexa/core","version":"2.0.0"},{"name":"semitexa/orm","version":"2.0.0"}],"dev":false}');
            }
        });
        self::assertSame('updated', $deploy->execute($this->projectRoot, $this->plan())['status']);
        (new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), static function (): void {}))
            ->rollbackLastDeploy($this->projectRoot);

        $ran = [];
        self::assertSame('noop', $deploy->execute($this->projectRoot, $this->plan())['status']);
        self::assertSame([], $ran);

        unlink($this->projectRoot . '/var/update/rollback/rejected.json');
        self::assertSame('updated', $deploy->execute($this->projectRoot, $this->plan())['status'], 'deleting the marker tries them again');
    }

    /** Anything that changed composer.lock since: putting the old one back would undo that too. */
    public function testALockChangedSinceTheDeployIsNotRolledBack(): void
    {
        $ran = [];
        $deploy = new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), self::composerInstalling2($ran));
        self::assertSame('updated', $deploy->execute($this->projectRoot, $this->plan())['status']);
        file_put_contents($this->projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"3.0.0"}]}');

        $ran = [];
        $result = (new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), static function (string $command) use (&$ran): void {
            $ran[] = $command;
        }))->rollbackLastDeploy($this->projectRoot);

        self::assertSame('nothing', $result['status']);
        self::assertSame([], $ran);
        self::assertStringContainsString('3.0.0', (string) file_get_contents($this->projectRoot . '/composer.lock'));
    }

    /** A kept lock that went missing must not read as "there was none" and delete the project's. */
    public function testAKeptLockThatWentMissingRollsNothingBack(): void
    {
        $ran = [];
        $deploy = new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), self::composerInstalling2($ran));
        self::assertSame('updated', $deploy->execute($this->projectRoot, $this->plan())['status']);
        unlink($this->projectRoot . '/var/update/rollback/composer.lock');

        $result = (new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), static function (): void {}))
            ->rollbackLastDeploy($this->projectRoot);

        self::assertSame('nothing', $result['status']);
        self::assertFileExists($this->projectRoot . '/composer.lock');
    }

    public function testARollbackWhileAnUpdateRunsIsRefused(): void
    {
        $ran = [];
        $deploy = new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), self::composerInstalling2($ran));
        self::assertSame('updated', $deploy->execute($this->projectRoot, $this->plan())['status']);
        $held = new UpdateLock($this->projectRoot);
        self::assertTrue($held->acquire('test'));

        try {
            $result = (new FrameworkDeploymentExecutor(new DeploymentLogWriter(), null, new UpdateLock($this->projectRoot), static function (): void {}))
                ->rollbackLastDeploy($this->projectRoot);
        } finally {
            $held->release();
        }

        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('2.0.0', (string) file_get_contents($this->projectRoot . '/composer.lock'));
    }

    /** @param list<string> $ran */
    private static function composerInstalling2(array &$ran): \Closure
    {
        return static function (string $command, string $projectRoot) use (&$ran): void {
            $ran[] = $command;
            if (str_contains($command, ' update ')) {
                file_put_contents($projectRoot . '/composer.lock', '{"packages":[{"name":"semitexa/core","version":"2.0.0"}]}');
                @mkdir($projectRoot . '/vendor/composer', 0777, true);
                file_put_contents($projectRoot . '/vendor/composer/installed.json', '{"packages":[{"name":"semitexa/core","version":"2.0.0"}],"dev":false}');
            }
        };
    }

    /** composer install: vendor/ becomes what composer.lock says. */
    private static function installingTheLock(string $command, string $projectRoot): void
    {
        if (!str_contains($command, ' install ')) {
            return;
        }
        $lock = json_decode((string) file_get_contents($projectRoot . '/composer.lock'), true);
        $version = is_array($lock) ? $lock['packages'][0]['version'] : null;
        @mkdir($projectRoot . '/vendor/composer', 0777, true);
        file_put_contents($projectRoot . '/vendor/composer/installed.json', (string) json_encode(['packages' => [['name' => 'semitexa/core', 'version' => $version]], 'dev' => false]));
    }

    private function vendorVersion(): ?string
    {
        $vendor = json_decode((string) file_get_contents($this->projectRoot . '/vendor/composer/installed.json'), true);

        return is_array($vendor) ? $vendor['packages'][0]['version'] : null;
    }

    private function plan(?string $restartCommand = null, string $latest = '2.0.0'): DeploymentPlan
    {
        return new DeploymentPlan(
            config: new DeploymentConfig(
                enabled: true,
                channel: 'stable',
                sourceMode: 'packagist',
                healthcheckUrl: null,
                privateRepositoryUrl: null,
                restartCommand: $restartCommand,
            ),
            installedPackages: ['semitexa/core' => '1.0.0'],
            packageUpdates: [
                new PackageUpdate(
                    packageName: 'semitexa/core',
                    installedVersion: '1.0.0',
                    latestVersion: $latest,
                    source: 'packagist',
                ),
            ],
            privateLatestVersion: null,
            selectedVersion: $latest,
            updateAvailable: true,
            reason: 'test',
        );
    }
}
