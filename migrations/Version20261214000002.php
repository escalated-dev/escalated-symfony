<?php

declare(strict_types=1);

namespace Escalated\Symfony\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Escalated\Symfony\Doctrine\Migration\PrefixedMigration;

final class Version20261214000002 extends PrefixedMigration
{
    public function getDescription(): string
    {
        return 'Add browser extension consent codes and identify connected extensions';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable($this->table('api_tokens'))->addColumn('extension_id', 'string', ['length' => 32, 'notnull' => false]);
        $table = $schema->createTable($this->table('extension_codes'));
        $table->addColumn('digest', 'string', ['length' => 64]);
        $table->setPrimaryKey(['digest']);
        $table->addColumn('user_id', 'string', ['length' => 255]);
        $table->addColumn('redirect_uri', 'string', ['length' => 255]);
        $table->addColumn('challenge', 'string', ['length' => 43]);
        $table->addColumn('extension_id', 'string', ['length' => 32]);
        $table->addColumn('client_name', 'string', ['length' => 64]);
        $table->addColumn('expires_at', 'datetime_immutable');
        $table->addColumn('used', 'boolean');
        $table->addColumn('token_id', 'integer', ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable($this->table('extension_codes'));
        $schema->getTable($this->table('api_tokens'))->dropColumn('extension_id');
    }
}
