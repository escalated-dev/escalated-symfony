<?php

declare(strict_types=1);

namespace Escalated\Symfony\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Escalated\Symfony\Doctrine\Migration\PrefixedMigration;

/** The attempts to enter a two-factor code, counted on the enrolment. */
final class Version20261228000001 extends PrefixedMigration
{
    public function getDescription(): string
    {
        return 'Add two_factors.attempts and two_factors.attempts_reset_at';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable($this->table('two_factors'));
        $table->addColumn('attempts', 'integer', ['default' => 0]);
        $table->addColumn('attempts_reset_at', 'bigint', ['default' => 0]);
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable($this->table('two_factors'));
        $table->dropColumn('attempts');
        $table->dropColumn('attempts_reset_at');
    }
}
