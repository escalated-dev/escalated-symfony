<?php

declare(strict_types=1);

namespace Escalated\Symfony\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Escalated\Symfony\Doctrine\Migration\PrefixedMigration;

/** The purge looks up which other attachments use a file before deleting it. */
final class Version20261230000001 extends PrefixedMigration
{
    public function getDescription(): string
    {
        return 'Index attachments.path';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable($this->table('attachments'));
        if (!$table->hasIndex('idx_attachment_path')) {
            $table->addIndex(['path'], 'idx_attachment_path');
        }
    }

    public function down(Schema $schema): void
    {
        $schema->getTable($this->table('attachments'))->dropIndex('idx_attachment_path');
    }
}
