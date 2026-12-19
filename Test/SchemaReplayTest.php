<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use const Kanboard\Plugin\TimeInvoice\Schema\VERSION;

final class SchemaReplayTest extends Base
{
    public function testRerunningEveryVersionOnAMigratedSchemaIsANoOp(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = $this->container['db'];
        $pdo = $db->getConnection();
        $project = $this->container['projectModel']->create(['name' => 'Replay']);
        $this->container['projectMetadataModel']->save($project, [
            'timeinvoice:inv:one' => '{"id":"one"}',
            'timeinvoice:defaults' => '{"rate":5}',
        ]);
        $migrate = static function () use ($pdo): void {
            for ($version = 1; $version <= VERSION; $version++) {
                ('Kanboard\Plugin\TimeInvoice\Schema\version_'.$version)($pdo);
            }
        };
        $migrate();
        $this->assertSame(1, $pdo->exec("DELETE FROM timeinvoice_invoices WHERE id = 'one'"));
        $pdo->exec("UPDATE timeinvoice_project_settings SET settings = '{}'");

        // A second first request can start at version zero before the first one commits.
        $migrate();

        $this->assertSame(0, $db->table('timeinvoice_invoices')->count());
        $this->assertSame('{}', $db->table('timeinvoice_project_settings')->findOneColumn('settings'));
    }
}
