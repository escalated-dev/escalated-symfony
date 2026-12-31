<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Migrations;

use Doctrine\Migrations\DependencyFactory;
use Escalated\Symfony\Tests\Kernel\EscalatedKernelTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * A host that installs the bundle and runs `doctrine:migrations:migrate` must
 * end up with the schema the bundle's entities map -- on whichever database it
 * uses.
 *
 * It did not:
 *  - only one of the shipped migrations was discoverable, because one used the
 *    `Escalated\Symfony\Migrations` namespace and the rest `DoctrineMigrations`,
 *    and a migrations path maps one namespace;
 *  - most of them were raw MySQL (AUTO_INCREMENT, inline COMMENT and INDEX,
 *    ENGINE = InnoDB), which SQLite and PostgreSQL reject.
 *
 * Runs against SQLite in memory by default; CI repeats it on PostgreSQL and
 * MySQL through ESCALATED_TEST_DATABASE_URL.
 */
final class MigrationsTest extends EscalatedKernelTestCase
{
    private ApplicationTester $console;

    private ?string $previousKeyType = null;

    protected function setUp(): void
    {
        $this->previousKeyType = $_ENV['ESCALATED_USER_KEY_TYPE'] ?? null;

        // No fixture host user: bundle migrations create the bundle's tables,
        // and schema:validate compares against every mapped entity.
        self::bootKernel(['host_user' => false]);

        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $this->console = new ApplicationTester($application);

        // Start from an empty database, whichever one the run points at.
        $this->console(['command' => 'doctrine:schema:drop', '--full-database' => true, '--force' => true]);
    }

    protected function tearDown(): void
    {
        if (null === $this->previousKeyType) {
            unset($_ENV['ESCALATED_USER_KEY_TYPE']);
        } else {
            $_ENV['ESCALATED_USER_KEY_TYPE'] = $this->previousKeyType;
        }
        parent::tearDown();
    }

    public function testEveryShippedMigrationIsDiscovered(): void
    {
        $shipped = array_map(
            static fn (string $file): string => basename($file, '.php'),
            glob(\dirname(__DIR__, 3).'/migrations/Version*.php') ?: [],
        );
        sort($shipped);

        $discovered = [];
        foreach ($this->dependencyFactory()->getMigrationRepository()->getMigrations()->getItems() as $migration) {
            $version = (string) $migration->getVersion();
            $discovered[] = substr($version, (int) strrpos($version, '\\') + 1);
        }
        sort($discovered);

        self::assertNotEmpty($shipped);
        self::assertSame($shipped, $discovered, 'every file in migrations/ must be registered with Doctrine Migrations');
    }

    #[TestWith(['int'])]
    #[TestWith(['bigint'])]
    #[TestWith(['uuid'])]
    public function testMigratingAnEmptyDatabaseProducesTheMappedSchema(string $userKeyType): void
    {
        $_ENV['ESCALATED_USER_KEY_TYPE'] = $userKeyType;

        $exitCode = $this->console(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);
        self::assertSame(0, $exitCode, "doctrine:migrations:migrate failed:\n".$this->console->getDisplay());

        $exitCode = $this->console(['command' => 'doctrine:schema:validate']);
        $validation = $this->console->getDisplay();

        if (0 !== $exitCode) {
            $this->console(['command' => 'doctrine:schema:update', '--dump-sql' => true]);
            $validation .= "\nDifference between the migrated database and the mapping:\n".$this->console->getDisplay();
        }

        self::assertSame(0, $exitCode, "doctrine:schema:validate failed:\n".$validation);
    }

    public function testMigratingSeedsTheBuiltInStatusesAsSystemRows(): void
    {
        $exitCode = $this->console(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);
        self::assertSame(0, $exitCode, "doctrine:migrations:migrate failed:\n".$this->console->getDisplay());

        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof \Doctrine\DBAL\Connection);
        $rows = $connection->fetchAllAssociative('SELECT slug, category, is_system FROM escalated_ticket_statuses ORDER BY position');

        self::assertSame(
            ['open' => 'open', 'in_progress' => 'open', 'waiting_on_customer' => 'pending', 'waiting_on_agent' => 'open', 'escalated' => 'open', 'resolved' => 'solved', 'closed' => 'solved', 'reopened' => 'open', 'snoozed' => 'on_hold', 'live' => 'open'],
            array_column($rows, 'category', 'slug'),
        );
        foreach ($rows as $row) {
            self::assertTrue((bool) $row['is_system']);
        }
    }

    /** Earlier versions could store several enrolments of a user. */
    public function testMigratingKeepsOneTwoFactorEnrolmentPerUser(): void
    {
        $migrate = function (string $version): void {
            $exitCode = $this->console(['command' => 'doctrine:migrations:migrate', 'version' => $version, '--no-interaction' => true, '--allow-no-migration' => true]);
            self::assertSame(0, $exitCode, "doctrine:migrations:migrate failed:\n".$this->console->getDisplay());
        };
        $before = 'Escalated\Symfony\Migrations\Version20261214000002';
        $migrate($before);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof \Doctrine\DBAL\Connection);
        $add = static function (int $userId, bool $enabled) use ($connection): int {
            $connection->insert('escalated_two_factors', ['user_id' => $userId, 'method' => 'totp', 'is_enabled' => $enabled, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'], ['is_enabled' => 'boolean']);

            return (int) $connection->fetchOne('SELECT MAX(id) FROM escalated_two_factors');
        };
        $kept = [];
        // Per user, the rows in the order they were stored, and the one that stays.
        foreach ([[[false], 0], [[true], 0], [[false, false, false], 2], [[true, false, false], 0], [[false, true, false], 1], [[false, true, true], 1]] as $user => [$rows, $keep]) {
            $ids = array_map(static fn (bool $enabled): int => $add($user + 1, $enabled), $rows);
            $kept[] = $ids[$keep];
        }
        $stored = static fn (): array => array_map('intval', $connection->fetchFirstColumn('SELECT id FROM escalated_two_factors ORDER BY user_id'));

        // Up, and again with nothing to do.
        foreach (['latest', 'latest'] as $version) {
            $migrate($version);
            self::assertSame($kept, $stored());
        }
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM escalated_two_factor_attempts'));
        try {
            $add(1, false);
            self::fail('A second row was stored.');
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
        }

        $migrate($before);
        self::assertSame($kept, $stored());
        $add(1, false);
    }

    /** MySQL does not undo the steps before the one that failed, here for a setup stored meanwhile. */
    public function testTheTwoFactorMigrationCanBeRunAgainAfterAFailure(): void
    {
        $migrate = fn (string $version): int => $this->console(['command' => 'doctrine:migrations:migrate', 'version' => $version, '--no-interaction' => true]);
        self::assertSame(0, $migrate('Escalated\Symfony\Migrations\Version20261214000002'));
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof \Doctrine\DBAL\Connection);
        $connection->executeStatement('CREATE TABLE escalated_two_factor_attempts (user_key VARCHAR(64) NOT NULL, attempts INT NOT NULL, reset_at BIGINT NOT NULL, PRIMARY KEY (user_key))');
        $connection->executeStatement('DROP INDEX idx_two_factor_user'.($connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform ? ' ON escalated_two_factors' : ''));

        self::assertSame(0, $migrate('latest'), $this->console->getDisplay());
        self::assertSame(0, $this->console(['command' => 'doctrine:schema:validate']), $this->console->getDisplay());
    }

    /** With text user keys, a collation can take `AgentA` and `agenta` for one user, as MySQL's default one does. */
    public function testMigratingRefusesToMergeEnrolmentsOfDifferentUsers(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof \Doctrine\DBAL\Connection);
        $platform = $connection->getDatabasePlatform();
        $collate = static function (bool $exact) use ($connection, $platform): void {
            if ($platform instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform) {
                $connection->executeStatement('ALTER TABLE escalated_two_factors MODIFY user_id VARCHAR(191) CHARACTER SET utf8mb4 COLLATE '.($exact ? 'utf8mb4_bin' : 'utf8mb4_unicode_ci').' NOT NULL');
            } elseif ($platform instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform) {
                $connection->executeStatement("CREATE COLLATION IF NOT EXISTS escalated_test_ci (provider = icu, locale = 'und-u-ks-level2', deterministic = false)");
                $connection->executeStatement('ALTER TABLE escalated_two_factors ALTER user_id TYPE VARCHAR(191) COLLATE '.($exact ? '"C"' : 'escalated_test_ci'));
            } else {
                // SQLite cannot change a column: copy the rows into a new table.
                $sql = (string) $connection->fetchOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'escalated_two_factors'");
                $indexes = $connection->fetchFirstColumn("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'escalated_two_factors' AND sql IS NOT NULL");
                $connection->executeStatement('ALTER TABLE escalated_two_factors RENAME TO old_two_factors');
                foreach ($connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'old_two_factors' AND sql IS NOT NULL") as $index) {
                    $connection->executeStatement("DROP INDEX {$index}");
                }
                $connection->executeStatement((string) preg_replace('/\buser_id [A-Z]+(\(\d+\))?( COLLATE "?\w+"?)?/', 'user_id VARCHAR(191) COLLATE '.($exact ? 'BINARY' : 'NOCASE'), $sql, 1, $replaced));
                self::assertSame(1, $replaced, $sql);
                foreach ($indexes as $index) {
                    $connection->executeStatement($index);
                }
                $connection->executeStatement('INSERT INTO escalated_two_factors SELECT * FROM old_two_factors');
                $connection->executeStatement('DROP TABLE old_two_factors');
            }
        };
        $migrate = fn (string $version): int => $this->console(['command' => 'doctrine:migrations:migrate', 'version' => $version, '--no-interaction' => true]);
        self::assertSame(0, $migrate('Escalated\Symfony\Migrations\Version20261214000002'));
        $collate(false);
        foreach (['AgentA', 'agenta'] as $user) {
            $connection->insert('escalated_two_factors', ['user_id' => $user, 'method' => 'totp', 'is_enabled' => true, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'], ['is_enabled' => 'boolean']);
        }

        self::assertNotSame(0, $migrate('latest'));
        self::assertStringContainsString('binary collation', $this->console->getDisplay());
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM escalated_two_factors'));

        $collate(true);
        self::assertSame(0, $migrate('latest'), $this->console->getDisplay());
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM escalated_two_factors'));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function console(array $input): int
    {
        return $this->console->run($input, ['interactive' => false, 'capture_stderr_separately' => false]);
    }

    private function dependencyFactory(): DependencyFactory
    {
        $factory = self::getContainer()->get('doctrine.migrations.dependency_factory');
        self::assertInstanceOf(DependencyFactory::class, $factory);

        return $factory;
    }
}
