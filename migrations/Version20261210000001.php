<?php

declare(strict_types=1);

namespace Escalated\Symfony\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Escalated\Symfony\Doctrine\Migration\PrefixedMigration;
use Escalated\Symfony\Doctrine\UserIdType;

/**
 * AI assist (docs/ai-assist.md): the provider connections an admin adds and
 * the usage log. Additive: nothing reads these tables while AI assist is off.
 *
 * - `ai_connections.api_key` holds the key sealed with SecretSealer;
 * - `ai_requests` keeps metadata only, plus the sealed prompt and response
 *   while the admin has `ai_log_content` on. No foreign keys: a row outlives
 *   the ticket, the connection and the user it names.
 */
final class Version20261210000001 extends PrefixedMigration
{
    public function getDescription(): string
    {
        return 'Add the AI assist connections and usage log';
    }

    public function up(Schema $schema): void
    {
        $connections = $schema->createTable($this->table('ai_connections'));
        $connections->addColumn('id', 'integer', ['autoincrement' => true]);
        $connections->addColumn('name', 'string', ['length' => 100]);
        $connections->addColumn('driver', 'string', ['length' => 32]);
        $connections->addColumn('base_url', 'string', ['length' => 500]);
        $connections->addColumn('api_key', 'text', ['notnull' => false]);
        $connections->addColumn('model', 'string', ['length' => 200]);
        $connections->addColumn('is_active', 'boolean', ['default' => true]);
        $connections->addColumn('created_at', 'datetime_immutable');
        $connections->addColumn('updated_at', 'datetime_immutable');
        $connections->setPrimaryKey(['id']);

        $requests = $schema->createTable($this->table('ai_requests'));
        $requests->addColumn('id', 'integer', ['autoincrement' => true]);
        $requests->addColumn('user_id', UserIdType::NAME, ['notnull' => false]);
        $requests->addColumn('ticket_id', 'integer', ['notnull' => false]);
        $requests->addColumn('ai_connection_id', 'integer', ['notnull' => false]);
        $requests->addColumn('feature', 'string', ['length' => 32]);
        $requests->addColumn('model', 'string', ['length' => 200, 'notnull' => false]);
        $requests->addColumn('input_tokens', 'integer', ['notnull' => false]);
        $requests->addColumn('output_tokens', 'integer', ['notnull' => false]);
        $requests->addColumn('duration_ms', 'integer', ['notnull' => false]);
        $requests->addColumn('status', 'string', ['length' => 16]);
        $requests->addColumn('error', 'string', ['length' => 500, 'notnull' => false]);
        $requests->addColumn('prompt', 'text', ['notnull' => false]);
        $requests->addColumn('response', 'text', ['notnull' => false]);
        $requests->addColumn('created_at', 'datetime_immutable');
        $requests->setPrimaryKey(['id']);
        $requests->addIndex(['created_at'], $this->generatedName('idx', 'ai_requests', ['created_at']));
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable($this->table('ai_requests'));
        $schema->dropTable($this->table('ai_connections'));
    }
}
