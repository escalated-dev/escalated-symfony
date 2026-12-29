<?php

declare(strict_types=1);

namespace Escalated\Symfony\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Escalated\Symfony\Doctrine\Migration\PrefixedMigration;

/**
 * A table for the attempts to enter a two-factor code, and one enrolment per
 * user. Of several, the confirmed one stays (the lowest ID),
 * else the newest pending one.
 */
final class Version20261228000001 extends PrefixedMigration
{
    public function getDescription(): string
    {
        return 'Add two_factor_attempts, keep one two_factors row per user';
    }

    public function up(Schema $schema): void
    {
        $name = $this->table('two_factors');
        $exact = $this->platform instanceof PostgreSQLPlatform ? 'CAST(user_id AS TEXT) COLLATE "C"' : 'HEX(user_id)';
        // Users whose keys only the collation takes for the same must not lose their enrolment.
        $this->abortIf(
            0 !== (int) $this->connection->fetchOne("SELECT COUNT(DISTINCT {$exact}) - COUNT(DISTINCT user_id) FROM {$name}"),
            "Some keys in {$name}.user_id differ only in a way its collation ignores, such as the case. Give the column a binary collation (utf8mb4_bin on MySQL, \"C\" on PostgreSQL, BINARY on SQLite) and migrate again.",
        );

        // Runs before the schema changes below. MySQL needs the inner derived table.
        // By the exact key too, as this SQL may run later than the check: then the unique index fails.
        $delete = "DELETE FROM {$name} WHERE id NOT IN (SELECT keep_id FROM (SELECT COALESCE(MIN(CASE WHEN is_enabled THEN id END), MAX(id)) AS keep_id FROM {$name} GROUP BY {$exact}) kept)";
        // PostgreSQL chooses the rows before it waits for one, and would delete a setup confirmed meanwhile.
        // MySQL and MariaDB lock the rows the subquery reads, also with READ COMMITTED.
        $this->addSql($this->platform instanceof PostgreSQLPlatform ? "DO \$\$ BEGIN LOCK TABLE {$name} IN ACCESS EXCLUSIVE MODE; {$delete}; END \$\$" : $delete);

        $table = $schema->getTable($name);
        // MySQL keeps the steps of a run that failed, so each may be done already.
        if ($table->hasIndex('idx_two_factor_user')) {
            $table->dropIndex('idx_two_factor_user');
        }
        if (!$table->hasIndex('uniq_two_factor_user')) {
            $table->addUniqueIndex(['user_id'], 'uniq_two_factor_user');
        }

        if ($schema->hasTable($this->table('two_factor_attempts'))) {
            return;
        }
        $attempts = $schema->createTable($this->table('two_factor_attempts'));
        $attempts->addColumn('user_key', 'string', ['length' => 64]);
        $attempts->addColumn('attempts', 'integer');
        $attempts->addColumn('reset_at', 'bigint');
        $attempts->setPrimaryKey(['user_key']);
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable($this->table('two_factors'));
        $table->dropIndex('uniq_two_factor_user');
        $table->addIndex(['user_id'], 'idx_two_factor_user');
        $schema->dropTable($this->table('two_factor_attempts'));
    }
}
