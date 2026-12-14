<?php

declare(strict_types=1);

namespace Escalated\Symfony\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Escalated\Symfony\Doctrine\Migration\PrefixedMigration;

final class Version20261214000001 extends PrefixedMigration
{
    public function getDescription(): string
    {
        return 'Record inbound mail outcomes to prevent duplicate tickets and replies';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable($this->table('inbound_receipts'));
        $table->addColumn('delivery_key', 'string', ['length' => 64]);
        $table->setPrimaryKey(['delivery_key']);
        $table->addColumn('outcome', 'string', ['length' => 32]);
        $table->addColumn('ticket_id', 'integer', ['notnull' => false]);
        $table->addColumn('reply_id', 'integer', ['notnull' => false]);
        $table->addColumn('reason', 'string', ['length' => 64, 'notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable($this->table('inbound_receipts'));
    }
}
