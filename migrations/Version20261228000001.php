<?php

declare(strict_types=1);

namespace Escalated\Symfony\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Escalated\Symfony\Doctrine\Migration\PrefixedMigration;

/**
 * The attempts to enter a two-factor code, counted on the enrolment, and one
 * enrolment per user. Of several, the confirmed one stays (the lowest ID),
 * else the newest pending one.
 */
final class Version20261228000001 extends PrefixedMigration
{
    public function getDescription(): string
    {
        return 'Add two_factors.attempts and two_factors.attempts_reset_at, keep one two_factors row per user';
    }

    public function up(Schema $schema): void
    {
        // Runs before the schema changes below. MySQL needs the inner derived table.
        $name = $this->table('two_factors');
        $this->addSql("DELETE FROM {$name} WHERE id NOT IN (SELECT keep_id FROM (SELECT COALESCE(MIN(CASE WHEN is_enabled THEN id END), MAX(id)) AS keep_id FROM {$name} GROUP BY user_id) kept)");

        $table = $schema->getTable($name);
        $table->dropIndex('idx_two_factor_user');
        $table->addUniqueIndex(['user_id'], 'uniq_two_factor_user');
        $table->addColumn('attempts', 'integer', ['default' => 0]);
        $table->addColumn('attempts_reset_at', 'bigint', ['default' => 0]);
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable($this->table('two_factors'));
        $table->dropIndex('uniq_two_factor_user');
        $table->addIndex(['user_id'], 'idx_two_factor_user');
        $table->dropColumn('attempts');
        $table->dropColumn('attempts_reset_at');
    }
}
