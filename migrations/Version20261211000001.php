<?php

declare(strict_types=1);

namespace Escalated\Symfony\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Escalated\Symfony\Doctrine\Migration\PrefixedMigration;

/**
 * MCP server (docs/mcp.md): `api_tokens.kind` marks the tokens an agent makes
 * on the "Connect an AI assistant" page (`mcp`), which work only on the MCP
 * endpoint. Additive and nullable: existing tokens keep working as before.
 */
final class Version20261211000001 extends PrefixedMigration
{
    public function getDescription(): string
    {
        return 'Add api_tokens.kind for MCP tokens';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable($this->table('api_tokens'))->addColumn('kind', 'string', ['length' => 32, 'notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable($this->table('api_tokens'))->dropColumn('kind');
    }
}
