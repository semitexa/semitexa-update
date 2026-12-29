<?php

declare(strict_types=1);

namespace Semitexa\Update\Application\Service;

use Semitexa\Update\Domain\Contract\OrmMigrationGatewayInterface;

use Semitexa\Update\Domain\Model\SchemaSyncStatus;

use Semitexa\Update\Domain\Model\SchemaSyncResult;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Orm\Application\Service\Sync\SchemaSyncLock;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\OrmManager;
use Semitexa\Update\Exception\UpdateException;
use Throwable;

/**
 * The only place in semitexa-update that touches the ORM's public API. All schema
 * inspection and synchronization goes through here; the rest of Update treats the
 * ORM as a black box behind OrmMigrationGatewayInterface.
 *
 * If ORM ever exposes a richer migration façade, this class is the single point
 * of adaptation.
 */
#[AsService]
#[SatisfiesServiceContract(of: OrmMigrationGatewayInterface::class)]
final class DefaultOrmMigrationGateway implements OrmMigrationGatewayInterface
{
    #[InjectAsReadonly]
    protected ConnectionRegistry $connections;

    public function inspect(string $connection): SchemaSyncStatus
    {
        try {
            $orm = $this->connections->manager($connection);
            $codeSchema = self::collectOrRefuse($orm);
            $diff = $orm->getSchemaComparator()->compare($codeSchema);

            if ($diff->isEmpty()) {
                return new SchemaSyncStatus(
                    inSync: true,
                    pendingOperations: 0,
                    destructiveOperations: 0,
                    summary: 'Database is up to date.',
                );
            }

            $plan = $orm->getSyncEngine()->buildPlan($diff);
            $safe = $plan->getSafeOperations();
            $destructive = $plan->getDestructiveOperations();

            return new SchemaSyncStatus(
                // What the code no longer has is a difference, and nothing the sync would run: the summary names it.
                inSync: $plan->isEmpty(),
                pendingOperations: count($safe) + count($destructive),
                destructiveOperations: count($destructive),
                summary: $plan->getSummary(),
            );
        } catch (UpdateException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new UpdateException(
                'OrmMigrationGateway::inspect failed: ' . $e->getMessage(),
                0,
                $e,
            );
        }
    }

    public function synchronize(
        string $connection,
        bool $allowDestructive = false,
        bool $dryRun = false,
    ): SchemaSyncResult {
        try {
            $orm = $this->connections->manager($connection);
            // Before the lock and before any DDL, as orm:sync refuses.
            $codeSchema = self::collectOrRefuse($orm);

            // Compare, plan and apply under the schema lock: nodes updating
            // together must not run the same DDL twice. A dry run takes none.
            $cycle = fn (): SchemaSyncResult => $this->compareAndApply($orm, $codeSchema, $allowDestructive, $dryRun);

            return $dryRun ? $cycle() : (new SchemaSyncLock($orm))->run($cycle);
        } catch (UpdateException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new UpdateException(
                'OrmMigrationGateway::synchronize failed: ' . $e->getMessage(),
                0,
                $e,
            );
        }
    }

    /**
     * The schema the code declares, or a refusal naming every error the
     * collector found, as orm:sync refuses. A class that carries #[FromTable]
     * but cannot be loaded is left out of the schema it returns, so syncing
     * past the error would plan that table as gone: marked deprecated, and
     * dropped by a later run with --allow-destructive.
     *
     * @return array<string, \Semitexa\Orm\Domain\Model\TableDefinition>
     */
    private static function collectOrRefuse(OrmManager $orm): array
    {
        $collector = $orm->getSchemaCollector();
        $codeSchema = $collector->collect();
        $errors = $collector->getErrors();
        if ($errors !== []) {
            throw new UpdateException(
                "The schema has errors, so the update syncs nothing (orm:sync refuses the same):\n - "
                . implode("\n - ", $errors),
            );
        }

        return $codeSchema;
    }

    /**
     * @param array<string, \Semitexa\Orm\Domain\Model\TableDefinition> $codeSchema
     */
    private function compareAndApply(
        OrmManager $orm,
        array $codeSchema,
        bool $allowDestructive,
        bool $dryRun,
    ): SchemaSyncResult {
        $diff = $orm->getSchemaComparator()->compare($codeSchema);

        if ($diff->isEmpty()) {
            return new SchemaSyncResult(
                executedOperations: 0,
                skippedDestructive: 0,
                dryRun: $dryRun,
                summary: 'Database is up to date. No changes needed.',
            );
        }

        $syncEngine = $orm->getSyncEngine();
        $plan = $syncEngine->buildPlan($diff);
        $destructive = count($plan->getDestructiveOperations());

        // Such a plan is refused whole, before anything of it is run.
        $refused = $dryRun ? array_map(static fn (DdlOperation $op): string => $op->description, $plan->getRefusedOperations($allowDestructive)) : [];
        if ($refused !== []) {
            return new SchemaSyncResult(
                executedOperations: 0,
                skippedDestructive: $allowDestructive ? 0 : $destructive,
                dryRun: true,
                summary: "Dry-run: the sync would refuse this plan and change nothing. {$plan->getSummary($allowDestructive)}\n - " . implode("\n - ", $refused),
                refused: $refused,
            );
        }

        if ($dryRun) {
            $totalSafe = count($plan->getSafeOperations());
            return new SchemaSyncResult(
                executedOperations: 0,
                skippedDestructive: $allowDestructive ? 0 : $destructive,
                dryRun: true,
                plannedOperations: $totalSafe + ($allowDestructive ? $destructive : 0),
                summary: sprintf(
                    'Dry-run: would execute %d safe operation(s)%s. %s',
                    $totalSafe,
                    $allowDestructive ? sprintf(' + %d destructive', $destructive) : '',
                    $plan->getSummary(),
                ),
            );
        }

        $executed = $syncEngine->execute($plan, $allowDestructive);
        $executedCount = count($executed);
        $skipped = $allowDestructive ? 0 : $destructive;

        return new SchemaSyncResult(
            executedOperations: $executedCount,
            skippedDestructive: $skipped,
            dryRun: false,
            summary: sprintf(
                'ORM applied %d operation(s)%s.',
                $executedCount,
                $skipped > 0 ? sprintf(' (%d destructive skipped — use --allow-destructive)', $skipped) : '',
            ),
        );
    }
}
