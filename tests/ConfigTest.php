<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../config/db.php';

/** Hosting config: Render passes the database as one DATABASE_URL. No database needed. */
final class ConfigTest extends TestCase
{
    public function testInternalRenderUrlHasNoSsl(): void
    {
        $c = ws_parse_database_url('postgresql://wavespace:s3cr%40t@dpg-abc123-a/wavespace');
        $this->assertSame('pgsql:host=dpg-abc123-a;port=5432;dbname=wavespace', $c['dsn']);
        $this->assertSame('wavespace', $c['user']);
        $this->assertSame('s3cr@t', $c['pass']);   // URL-encoded characters are decoded
    }

    public function testExternalUrlRequiresSsl(): void
    {
        $c = ws_parse_database_url('postgres://u:p@dpg-abc123-a.frankfurt-postgres.render.com:5433/db');
        $this->assertSame('pgsql:host=dpg-abc123-a.frankfurt-postgres.render.com;port=5433;dbname=db;sslmode=require', $c['dsn']);
    }

    public function testExplicitSslModeIsKept(): void
    {
        $c = ws_parse_database_url('postgresql://u:p@localhost/db?sslmode=disable');
        $this->assertStringEndsWith(';sslmode=disable', $c['dsn']);
    }

    public function testRejectsNonPostgresUrl(): void
    {
        $this->expectException(RuntimeException::class);
        ws_parse_database_url('mysql://u:p@host/db');
    }
}
