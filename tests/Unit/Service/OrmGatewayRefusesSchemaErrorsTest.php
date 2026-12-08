<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Orm\Application\Service\Schema\SchemaComparator;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Update\Application\Service\DefaultOrmMigrationGateway;
use Semitexa\Update\Exception\UpdateException;

/**
 * orm:sync refuses a schema the collector reported errors for; the update's
 * ORM stage read only the tables and went on. A #[FromTable] class that
 * cannot be loaded is left out of those tables, so the update planned its
 * table as gone. Each door refuses now, before the comparator, the schema
 * lock or any DDL.
 */
final class OrmGatewayRefusesSchemaErrorsTest extends TestCase
{
    private const GONE = 'Semitexa\Update\Tests\Unit\Service\Gone\InvoiceResource';

    #[Test]
    public function inspect_reports_the_errors_instead_of_a_plan(): void
    {
        $this->expectRefusal(fn () => self::gateway([self::GONE])->inspect('default'));
    }

    #[Test]
    public function synchronize_refuses_before_the_lock_and_any_ddl(): void
    {
        $this->expectRefusal(fn () => self::gateway([self::GONE])->synchronize('default', allowDestructive: true));
    }

    #[Test]
    public function a_dry_run_refuses_too(): void
    {
        $this->expectRefusal(fn () => self::gateway([self::GONE])->synchronize('default', dryRun: true));
    }

    #[Test]
    public function a_schema_without_errors_goes_on_to_the_database(): void
    {
        // The refusal is the errors', not every run's: with none, the gateway
        // goes on to compare, which this manager refuses to do.
        try {
            self::gateway([])->inspect('default');
            self::fail('inspect never reached the database');
        } catch (UpdateException $e) {
            self::assertStringContainsString('the database was touched', $e->getMessage());
        }
    }

    private function expectRefusal(\Closure $door): void
    {
        try {
            $door();
            self::fail('the update went on past the schema errors');
        } catch (UpdateException $e) {
            self::assertStringContainsString('The schema has errors, so the update syncs nothing', $e->getMessage());
            self::assertStringContainsString("Class '" . self::GONE . "' carries #[FromTable] but cannot be loaded.", $e->getMessage());
            self::assertStringNotContainsString('the database was touched', $e->getMessage());
        }
    }

    /** @param list<string> $fromTable what discovery finds carrying #[FromTable] */
    private static function gateway(array $fromTable): DefaultOrmMigrationGateway
    {
        $discovery = new class ($fromTable) extends ClassDiscovery {
            /** @param list<string> $fromTable */
            public function __construct(private readonly array $fromTable)
            {
            }

            public function findClassesWithAttribute(string $attributeClass): array
            {
                /** @var list<class-string> */
                return $this->fromTable;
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
        // Any step past the collector fails loudly: none may run when the schema has errors.
        $orm = new class ($discovery, new ConnectionConfig(driver: 'sqlite', sqliteMemory: true)) extends OrmManager {
            public function getSchemaComparator(): SchemaComparator
            {
                throw new \LogicException('the database was touched');
            }

            public function getAdapter(): never
            {
                throw new \LogicException('the database was touched');
            }
        };
        $registry = new ConnectionRegistry();
        $registry->register('default', $orm);

        $gateway = new DefaultOrmMigrationGateway();
        (new \ReflectionProperty(DefaultOrmMigrationGateway::class, 'connections'))->setValue($gateway, $registry);

        return $gateway;
    }
}
