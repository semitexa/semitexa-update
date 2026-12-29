<?php

declare(strict_types=1);

namespace Semitexa\Update\Domain\Model;

/**
 * Outcome of OrmMigrationGatewayInterface::synchronize().
 *
 * `executedOperations` is the count the ORM reports after running its plan;
 * `dryRun = true` indicates no DDL was issued, and `plannedOperations` counts what would have run. `summary` carries the human-readable
 * recap the operator-facing CLI surfaces (e.g. "Executed 3 operation(s).").
 */
final readonly class SchemaSyncResult
{
    /** @param list<string> $refused under a dry run: the changes this database cannot make, for which the run would refuse all of them */
    public function __construct(
        public int $executedOperations,
        public int $skippedDestructive,
        public bool $dryRun,
        public string $summary,
        /** Under a dry run: the operations the run would execute, which `executedOperations` (0) does not say. */
        public int $plannedOperations = 0,
        public array $refused = [],
    ) {
    }
}
