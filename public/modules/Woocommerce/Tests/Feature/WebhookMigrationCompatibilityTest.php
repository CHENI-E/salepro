<?php

namespace Modules\Woocommerce\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WebhookMigrationCompatibilityTest extends TestCase
{
    public function test_installed_receipt_timestamp_retains_database_default(): void
    {
        // Fresh installation is independently exercised in the approved empty dev schema.
        // Application identities must never require CREATE DATABASE privileges for tests.
        $database=DB::connection()->getDatabaseName();
        self::assertSame($this->expectedTestDatabase(),$database);
        $column=DB::selectOne("SELECT COLUMN_DEFAULT AS column_default FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME='woocommerce_webhook_receipts' AND COLUMN_NAME='received_at'",[$database]);
        self::assertNotNull($column);
        self::assertStringContainsString('current_timestamp',strtolower((string)$column->column_default));
    }
}
