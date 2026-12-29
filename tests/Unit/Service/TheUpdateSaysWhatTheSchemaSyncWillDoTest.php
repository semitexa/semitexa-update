<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Update\Application\Service\DefaultOrmMigrationGateway;
use Semitexa\Update\Exception\UpdateException;

#[FromTable(name: 'update_parcels')]
final readonly class UpdateParcels
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'note', type: MySqlType::Varchar, length: 32, nullable: true)]
        public ?string $note = null,
    ) {}
}

#[FromTable(name: 'update_parcels')]
final readonly class UpdateParcelsWithoutTheNote
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
    ) {}
}

/** SQLite gives no other default to a column that is there. */
#[FromTable(name: 'update_parcels')]
final readonly class UpdateParcelsWithADefault
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'note', type: MySqlType::Varchar, length: 32, nullable: true, default: 'none')]
        public ?string $note = 'none',
    ) {}
}

/** Another type may lose what is stored. */
#[FromTable(name: 'update_parcels')]
final readonly class UpdateParcelsCounted
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'note', type: MySqlType::Int, nullable: true)]
        public ?int $note = null,
    ) {}
}

/**
 * What the update says of the schema beforehand is what its sync does then: on a real SQLite database, where some
 * differences are left as they are and some changes cannot be made.
 */
final class TheUpdateSaysWhatTheSchemaSyncWillDoTest extends TestCase
{
    #[Test]
    public function a_schema_with_nothing_to_run_is_in_sync_and_names_what_the_code_no_longer_has(): void
    {
        $gateway = self::after(UpdateParcels::class, UpdateParcelsWithoutTheNote::class);
        $status = $gateway->inspect('default');

        self::assertTrue($status->inSync, $status->summary);
        self::assertSame(0, $status->pendingOperations);
        self::assertStringContainsString("left in the database: column 'note' of 'update_parcels'", $status->summary);
        self::assertSame(0, $gateway->synchronize('default')->executedOperations, 'and the sync runs nothing');
    }

    #[Test]
    public function a_schema_with_something_to_run_is_not_in_sync(): void
    {
        $gateway = self::after(UpdateParcelsWithoutTheNote::class, UpdateParcels::class);
        $status = $gateway->inspect('default');
        $dry = $gateway->synchronize('default', dryRun: true);

        self::assertFalse($status->inSync);
        self::assertSame(1, $status->pendingOperations);
        self::assertSame([1, []], [$dry->plannedOperations, $dry->refused]);
        self::assertSame(1, $gateway->synchronize('default')->executedOperations);
        self::assertTrue($gateway->inspect('default')->inSync);
    }

    /** It answered "would execute 1 safe operation(s)", and the update stopped on it. */
    #[Test]
    public function a_dry_run_names_the_change_that_the_run_refuses(): void
    {
        $gateway = self::after(UpdateParcels::class, UpdateParcelsWithADefault::class);
        $dry = $gateway->synchronize('default', dryRun: true);

        self::assertCount(1, $dry->refused);
        self::assertStringContainsString("Alter column 'note' in 'update_parcels'", $dry->refused[0]);
        self::assertStringContainsString('would refuse this plan and change nothing', $dry->summary);
        self::assertStringContainsString($dry->refused[0], $dry->summary);
        self::assertSame([true, 0], [$dry->dryRun, $dry->plannedOperations]);

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage($dry->refused[0]);
        $gateway->synchronize('default');
    }

    /** Behind --allow-destructive the run passes it over, so nothing is refused; with the option it is. */
    #[Test]
    public function a_dry_run_refuses_a_change_that_takes_something_away_only_where_the_run_would_make_it(): void
    {
        $gateway = self::after(UpdateParcels::class, UpdateParcelsCounted::class);

        self::assertSame([1, []], [($dry = $gateway->synchronize('default', dryRun: true))->skippedDestructive, $dry->refused]);
        self::assertSame(0, $gateway->synchronize('default')->executedOperations);
        self::assertCount(1, $gateway->synchronize('default', allowDestructive: true, dryRun: true)->refused);
        $this->expectException(UpdateException::class);
        $gateway->synchronize('default', allowDestructive: true);
    }

    /**
     * @param class-string $was the table was made of this one
     * @param class-string $is what the code declares now
     */
    private static function after(string $was, string $is): DefaultOrmMigrationGateway
    {
        $discovery = new class extends ClassDiscovery {
            /** @var class-string */
            public string $declared;

            public function findClassesWithAttribute(string $attributeClass): array
            {
                return $attributeClass === FromTable::class ? [$this->declared] : [];
            }

            public function unloadableClasses(): array
            {
                return [];
            }

            public function getClassMap(): array
            {
                return [];
            }
        };
        $registry = new ConnectionRegistry();
        $registry->register('default', new OrmManager($discovery, new ConnectionConfig(driver: 'sqlite', sqliteMemory: true)));
        $gateway = new DefaultOrmMigrationGateway();
        (new \ReflectionProperty(DefaultOrmMigrationGateway::class, 'connections'))->setValue($gateway, $registry);
        $discovery->declared = $was;
        $gateway->synchronize('default');
        $discovery->declared = $is;

        return $gateway;
    }
}
